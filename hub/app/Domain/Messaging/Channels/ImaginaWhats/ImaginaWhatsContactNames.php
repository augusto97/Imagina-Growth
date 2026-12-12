<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\ImaginaWhats;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Messaging\Jobs\FillImaginaWhatsContactNames;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla del nombre de los contactos de WhatsApp del negocio en Imagina Whats (0.36.4): el nombre con el que el
 * negocio guardó a cada persona (lo que muestra Imagina Whats), que se lee con `GET /contacts/lookup` y el permiso
 * opcional `contacts.view` (`igr-messaging.imagina_whats.optional_abilities`). Lo guarda `ContactName::fromContactBook`.
 *
 * - Se busca una vez cada `LOOKED_DAYS` por persona y número (`ws:{id}:iwbook:{cuenta}:{contacto}`): después de un
 *   entrante (`afterInbound`, si a la persona le falta un nombre de verdad) y cada hora para quienes ya escribieron sin
 *   nombre o con el del perfil (`candidates`, `igr:imagina-whats:names`).
 * - Sin el permiso (o sin la función en el plan de Imagina Whats) la cuenta queda marcada en
 *   `channel_accounts.config.contact_names` (`denied_at`, `reason`) y no se vuelve a intentar hasta `RETRY_HOURS`
 *   después o hasta que se conecte otra vez; el panel lo dice con `state()`.
 */
final class ImaginaWhatsContactNames
{
    /** Días que se espera para volver a buscar a la misma persona. */
    public const LOOKED_DAYS = 7;

    /** Horas que se espera para volver a intentar una cuenta sin el permiso. */
    public const RETRY_HOURS = 24;

    /** Minutos en los que varios mensajes seguidos de la misma persona encolan una sola búsqueda. */
    public const QUEUE_MINUTES = 10;

    /**
     * Para el panel: `ok` (ya se leyeron), `permission` (a la clave le falta `contacts.view`), `plan` (el plan de
     * Imagina Whats no tiene contactos) o `unknown` (todavía no se intentó). Null si no es Imagina Whats.
     */
    public static function state(ChannelAccount $account): ?string
    {
        if ($account->provider !== ChannelAccount::IMAGINA_WHATS) {
            return null;
        }
        $names = self::config($account);
        if (is_string($names['denied_at'] ?? null)) {
            return ($names['reason'] ?? null) === 'plan' ? 'plan' : 'permission';
        }

        return is_string($names['readable_at'] ?? null) ? 'ok' : 'unknown';
    }

    /** No se intenta: a la clave le faltaba el permiso hace menos de `RETRY_HOURS`. */
    public static function denied(ChannelAccount $account): bool
    {
        $at = self::config($account)['denied_at'] ?? null;

        return is_string($at) && CarbonImmutable::parse($at)->gt(now()->subHours(self::RETRY_HOURS));
    }

    public static function markDenied(ChannelAccount $account, string $reason): void
    {
        self::write($account, ['denied_at' => now()->toIso8601String(), 'reason' => $reason, 'readable_at' => null]);
    }

    public static function markReadable(ChannelAccount $account): void
    {
        $names = self::config($account);
        if (! is_string($names['denied_at'] ?? null) && is_string($names['readable_at'] ?? null)) {
            return;
        }
        self::write($account, ['denied_at' => null, 'reason' => null, 'readable_at' => now()->toIso8601String()]);
    }

    /**
     * Lo que guarda la cuenta al conectarse con una clave: si tiene el permiso o no (lo dice `inspect`).
     *
     * @return array<string, string|null>
     */
    public static function onConnect(bool $canRead): array
    {
        return $canRead
            ? ['denied_at' => null, 'reason' => null, 'readable_at' => null]
            : ['denied_at' => now()->toIso8601String(), 'reason' => 'permission', 'readable_at' => null];
    }

    public static function looked(ChannelAccount $account, Contact $contact): bool
    {
        return Cache::has(self::lookedKey($account, $contact));
    }

    public static function remember(ChannelAccount $account, Contact $contact): void
    {
        Cache::put(self::lookedKey($account, $contact), 1, now()->addDays(self::LOOKED_DAYS));
    }

    /**
     * Después de un entrante de Imagina Whats: si a la persona le falta un nombre de verdad, encola la búsqueda en los
     * contactos del negocio (una por persona cada `LOOKED_DAYS`; también actualiza uno de los contactos que cambió).
     */
    public static function afterInbound(ChannelAccount $account, Contact $contact): void
    {
        if ($account->provider !== ChannelAccount::IMAGINA_WHATS || ContactName::rank($contact) >= 3 || self::denied($account) || self::looked($account, $contact)) {
            return;
        }
        if (! Cache::add(self::lookedKey($account, $contact).':queued', 1, now()->addMinutes(self::QUEUE_MINUTES))) {
            return;
        }
        FillImaginaWhatsContactNames::dispatch($account->workspace_id, $account->id, [$contact->id])->afterCommit();
    }

    /**
     * Quienes escribieron a ese número y no tienen nombre o solo el del perfil, de la conversación más reciente a la más
     * vieja (hasta `$limit`; quien ya se buscó lo salta el job).
     *
     * @return list<Contact>
     */
    public static function candidates(ChannelAccount $account, int $limit): array
    {
        $lastInbound = Conversation::query()->select('last_inbound_at')->whereColumn('contact_id', 'contacts.id')
            ->where('channel_account_id', $account->id)->orderByDesc('last_inbound_at')->limit(1);

        return array_values(Contact::query()
            ->where('workspace_id', $account->workspace_id)
            ->whereNull('merged_into_id')
            ->whereNotNull('phone_bidx')
            ->whereIn('id', Conversation::query()->select('contact_id')->where('channel_account_id', $account->id))
            ->where(fn ($q) => $q->whereNull('first_name')->orWhere('name_source', ContactName::WHATSAPP_PROFILE))
            ->orderByDesc($lastInbound)
            ->limit($limit)
            ->get()->all());
    }

    private static function lookedKey(ChannelAccount $account, Contact $contact): string
    {
        return 'ws:'.$account->workspace_id.':iwbook:'.$account->id.':'.$contact->id;
    }

    /** @return array<string, mixed> */
    private static function config(ChannelAccount $account): array
    {
        $names = ($account->config ?? [])['contact_names'] ?? null;

        return is_array($names) ? $names : [];
    }

    /** @param array<string, string|null> $values */
    private static function write(ChannelAccount $account, array $values): void
    {
        DB::transaction(function () use ($account, $values): void {
            $fresh = ChannelAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            if ($fresh === null) {
                return;
            }
            $config = $fresh->config ?? [];
            $config['contact_names'] = array_filter(array_replace(is_array($config['contact_names'] ?? null) ? $config['contact_names'] : [], $values), fn ($v) => $v !== null);
            $fresh->forceFill(['config' => $config])->save();
            $account->setRawAttributes($fresh->getAttributes(), true);
        });
    }
}
