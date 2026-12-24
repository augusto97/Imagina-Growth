<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Watches;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteEvents;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Una cotización que tiene el cliente, sigue valiendo y no ha contestado (0.93.0). Cuenta desde lo último que el negocio hizo con ella:
 * mandarla, cambiarla, darle otra fecha o recordársela (`sales_quotes.waiting_since`). Si preguntó algo, el que debe la respuesta es el
 * negocio: no espera.
 */
final class QuoteUnanswered implements WatchedMoment
{
    public const KEY = 'quote_unanswered';

    public function key(): string
    {
        return self::KEY;
    }

    public function subject(): string
    {
        return 'quote';
    }

    public function direction(): string
    {
        return self::AFTER;
    }

    public function span(): array
    {
        return ['units' => ['hours', 'days'], 'min' => 3600, 'max' => 60 * 86400, 'value' => 2, 'unit' => 'days'];
    }

    public function businessHours(): bool
    {
        return true;
    }

    /** Cotizar está en todos los negocios: se ofrece a los que ya mandaron una. */
    public function available(Workspace $workspace): bool
    {
        return SalesQuote::query()->whereNotNull('sent_at')->exists();
    }

    public function settings(Workspace $workspace, array $raw, array &$errors): array
    {
        return [];
    }

    public function choices(Workspace $workspace): array
    {
        return [];
    }

    public function alongside(Workspace $workspace): array
    {
        return [['text' => __('La app ya le avisa a tu equipo el día antes de que se venza una cotización.'), 'action' => null, 'path' => null]];
    }

    public function data(): array
    {
        return ['cotizacion'];
    }

    public function like(): string
    {
        return 'quote.sent';
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        $query = DB::table('sales_quotes')->where('sales_quotes.workspace_id', $workspace->id)->whereIn('sales_quotes.status', SalesQuote::WAITING)
            ->where('sales_quotes.is_template', false)->whereNotNull('sales_quotes.waiting_since')->whereNotNull('sales_quotes.contact_id')
            ->where(fn (Builder $q) => $q->whereNull('sales_quotes.expires_at')->orWhere('sales_quotes.expires_at', '>=', now()));
        ContactRelationship::onlyBusiness($query, 'sales_quotes.contact_id');
        if ($only !== null) {
            $query->whereIn('sales_quotes.id', $only);
        }

        return $query->select(['sales_quotes.id as thing_id', 'sales_quotes.contact_id', 'sales_quotes.waiting_since as since'])->selectRaw('NULL AS born, NULL AS site_id');
    }

    public function props(Workspace $workspace, array $ids): array
    {
        $out = [];
        foreach (SalesQuote::query()->whereKey($ids)->get() as $quote) {
            $out[$quote->id] = QuoteEvents::props($quote);
        }

        return $out;
    }

    public function words(string $time): string
    {
        return __('una cotización lleve :time sin respuesta', ['time' => $time]);
    }

    public function why(string $time): string
    {
        return __('La cotización llevaba :time sin respuesta', ['time' => $time]);
    }

    public function ended(Workspace $workspace, string $thing, CarbonImmutable $since): ?array
    {
        $row = DB::table('sales_quotes')->where('workspace_id', $workspace->id)->where('id', $thing)->first(['status', 'accepted_at', 'declined_at', 'expires_at', 'waiting_since']);
        if ($row === null) {
            return null;
        }
        $now = now()->toDateTimeString();

        return match (true) {
            $row->status === 'accepted' => ['quote_accepted', $row->accepted_at !== null ? (string) $row->accepted_at : null],
            $row->status === 'declined' => ['quote_declined', $row->declined_at !== null ? (string) $row->declined_at : null],
            $row->status === 'cancelled' => ['quote_cancelled', null],
            $row->status === 'expired' || ($row->expires_at !== null && $row->expires_at < $now) => ['quote_expired', null],
            $row->waiting_since === null => ['quote_asked', null],
            $row->waiting_since > $since->utc()->toDateTimeString() => ['quote_changed', (string) $row->waiting_since],
            default => null,
        };
    }
}
