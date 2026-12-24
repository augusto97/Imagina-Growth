<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * **El** reloj de la primera respuesta (0.76.0): una sola regla para las métricas de la bandeja, `first_response_seconds` del
 * chat y «Le respondimos tarde» de «Ventas sin cerrar». Antes se contaba desde que se abrió el chat: si la IA contestaba en
 * segundos y siete horas después el cliente pedía una persona, quien le respondía en dos minutos quedaba con siete horas.
 *
 * - **Una persona** (`person`): desde que el cliente empezó a esperarla (`awaiting_since`: su primer mensaje sin respuesta) o
 *   desde que la IA le pasó el chat, lo que haya sido primero. Si nadie esperaba (escribió en un chat que la IA ya atendía o
 *   escribió primero), no hay nada que medir.
 * - **Lo de cada asesor** (`own_seconds`, solo si es distinto): desde que el chat le quedó asignado y, si el negocio guardó
 *   su horario de atención, sin las horas en que está cerrado. Lo que esperó el cliente (`seconds`) sí es el tiempo real.
 * - **La IA** (`ai`): su primera respuesta del ciclo, aparte (evento `first_response` con el actor `ai`).
 * - **Escribir en un chat cerrado** (`reopen`) empieza un ciclo nuevo, como un mensaje del cliente.
 */
final class ResponseClock
{
    /** Actores que no son una persona del equipo (`api`: otro sistema, 0.80.0). */
    public const NOT_PEOPLE = ['ai', 'auto', 'system', 'api'];

    /** Tope de días que se recorren para descontar las horas cerradas; una espera más larga cuenta completa. */
    private const MAX_DAYS = 60;

    /**
     * El negocio escribe en un chat cerrado: empieza un ciclo nuevo (sin guardar). El traspaso y la pausa del ciclo anterior
     * se olvidan, como cuando vuelve a escribir el cliente (`AgentAttention::refresh`). Un mensaje escrito antes del cierre
     * que llega después (la app del celular) es del ciclo que ya terminó: el chat sigue cerrado.
     */
    public static function reopen(Conversation $conversation, CarbonInterface $at): bool
    {
        $closedAt = $conversation->resolved_at;
        if (($conversation->status !== 'closed' && $closedAt === null) || ($closedAt !== null && $at->lessThan($closedAt))) {
            return false;
        }
        $conversation->forceFill(['status' => 'open', 'opened_at' => $at, 'resolved_at' => null, 'first_response_seconds' => null, 'ai_routed_at' => null]);
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        AgentAttention::refresh($conversation, $contact, AgentSettings::current($conversation->workspace_id), true);

        return true;
    }

    /**
     * Lo que tardó en responder la persona que escribe en `$at`, si es la primera del ciclo que atiende a un cliente que
     * esperaba. Se llama **antes** de quitar `awaiting_since`.
     *
     * @return array{seconds: int, own_seconds?: int}|null los datos del evento `first_response`
     */
    public static function person(Conversation $conversation, string $actor, CarbonInterface $at): ?array
    {
        if ($conversation->first_response_seconds !== null || $conversation->opened_at === null || in_array($actor, self::NOT_PEOPLE, true)) {
            return null;
        }
        $since = self::waitingSince($conversation);
        if ($since === null) {
            return null;
        }
        $at = CarbonImmutable::instance($at);
        $seconds = self::between($since, $at);
        $own = self::own($conversation, $actor, $since, $at);

        return ['seconds' => $seconds] + ($own !== $seconds ? ['own_seconds' => $own] : []);
    }

    /** La primera respuesta de la IA en el ciclo, si el cliente esperaba. Se llama **antes** de quitar `awaiting_since`. */
    public static function ai(Conversation $conversation): void
    {
        if ($conversation->awaiting_since === null || $conversation->opened_at === null
            || ConversationEvent::query()->where('conversation_id', $conversation->id)->where('created_at', '>=', $conversation->opened_at)
                ->where('kind', 'message')->where('actor', 'ai')->exists()) {
            return;
        }
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'first_response', 'ai',
            ['seconds' => self::between(CarbonImmutable::instance($conversation->awaiting_since), CarbonImmutable::now())]);
    }

    /** Desde cuándo el cliente espera a una persona en este ciclo, o null si no la espera. */
    private static function waitingSince(Conversation $conversation): ?CarbonImmutable
    {
        $since = $conversation->awaiting_since !== null ? CarbonImmutable::instance($conversation->awaiting_since) : null;
        if ($conversation->handoff_reason === null) {
            return $since;
        }
        // La IA pasó el chat y puede haber seguido respondiendo (0.24.1, `ai_keeps`): ella quita la espera, pero el cliente
        // sigue esperando a la persona desde el traspaso (el primero después de lo último que escribió el equipo).
        $handoff = null;
        $events = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('created_at', '>=', $conversation->opened_at)
            ->where(fn ($q) => $q->where('kind', 'handoff')->orWhere(fn ($q) => $q->where('kind', 'message')->whereNotIn('actor', self::NOT_PEOPLE)))
            ->orderBy('id')->get(['id', 'kind', 'created_at']);
        foreach ($events as $event) {
            $handoff = $event->kind === 'handoff' ? $handoff ?? CarbonImmutable::instance($event->created_at) : null;
        }

        return $since === null || ($handoff !== null && $handoff->lessThan($since)) ? $handoff : $since;
    }

    /** Los segundos que cuentan para quien respondió: desde que el chat fue suyo, dentro del horario de atención guardado. */
    private static function own(Conversation $conversation, string $actor, CarbonImmutable $since, CarbonImmutable $at): int
    {
        if ($conversation->assignee_id === $actor) {
            $assigned = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('created_at', '>', $since)
                ->where('kind', 'assigned')->orderByDesc('id')->first(['id', 'data', 'created_at']);
            if ($assigned !== null && ($assigned->data['user'] ?? null) === PrefixedId::encode(User::ID_PREFIX, $actor)) {
                $since = CarbonImmutable::instance($assigned->created_at);
            }
        }
        $workspace = Workspace::query()->find($conversation->workspace_id);

        return $workspace === null ? self::between($since, $at) : self::openTime($workspace, $since, $at);
    }

    /**
     * Los segundos de `since` a `at` dentro del horario de atención guardado (o de `$hours`, si se da uno); todos, si el negocio no lo guardó.
     *
     * @param  array<string, string|bool|null>|null  $hours
     */
    public static function openTime(Workspace $workspace, CarbonImmutable $since, CarbonImmutable $at, ?array $hours = null): int
    {
        $hours ??= BusinessHours::of($workspace);

        return $hours === null ? self::between($since, $at) : self::openSeconds($workspace, $hours, $since, $at);
    }

    /** @param  array<string, string|bool|null>  $hours */
    private static function openSeconds(Workspace $workspace, array $hours, CarbonImmutable $since, CarbonImmutable $at): int
    {
        $days = (int) ceil(max(0, $since->diffInDays($at))) + 1;
        if ($days > self::MAX_DAYS || BusinessHours::openDays($hours) === []) {
            return self::between($since, $at);
        }
        $open = 0;
        foreach (BusinessHours::intervals($workspace, $hours, $at, $days) as $range) {
            $open += self::between($range['from']->max($since), $range['to']->min($at));
        }

        return $open;
    }

    /** Segundos de `from` a `to`; 0 si `to` es antes. */
    private static function between(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return max(0, (int) $from->diffInSeconds($to, false));
    }
}
