<?php

declare(strict_types=1);

namespace App\Domain\Messaging\OtherAssistant;

use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Otro asistente contesta en un número oficial de WhatsApp (0.87.0, docs/diseno/agente-pregunta-equipo.md §8): por ejemplo, el
 * agente de IA de Meta, que el negocio pudo encender en Meta Business Suite. Meta reparte los chats de un número entre las
 * herramientas conectadas (Conversation Routing): cada chat lo tiene una sola a la vez y las demás quedan «en espera». Aquí
 * se **lee** lo que se sabe; quien lo escribe es `OtherAssistantSignals`.
 *
 * - **El chat** (`conversations.other_assistant_at`): la última vez que se supo que lo tiene otro. Meta lo suelta cuando la
 *   persona pasa 24 horas sin escribir, así que la marca también vence.
 * - **El número** (`channel_accounts.other_assistant`): desde cuándo pasa, y si los chats nuevos le están llegando todos a otro
 *   (`ALL`) o solo unos (`SOME`: el negocio puede repartirlos a propósito, o acaba de recuperarlo y el otro termina los suyos).
 *
 * No es la app de WhatsApp Business del mismo negocio (coexistencia, `Coexistence\BusinessAppMessages`): eso es el equipo.
 *
 * Todo lo que se sabe de Meta sale de su documentación, leída el 24 de diciembre de 2026:
 * https://developers.facebook.com/documentation/business-messaging/whatsapp/conversation-routing/overview
 */
final class OtherAssistant
{
    /** `messages.source_type` de lo que contestó el otro asistente: no salió de la plataforma, no se cobra ni se atribuye. */
    public const SOURCE = 'other_assistant';

    /** @var list<string> `messages.source_type` de lo que se ve en un chat y no salió de la plataforma: lo del celular, el historial y esto. */
    public const ELSEWHERE = [...BusinessAppMessages::SOURCES, self::SOURCE];

    /** Quién lo firma en la historia del chat: «Otro asistente». */
    public const ACTOR = 'other_assistant';

    /** `conversation_events.kind`: `{state, role?}` con `taken` (otro lo tomó), `returned` (volvió a llegar aquí) o `passed` (nos lo pasaron). */
    public const EVENT = 'other_assistant';

    /** «Message failed to send because another app is controlling this thread now.» */
    public const ERROR_CODE = '131070';

    /** Horas sin que la persona escriba para que Meta suelte el chat. */
    public const HOURS = 24;

    /** Los chats nuevos le llegan al otro asistente. */
    public const ALL = 'all';

    /** Unos chats son del otro asistente y los demás llegan aquí. */
    public const SOME = 'some';

    /** Solo un número oficial: los no oficiales (Imagina Whats, Zender) y Messenger o Instagram no pasan por aquí. */
    public static function applies(ChannelAccount $account): bool
    {
        return $account->provider === 'meta_cloud';
    }

    /** ¿Ese chat lo tiene otro asistente ahora? */
    public static function holds(Conversation $chat, ?CarbonInterface $at = null): bool
    {
        return self::held($chat->other_assistant_at, $chat->last_inbound_at, $at);
    }

    /** Lo mismo con las dos fechas sueltas, para quien consulta la tabla (`SendPolicy`). */
    public static function held(?CarbonInterface $since, ?CarbonInterface $lastInbound, ?CarbonInterface $at = null): bool
    {
        if ($since === null) {
            return false;
        }
        $last = $lastInbound !== null && $lastInbound->greaterThan($since) ? $lastInbound : $since;

        return $last->greaterThan(CarbonImmutable::instance($at ?? now())->subHours(self::HOURS));
    }

    /** ¿Alguno de los chats de esa persona lo atiende otro asistente? (el lead que nace en él no empieza automatizaciones, `LeadEvents`) */
    public static function attends(string $contactId): bool
    {
        return Conversation::query()->where('contact_id', $contactId)->whereNotNull('other_assistant_at')->get()->contains(fn (Conversation $c): bool => self::holds($c));
    }

    /**
     * ¿El mensaje llegó «en espera» (también en Messenger e Instagram, 0.69.9)? La persona le habla a otra herramienta: un «sí» o un
     * «confirmo» escrito puede ser para ella. Un toque en un botón nuestro siempre es para nosotros.
     */
    public static function waiting(Message $inbound): bool
    {
        return (((array) $inbound->payload)['standby'] ?? false) === true;
    }

    /**
     * Los chats que no tiene otro asistente, para una consulta que decide a quién atiende la IA.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public static function free(Builder $query): Builder
    {
        $since = now()->subHours(self::HOURS);

        return $query->where(fn ($q) => $q->whereNull('other_assistant_at')->orWhere(fn ($q) => $q->where('other_assistant_at', '<=', $since)
            ->where(fn ($q) => $q->whereNull('last_inbound_at')->orWhere('last_inbound_at', '<=', $since))));
    }

    /**
     * Qué pasa con el número: null si los chats llegan aquí. Manda la prueba más nueva: el último chat que se llevó otro (`seen`) o el
     * último chat libre que llegó aquí (`direct`).
     */
    public static function level(ChannelAccount $account, ?CarbonInterface $now = null): ?string
    {
        $seen = self::date($account, 'seen');
        if ($seen === null || self::date($account, 'since') === null) {
            return null;
        }
        $day = CarbonImmutable::instance($now ?? now())->subHours(self::HOURS);
        $direct = self::date($account, 'direct');
        if ($direct !== null && $direct->greaterThanOrEqualTo($seen)) {
            return $seen->greaterThan($day) ? self::SOME : null;
        }

        return $direct !== null && $direct->greaterThan($day) ? self::SOME : self::ALL;
    }

    /**
     * Lo que ve el panel en la tarjeta del número (Conexiones) y en el chat, o null si no pasa. `visible`: lo que escriben los clientes del otro
     * asistente también llega aquí; en false, puede que esos chats no se vean. `quiet`: el negocio pidió no avisar más.
     *
     * @return array{level: string, since: string, visible: bool, quiet: bool}|null
     */
    public static function present(ChannelAccount $account): ?array
    {
        $level = self::level($account);

        return $level === null ? null : ['level' => $level, 'since' => (string) self::date($account, 'since')?->toIso8601String(),
            'visible' => self::flag($account, 'visible'), 'quiet' => self::flag($account, 'quiet')];
    }

    /**
     * El motivo en palabras, para el aviso de la app, el correo, Inicio y Conexiones.
     */
    public static function message(ChannelAccount $account): string
    {
        return self::flag($account, 'visible')
            ? __('Otro asistente, por ejemplo el agente de IA de Meta, está contestando chats de este número. Los ves en tu bandeja, pero tu agente y tus automatizaciones no los responden. Se cambia en Meta en un par de minutos.')
            : __('Otro asistente, por ejemplo el agente de IA de Meta, está contestando chats de este número. Tu agente y tus automatizaciones no los responden, y puede que lo que escriben esos clientes no llegue a tu bandeja. Se cambia en Meta en un par de minutos.');
    }

    /**
     * Los pasos para que los chats vuelvan, en Meta Business Suite (docs/guia-apps-oauth.md §1.7). Los del panel están en
     * `locales/es-CO/other-assistant.json`: si cambia uno, cambia el otro.
     *
     * @return list<string>
     */
    public static function steps(string $brand): array
    {
        return [
            __('Entra a Meta Business Suite (business.facebook.com) y abre «Configuración».'),
            __('Ve a «Cuentas» → «Cuentas de WhatsApp» y elige la de este número. A veces «Cuentas» se llama «Activos del negocio».'),
            __('Toca «Más» → «Enrutamiento de conversaciones» (en inglés, «Conversation routing»).'),
            __('En «Enrutamiento de mensajes», toca «Administrar». Donde aparezca otro asistente, elige la app con la que conectaste este número (:brand) y toca «Aplicar».', ['brand' => $brand]),
        ];
    }

    public static function date(ChannelAccount $account, string $key): ?CarbonImmutable
    {
        $value = ($account->other_assistant ?? [])[$key] ?? null;

        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }

    public static function flag(ChannelAccount $account, string $key): bool
    {
        return (($account->other_assistant ?? [])[$key] ?? false) === true;
    }
}
