<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Los eventos de las cotizaciones (0.92.0, eventos.md v26), sin datos personales, para las automatizaciones, los grupos, los webhooks y la
 * historia de la persona. Salen cuando ya se guardó el cambio, una sola vez, y un problema al emitirlos no deshace nada.
 */
final class QuoteEvents
{
    /** Cuánto se recuerda que un evento ya salió. */
    private const REMEMBER_DAYS = 90;

    /** Una vez por cotización: mandarla otra vez o cambiarla no lo repite. */
    public static function sent(Workspace $ws, SalesQuote $q): void
    {
        self::emit($ws, $q, 'quote.sent', self::props($q), $q->id);
    }

    /**
     * Lo que se dice de una que tiene el cliente. También lo lleva una automatización «Cuando algo no pasa» (0.93.0).
     *
     * @return array<string, mixed>
     */
    public static function props(SalesQuote $q): array
    {
        return ['source' => 'document', 'lead_id' => self::lead($q), 'quote_id' => $q->publicId(), 'service' => $q->title, 'value' => $q->total, 'currency' => $q->currency];
    }

    /** Como mucho uno al día, en la fecha del negocio. */
    public static function viewed(Workspace $ws, SalesQuote $q, bool $first): void
    {
        $day = now()->setTimezone($ws->timezone ?: 'America/Bogota')->toDateString();
        self::emit($ws, $q, 'quote.viewed', self::base($q) + ['first' => $first], $q->id.':'.$day);
    }

    public static function accepted(Workspace $ws, SalesQuote $q): void
    {
        self::emit($ws, $q, 'quote.accepted', self::base($q) + ['deposit' => $q->deposit, 'by' => (string) $q->accepted_by], $q->id);
    }

    /** Una vez por versión: puede decir que no, recibir otra y volver a decir que no. */
    public static function declined(Workspace $ws, SalesQuote $q, string $by): void
    {
        self::emit($ws, $q, 'quote.declined', self::base($q) + ['reason' => $q->decline_reason, 'by' => $by], $q->id.':'.$q->version);
    }

    /** @return array<string, mixed> */
    private static function base(SalesQuote $q): array
    {
        return ['quote_id' => $q->publicId(), 'lead_id' => self::lead($q), 'number' => $q->number, 'version' => $q->version, 'value' => $q->total, 'currency' => $q->currency];
    }

    private static function lead(SalesQuote $q): ?string
    {
        return $q->lead_id !== null ? PrefixedId::encode(Lead::ID_PREFIX, $q->lead_id) : null;
    }

    /** @param  array<string, mixed>  $props */
    private static function emit(Workspace $ws, SalesQuote $q, string $event, array $props, string $once): void
    {
        $contact = $q->contact_id;
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'igr:sales-'.$event.':'.$once)->toString();
        DB::afterCommit(fn () => rescue(function () use ($ws, $event, $props, $contact, $id): void {
            // Repetirlo no lo escribe otra vez en la historia de la persona; si falló, el siguiente intento sí.
            $sent = RedisKey::for($ws->id, 'sales_quote_event:'.$id);
            if (! Cache::add($sent, 1, now()->addDays(self::REMEMBER_DAYS))) {
                return;
            }
            try {
                app(HubEvents::class)->emit($ws, $event, $props, $contact, BookingSettings::site($ws), eventId: $id);
            } catch (Throwable $e) {
                Cache::forget($sent);
                throw $e;
            }
        }));
    }
}
