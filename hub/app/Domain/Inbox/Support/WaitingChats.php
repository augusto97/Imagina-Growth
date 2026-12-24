<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;

/**
 * **La** regla de los chats que esperan a una persona (0.26.1, E11; una sola desde la 0.84.0, auditoría 84 R28): abiertos,
 * de contactos del negocio, que la IA pasó a una persona o esperan su aprobación (`HOLDS`), o a los que nadie ha
 * respondido. Con la IA respondiendo sola, un mensaje sin respuesta cuenta después de `AI_GRACE_MINUTES`; sin ella, desde
 * el primer minuto. La usan la vista «Necesitan a una persona» de la bandeja, su número y «Atender el siguiente», el
 * número del menú (`InboxQuery::badge`, `waiting`), el Inicio, «Para hoy», «Mientras no estabas», Conversaciones, el
 * resumen diario y el panel de la agencia: una cifra nunca dice más ni menos chats de los que se ven al abrir la lista.
 * No la repitas: un chat «en espera» (`pending`) o cerrado no espera a nadie, y los de familia, amigos, equipo y
 * proveedores van aparte, en «Personales».
 *
 * Antes la bandeja y el menú solo contaban los que pasó la IA: el Inicio decía «3 esperan» y la lista mostraba 2, y en un
 * negocio sin la IA la vista salía vacía aunque nadie hubiera respondido.
 */
final class WaitingChats
{
    /** La IA pasó el chat a una persona (`handoff`) o una respuesta suya espera aprobación (`review`, 0.22.0). */
    public const HOLDS = ['handoff', 'review'];

    /** Con la IA respondiendo sola, un mensaje de hace menos de estos minutos todavía le toca a ella. */
    public const AI_GRACE_MINUTES = 2;

    /** Desde hace cuántas horas escribió el cliente para decir que la IA lo está atendiendo «ahora» (0.88.0). */
    private const AI_NOW_HOURS = 24;

    /** La bandeja pide sus números todo el tiempo: si la IA responde sola se recuerda este rato (siete consultas menos). */
    private const REMEMBER_SECONDS = 60;

    /**
     * Los que esperan a una persona, con todo: abiertos y solo de contactos del negocio.
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function waiting(Builder|QueryBuilder $query, CarbonInterface $cutoff, string $table = 'conversations'): Builder|QueryBuilder
    {
        self::unattended($query->where($table.'.status', 'open'), $cutoff, $table);
        ContactRelationship::onlyBusiness($query, $table.'.contact_id');

        return $query;
    }

    /**
     * Solo la condición, sin el estado ni la relación: para una lista que ya los filtra (la vista de la bandeja).
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function unattended(Builder|QueryBuilder $query, CarbonInterface $cutoff, string $table = 'conversations'): Builder|QueryBuilder
    {
        $query->where(fn ($q) => $q->whereIn($table.'.ai_hold', self::HOLDS)->orWhere($table.'.awaiting_since', '<=', $cutoff));

        return $query;
    }

    /**
     * Desde cuándo espera cada uno (0.88.0, en SQL): el primer mensaje sin respuesta o, si la IA que lo pasó respondió después, lo
     * último que escribió. La única definición: la usan el Inicio, la agencia, «Ahora» y el orden y el filtro de la bandeja.
     *
     * @return literal-string
     */
    public static function sinceSql(): string
    {
        return 'COALESCE(conversations.awaiting_since, conversations.last_inbound_at)';
    }

    /**
     * Las dos cosas para un chat ya leído (0.88.0): desde cuándo espera a una persona, o null si no espera a ninguna. Con ella la fila
     * de la lista dice el mismo tiempo que «Ahora» (`InboxNowTest` las compara).
     */
    public static function since(Conversation $chat, ?Contact $contact, CarbonInterface $cutoff): ?CarbonInterface
    {
        $since = $chat->awaiting_since;
        $unattended = in_array($chat->ai_hold, self::HOLDS, true) || ($since !== null && $since->lessThanOrEqualTo($cutoff));

        return $chat->status === 'open' && $unattended && ContactRelationship::contactIsBusiness($contact) ? $since ?? $chat->last_inbound_at : null;
    }

    /**
     * De los que esperan a una persona, los que llevan más de ese tiempo (0.88.0): «5 clientes llevan más de 15 minutos» de «Ahora»,
     * la lista que abre y «Avísame».
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function longerThan(Builder|QueryBuilder $query, CarbonInterface $before): Builder|QueryBuilder
    {
        $query->whereRaw(self::sinceSql().' <= ?', [$before]);

        return $query;
    }

    /**
     * Lo contrario (0.88.0, «Ahora»): los que la IA atiende sola en este momento. Responde ella en ese chat (por los ajustes o porque
     * alguien se lo dio, `person`), nadie la pausó ni lo pasó a una persona, el cliente escribió en las últimas 24 horas y no está
     * esperando. Sin el estado ni la relación, como `unattended`.
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function aiAlone(Builder|QueryBuilder $query, CarbonInterface $cutoff, string $table = 'conversations'): Builder|QueryBuilder
    {
        $query->where($table.'.ai_mode', 'auto')->where(fn ($q) => $q->whereNull($table.'.ai_hold')->orWhere($table.'.ai_hold', 'person'))
            ->where($table.'.last_inbound_at', '>=', CarbonImmutable::now()->subHours(self::AI_NOW_HOURS))
            ->where(fn ($q) => $q->whereNull($table.'.awaiting_since')->orWhere($table.'.awaiting_since', '>', $cutoff));

        return $query;
    }

    /**
     * La IA responde sola en este espacio de trabajo: el agente prendido y la IA disponible (`AiAvailability`, 0.26.1).
     * Sin ella, un chat espera a una persona desde el primer minuto.
     */
    public static function aiAnswers(string $workspaceId): bool
    {
        $settings = AgentSettings::current($workspaceId);

        return $settings->enabled && $settings->default_mode !== 'off' && app(AiAvailability::class)->reason($workspaceId) === null;
    }

    /** Desde cuándo un mensaje sin respuesta ya espera a una persona; sin `$aiAnswers` se mira ahora mismo. */
    public static function cutoff(string $workspaceId, ?bool $aiAnswers = null): CarbonImmutable
    {
        return CarbonImmutable::now()->subMinutes(($aiAnswers ?? self::aiAnswers($workspaceId)) ? self::AI_GRACE_MINUTES : 0);
    }

    /** Lo mismo para la bandeja y el número del menú, que se piden todo el tiempo: si la IA responde se recuerda un minuto. */
    public static function inboxCutoff(string $workspaceId): CarbonImmutable
    {
        return self::cutoff($workspaceId, (bool) Cache::remember(RedisKey::for($workspaceId, 'inbox:ai-answers'), self::REMEMBER_SECONDS,
            fn (): int => self::aiAnswers($workspaceId) ? 1 : 0));
    }
}
