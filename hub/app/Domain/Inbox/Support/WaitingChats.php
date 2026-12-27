<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Cache\RequestMemo;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla de los chats que esperan a una persona (0.26.1, E11; una sola desde la 0.84.0, auditoría 84 R28): abiertos,
 * de contactos del negocio, que la IA pasó a una persona o esperan su aprobación (`HOLDS`), en los que la IA le preguntó
 * algo al equipo y nadie contesta (0.87.0, `asking`), o a los que nadie ha respondido. Con la IA respondiendo sola, un mensaje sin respuesta cuenta después de `AI_GRACE_MINUTES`; sin ella, desde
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

    /** Hasta cuántos chats con una pregunta de la IA se comparan por lista (`asking`); si hay más, por subconsulta. */
    private const ASKING_LIST = 500;

    /** Desde hace cuántas horas escribió el cliente para decir que la IA lo está atendiendo «ahora» (0.88.0). */
    private const AI_NOW_HOURS = 24;

    /** La bandeja pide sus números todo el tiempo: si la IA responde sola se recuerda este rato (siete consultas menos). */
    private const REMEMBER_SECONDS = 60;

    /**
     * Los chats en los que la IA le preguntó algo al equipo y nadie ha contestado (0.87.0, `TeamQuestion`). Casi nunca hay más de unos
     * pocos: se buscan antes y los chats se comparan con esa lista (con 15.000 abiertos, una subconsulta los recorría en 25 ms).
     *
     * @param  list<string>  $workspaceIds
     * @return list<string>|QueryBuilder
     */
    public static function asking(array $workspaceIds): array|QueryBuilder
    {
        $asks = DB::table('ai_team_questions')->whereIn('workspace_id', $workspaceIds)->where('status', 'pending');
        $ids = RequestMemo::current()->remember('inbox.asking', implode(',', $workspaceIds),
            fn (): array => array_values(array_map('strval', (clone $asks)->distinct()->limit(self::ASKING_LIST + 1)->pluck('conversation_id')->all())), 4);

        return count($ids) > self::ASKING_LIST ? self::askingNow($workspaceIds) : $ids;
    }

    /**
     * Los mismos, leídos por la consulta que los use y sin recordar nada (0.93.0): para decidir si algo sigue haciendo falta un instante
     * después de que alguien contestó.
     *
     * @param  list<string>  $workspaceIds
     */
    public static function askingNow(array $workspaceIds): QueryBuilder
    {
        return DB::table('ai_team_questions')->whereIn('workspace_id', $workspaceIds)->where('status', 'pending')->select('conversation_id');
    }

    /**
     * Los que esperan a una persona, con todo: abiertos y solo de contactos del negocio.
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @param  list<string>|QueryBuilder  $asking  los de `asking()`
     * @return TQuery
     */
    public static function waiting(Builder|QueryBuilder $query, CarbonInterface $cutoff, array|QueryBuilder $asking, string $table = 'conversations'): Builder|QueryBuilder
    {
        self::unattended($query->where($table.'.status', 'open'), $cutoff, $asking, $table);
        ContactRelationship::onlyBusiness($query, $table.'.contact_id');

        return $query;
    }

    /**
     * Solo la condición, sin el estado ni la relación: para una lista que ya los filtra (la vista de la bandeja).
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @param  list<string>|QueryBuilder  $asking  los de `asking()`
     * @return TQuery
     */
    public static function unattended(Builder|QueryBuilder $query, CarbonInterface $cutoff, array|QueryBuilder $asking, string $table = 'conversations'): Builder|QueryBuilder
    {
        $query->where(fn ($q) => $q->whereIn($table.'.ai_hold', self::HOLDS)->orWhere($table.'.awaiting_since', '<=', $cutoff)
            ->when($asking !== [], fn ($q) => $q->orWhereIn($table.'.id', $asking)));

        return $query;
    }

    /**
     * Primero lo que la IA le pregunta al equipo (0.87.0): se contesta en segundos, tiene hora y el cliente ya oyó «te confirmo». Va antes
     * del orden de cada lista (desde cuándo esperan).
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @param  list<string>|QueryBuilder  $asking  los de `asking()`
     * @return TQuery
     */
    public static function askingFirst(Builder|QueryBuilder $query, array|QueryBuilder $asking): Builder|QueryBuilder
    {
        if ($asking instanceof QueryBuilder) {
            $query->orderByDesc((clone $asking)->whereColumn('ai_team_questions.conversation_id', 'conversations.id')->select(DB::raw('1'))->limit(1));
        } elseif ($asking !== []) {
            $query->orderByRaw('conversations.id IN ('.implode(',', array_fill(0, count($asking), '?')).') DESC', $asking);
        }

        return $query;
    }

    /**
     * De estos chats, en cuáles pregunta algo la IA: para decirlo en cada fila.
     *
     * @param  list<string>|QueryBuilder  $asking  los de `asking()`
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function askingAmong(array|QueryBuilder $asking, array $ids): array
    {
        if ($asking instanceof QueryBuilder) {
            return $ids === [] ? [] : array_values(array_map('strval', (clone $asking)->whereIn('conversation_id', $ids)->distinct()->pluck('conversation_id')->all()));
        }

        return array_values(array_intersect($ids, $asking));
    }

    /**
     * Desde cuándo espera cada uno (0.88.0, en SQL): el primer mensaje sin respuesta o, si la IA pasó el chat a una persona, desde que
     * lo pasó, aunque ella le siga contestando (`person_since`). La única definición: la usan el Inicio, la agencia, «Ahora» y el orden y
     * el filtro de la bandeja. En PHP, `start`.
     *
     * @return literal-string
     */
    public static function sinceSql(): string
    {
        return 'COALESCE('.self::clockSql().', conversations.last_inbound_at)';
    }

    /**
     * `clock` en SQL: null si nadie está esperando.
     *
     * @return literal-string
     */
    public static function clockSql(): string
    {
        return "COALESCE(IF(conversations.ai_hold = 'handoff', conversations.person_since, NULL), conversations.awaiting_since)";
    }

    /** Lo mismo para un chat ya leído: por esta hora se ordena la lista. Si espera o no, lo dice `since`. */
    public static function start(Conversation $chat): ?CarbonInterface
    {
        return self::clock($chat) ?? $chat->last_inbound_at;
    }

    /**
     * Desde cuándo corre el reloj de la respuesta (0.88.0), o null si nadie está esperando: el primer mensaje sin respuesta o el traspaso
     * de la IA. Una respuesta de la IA después de pasar el chat no lo reinicia: el cliente sigue esperando a la persona.
     */
    public static function clock(Conversation $chat): ?CarbonInterface
    {
        return ($chat->ai_hold === 'handoff' ? $chat->person_since : null) ?? $chat->awaiting_since;
    }

    /**
     * Las dos cosas para un chat ya leído (0.88.0): desde cuándo espera a una persona, o null si no espera a ninguna. Con ella la fila
     * de la lista dice el mismo tiempo que «Ahora» (`InboxNowTest` las compara).
     *
     * @param  bool  $asks  la IA le preguntó algo al equipo en este chat y nadie ha contestado (`askingAmong`)
     */
    public static function since(Conversation $chat, ?Contact $contact, CarbonInterface $cutoff, bool $asks): ?CarbonInterface
    {
        $unattended = $asks || in_array($chat->ai_hold, self::HOLDS, true) || ($chat->awaiting_since !== null && $chat->awaiting_since->lessThanOrEqualTo($cutoff));

        return $chat->status === 'open' && $unattended && ContactRelationship::contactIsBusiness($contact) ? self::start($chat) : null;
    }

    /**
     * De los que esperan a una persona, los que llevan más de ese tiempo (0.88.0): «5 clientes llevan más de 15 minutos» de «Ahora»,
     * la lista que abre y «Avísame». Un correo no lleva mucho hasta que pasa su propio tiempo (0.96.0, `lateBefore`).
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function longerThan(Builder|QueryBuilder $query, Workspace $workspace, int $minutes): Builder|QueryBuilder
    {
        $query->whereRaw(self::lateSql(), self::lateBefore($workspace, $minutes));

        return $query;
    }

    /**
     * ¿Lleva más de ese tiempo?, en SQL: con lo que da `lateBefore`.
     *
     * @return literal-string
     */
    public static function lateSql(): string
    {
        return self::sinceSql()." <= IF(conversations.thread_key = '', ?, ?)";
    }

    /**
     * Antes de cuándo tuvo que empezar la espera para llevar más de esos minutos: en un chat y en un correo, donde cuenta el mayor entre esos
     * minutos y el tiempo del correo (`ServiceLevel`, `mail_minutes`).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function lateBefore(Workspace $workspace, int $minutes): array
    {
        $now = CarbonImmutable::now();

        return [$now->subMinutes($minutes), $now->subMinutes(max($minutes, ServiceLevel::of($workspace)['response']['mail_minutes']))];
    }

    /**
     * Lo contrario (0.88.0, «Ahora»): los que la IA atiende sola en este momento. Responde ella en ese chat (por los ajustes o porque
     * alguien se lo dio, `person`), nadie la pausó ni lo pasó a una persona, el cliente escribió en las últimas 24 horas, no está
     * esperando y ella no le preguntó nada al equipo. Sin el estado ni la relación, como `unattended`.
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @param  list<string>|QueryBuilder  $asking  los de `asking()`
     * @return TQuery
     */
    public static function aiAlone(Builder|QueryBuilder $query, CarbonInterface $cutoff, array|QueryBuilder $asking, string $table = 'conversations'): Builder|QueryBuilder
    {
        $query->where($table.'.ai_mode', 'auto')->where(fn ($q) => $q->whereNull($table.'.ai_hold')->orWhere($table.'.ai_hold', 'person'))
            ->where($table.'.last_inbound_at', '>=', CarbonImmutable::now()->subHours(self::AI_NOW_HOURS))
            ->where(fn ($q) => $q->whereNull($table.'.awaiting_since')->orWhere($table.'.awaiting_since', '>', $cutoff));
        if ($asking !== []) {
            $query->whereNotIn($table.'.id', $asking);
        }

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
