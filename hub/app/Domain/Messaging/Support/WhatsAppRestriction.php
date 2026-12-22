<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;

/**
 * Lo que Meta le prohibió a una cuenta de WhatsApp y hasta cuándo (0.77.0, `channel_accounts.restriction`). Llega en el aviso
 * `account_update` (https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/account_update):
 *
 * - `ACCOUNT_RESTRICTION`: `restriction_info[]` con el tipo y su vencimiento (hora Unix). Vence sola: Meta no manda otro aviso.
 * - `DISABLED_UPDATE`: `ban_info.waba_ban_state` es `DISABLE` (suspendida, sin fecha), `SCHEDULE_FOR_DISABLE` (la va a
 *   suspender) o `REINSTATE` (la devolvió).
 * - `ACCOUNT_VIOLATION`: la cuenta incumplió una política. No prohíbe nada por sí sola (`violation`).
 *
 * `blocks`: `{start|reply|calls: hora Unix o null si no tiene fecha}`. Iniciar conversaciones no es lo mismo que responder:
 * con `start` se frenan las campañas y las plantillas, y la bandeja sigue contestando.
 */
final class WhatsAppRestriction
{
    /** Iniciar conversaciones: campañas y plantillas. */
    public const START = 'start';

    /** Responder a quien escribió. */
    public const REPLY = 'reply';

    public const CALLS = 'calls';

    /** Días que se ve el aviso de una infracción que no trajo castigo. */
    public const VIOLATION_DAYS = 7;

    /** Días que se ve una suspensión anunciada que no llegó. */
    private const SCHEDULED_DAYS = 30;

    /** Lo demás (agregar números, crear plantillas…) no frena nada de lo que ya se envía. */
    private const TYPES = [
        'RESTRICTED_BIZ_INITIATED_MESSAGING' => self::START,
        'RESTRICTED_CUSTOMER_INITIATED_MESSAGING' => self::REPLY,
        'RESTRICTED_BUSINESS_INITIATED_CALLING' => self::CALLS,
        'RESTRICTED_BIZ_INITIATED_AND_USER_INITIATED_CALLING' => self::CALLS,
    ];

    /**
     * Las restricciones del aviso que frenan algo, cada una con el vencimiento más lejano.
     *
     * @return array<string, int|null>
     */
    public static function blocksFrom(mixed $info): array
    {
        $blocks = [];
        foreach (is_array($info) ? (array_is_list($info) ? $info : [$info]) : [] as $row) {
            $what = is_array($row) && is_string($row['restriction_type'] ?? null) ? self::TYPES[strtoupper($row['restriction_type'])] ?? null : null;
            if ($what === null) {
                continue;
            }
            $until = is_numeric($row['expiration'] ?? null) && (int) $row['expiration'] > 0 ? (int) $row['expiration'] : null;
            $blocks[$what] = array_key_exists($what, $blocks) && ($blocks[$what] === null || $until === null) ? null : max($blocks[$what] ?? 0, $until ?? 0);
            $blocks[$what] = $blocks[$what] === 0 ? null : $blocks[$what];
        }

        return $blocks;
    }

    /** ¿Meta le prohíbe eso ahora a la cuenta? Una restricción vencida ya no cuenta. */
    public static function blocks(ChannelAccount $account, string $what): bool
    {
        $blocks = $account->restriction['blocks'] ?? null;
        if (! is_array($blocks) || ! array_key_exists($what, $blocks)) {
            return false;
        }

        return $blocks[$what] === null || (int) $blocks[$what] > CarbonImmutable::now()->getTimestamp();
    }

    /** Hasta cuándo, o null si no tiene fecha. */
    public static function until(ChannelAccount $account, string $what): ?CarbonImmutable
    {
        $until = $account->restriction['blocks'][$what] ?? null;

        return is_int($until) ? CarbonImmutable::createFromTimestamp($until) : null;
    }

    /** ¿Frena este mensaje? Una plantilla inicia una conversación; lo demás responde dentro de las 24 horas. */
    public static function stops(ChannelAccount $account, Message $message): bool
    {
        return $account->restriction !== null && self::blocks($account, isset(($message->payload ?? [])['wa']) ? self::START : self::REPLY);
    }

    /** ¿Queda algo prohibido? Con todo vencido, la restricción se quita. */
    public static function active(ChannelAccount $account): bool
    {
        foreach ([self::START, self::REPLY, self::CALLS] as $what) {
            if (self::blocks($account, $what)) {
                return true;
            }
        }

        return isset($account->restriction['scheduled']) && (int) ($account->restriction['at'] ?? 0) > CarbonImmutable::now()->subDays(self::SCHEDULED_DAYS)->getTimestamp();
    }

    /** ¿Hay algo que mostrar en la tarjeta? Lo prohibido, una suspensión anunciada o una infracción reciente. */
    public static function visible(ChannelAccount $account): bool
    {
        return self::active($account) || (isset($account->restriction['violation'])
            && (int) ($account->restriction['at'] ?? 0) > CarbonImmutable::now()->subDays(self::VIOLATION_DAYS)->getTimestamp());
    }

    /** Qué pasó, hasta cuándo y qué hacer, para la tarjeta y el aviso. */
    public static function message(ChannelAccount $account, string $timezone): string
    {
        $date = fn (string $what): ?string => self::until($account, $what)?->setTimezone($timezone)->settings(['locale' => 'es'])->isoFormat('D [de] MMMM [a las] h:mm a');
        $how = __('Mira el motivo y pide que la revisen en business.facebook.com/business-support-home.');
        $start = self::blocks($account, self::START);
        if (isset($account->restriction['scheduled']) && ! $start) {
            return __('Meta va a suspender tu cuenta de WhatsApp por no cumplir sus políticas.').' '.$how;
        }
        if (isset($account->restriction['violation'])) {
            return __('Meta dice que tu cuenta de WhatsApp incumplió una de sus políticas. Si vuelve a pasar, puede restringirla.').' '.$how;
        }
        if ($start && self::blocks($account, self::REPLY)) {
            $until = $date(self::START);

            return ($until !== null
                ? __('Meta suspendió los mensajes de tu cuenta de WhatsApp hasta el :date.', ['date' => $until])
                : __('Meta suspendió tu cuenta de WhatsApp: no sale ningún mensaje.')).' '.$how;
        }
        if ($start) {
            $until = $date(self::START);

            return ($until !== null
                ? __('Meta no te deja iniciar conversaciones hasta el :date. Las campañas esperan y puedes seguir respondiendo a quien te escriba.', ['date' => $until])
                : __('Meta no te deja iniciar conversaciones. Las campañas esperan y puedes seguir respondiendo a quien te escriba.')).' '.$how;
        }
        if (self::blocks($account, self::REPLY)) {
            return __('Meta no te deja responder mensajes por este número.').' '.$how;
        }

        return __('Meta no te deja hacer llamadas por este número.').' '.$how;
    }
}
