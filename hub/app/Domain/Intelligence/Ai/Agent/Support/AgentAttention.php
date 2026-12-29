<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Tasks\ChatTasks;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Quién atiende cada chat y cuándo responde la IA (0.8.0, inteligencia.md §6.7).
 *
 * **Qué hace la IA en un chat** (`ai_mode`): lo que dicen los ajustes del agente (encendido, «responde por ti» o «te
 * sugiere», a todos o solo a los contactos nuevos), salvo que el chat tenga un motivo para no seguirlos (`ai_hold`):
 * - `person`: alguien del equipo eligió el modo de este chat; se respeta siempre.
 * - `team`: alguien del equipo escribió; la IA vuelve en `ai_resume_at` (horas sin que el equipo escriba) o al
 *   cerrarse el chat.
 * - `handoff`: la IA lo pasó a una persona; vuelve cuando alguien se lo devuelve o en el siguiente ciclo del chat. Si lo
 *   pasó por una falla suya (0.24.1, `SalesAgent::OWN_FAILURES`), `ai_mode` sigue en `auto`: la IA responde lo que puede
 *   mientras nadie del equipo escribe o toma el chat, y una segunda falla lo pasa del todo.
 * - `review` (0.22.0): una respuesta de un tema delicado espera la aprobación de una persona (`ai_review_turn_id`); la IA
 *   no responde en el chat hasta que se apruebe, se descarte o venza (`ResolveAgentReview`).
 * - `task` (0.79.0): corre una acción que inició el equipo (`ChatTask`); al terminar vuelve a lo que había (`EndChatTask`).
 *
 * Con otro asistente en el chat (0.87.0, `OtherAssistant`) no responde aunque `ai_mode` siga en `auto`: al recuperarlo, vuelve sola.
 *
 * **Cuándo responde** (`delay`): siempre al instante; si nadie del equipo responde en `wait_minutes` (fuera del
 * horario, al instante); o solo fuera del horario, y al cerrar lo que quedó sin responder (0.78.0). «Al instante» son unos segundos (`igr-ai.agent.debounce_seconds`):
 * si la persona manda varios mensajes seguidos, la IA contesta una vez a todos. Si la IA ya está conversando en este
 * ciclo, sigue al instante (la persona no espera de nuevo los minutos en cada mensaje).
 */
final class AgentAttention
{
    /** Lo que los ajustes le dan a este chat (sin mirar `ai_hold`). */
    public static function settingsMode(AgentSettings $settings, Conversation $conversation, ?Contact $contact): string
    {
        // Un correo (0.96.0) tiene su propio modo, que nace apagado (`AgentMail`): prender la IA en los chats no la prende ahí, ni al revés.
        $mode = $conversation->isMail() ? AgentMail::modeFor($settings, $conversation) : (string) $settings->default_mode;
        if (! $settings->enabled || ! in_array($mode, ['assist', 'auto'], true)) {
            return 'off';
        }
        if ($settings->attentionRules()['who'] === 'new_contacts' && ! self::isNewContact($contact, $conversation)) {
            return 'off';
        }

        return $mode;
    }

    /**
     * Pone `ai_mode` según los ajustes y el motivo del chat (sin guardar). Con `$newCycle` (el chat estaba cerrado y
     * vuelve a abrirse) se olvidan el traspaso y la pausa del equipo; lo que eligió una persona se queda.
     *
     * @return bool si la IA volvió a un chat que estaba en pausa o traspasado
     */
    public static function refresh(Conversation $conversation, ?Contact $contact, AgentSettings $settings, bool $newCycle, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        $hold = $conversation->ai_hold;
        $resumed = false;
        if ($hold === 'task') {
            // Una acción en curso (0.79.0) sigue aunque empiece otro ciclo; una marca que quedó sin acción viva se quita.
            if (ChatTasks::live($conversation->id) !== null) {
                return false;
            }
            [$hold, $resumed] = [null, true];
        }
        if ($newCycle && $hold !== 'person' && $hold !== null) {
            $hold = null;
            $resumed = true;
        }
        if ($hold === 'team' && $conversation->ai_resume_at !== null && $conversation->ai_resume_at->lessThanOrEqualTo($now)) {
            $hold = null;
            $resumed = true;
        }
        if ($hold === null) {
            // Sin motivo no hay revisión pendiente (0.22.0): una que quedó de un ciclo anterior la vence `igr:agent:reviews`.
            $conversation->forceFill(['ai_hold' => null, 'ai_resume_at' => null, 'handoff_reason' => null, 'handoff_summary' => null, 'ai_review_turn_id' => null,
                'ai_mode' => self::settingsMode($settings, $conversation, $contact)]);
        }

        return $resumed && $conversation->ai_mode !== 'off';
    }

    /**
     * Segundos que espera la IA antes de responder el último mensaje, o null si ahora no le toca (la IA está apagada en
     * el chat, o atiende solo fuera del horario y es horario del equipo).
     */
    public static function delay(Conversation $conversation, AgentSettings $settings, Workspace $workspace, ?CarbonInterface $now = null): ?int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $debounce = max(0, (int) config('igr-ai.agent.debounce_seconds', 5));
        // Una respuesta espera la revisión de una persona (0.22.0): la IA no responde en el chat hasta que se resuelva. Ni mientras lo
        // tenga otro asistente conectado al número (0.87.0).
        if (! $settings->enabled || ! in_array($conversation->ai_mode, ['assist', 'auto'], true) || $conversation->ai_hold === 'review' || OtherAssistant::holds($conversation, $now)) {
            return null;
        }
        // Sugerir no le quita el chat a nadie; y si alguien del equipo le dio el chat a la IA a mano, responde ya.
        if ($conversation->ai_mode === 'assist' || $conversation->ai_hold === 'person' || self::aiAttending($conversation)) {
            return $debounce;
        }
        $rules = $settings->attentionRules();
        $outOfHours = self::outOfHours($workspace, $settings, $now);

        return match ($rules['when']) {
            'no_reply' => $outOfHours && $rules['instant_out_of_hours'] ? $debounce : max($debounce, self::secondsUntil(self::deadline($conversation, $rules['wait_minutes'], $now), $now)),
            'out_of_hours' => $outOfHours ? $debounce : null,
            default => $debounce,
        };
    }

    /**
     * Con «solo fuera de tu horario», a qué hora le toca a la IA un mensaje que llegó en horario (0.78.0): cuando cierra el
     * negocio, si nadie del equipo lo respondió. null si la IA no espera el cierre en este chat.
     */
    public static function atClosing(Conversation $conversation, AgentSettings $settings, Workspace $workspace, ?CarbonInterface $now = null): ?CarbonImmutable
    {
        if (! $settings->enabled || $conversation->ai_mode !== 'auto' || $conversation->ai_hold !== null || $settings->attentionRules()['when'] !== 'out_of_hours'
            || OtherAssistant::holds($conversation, $now)) {
            return null;
        }

        return BusinessHours::closing($workspace, self::teamHours($workspace, $settings), $now);
    }

    /** ¿La IA le contesta sola y ya, sin esperar al equipo ni al cierre (0.96.3)? */
    public static function answersNow(Conversation $conversation, AgentSettings $settings, Workspace $workspace): bool
    {
        $delay = $conversation->ai_mode === 'auto' ? self::delay($conversation, $settings, $workspace) : null;

        return $delay !== null && $delay <= max(0, (int) config('igr-ai.agent.debounce_seconds', 5));
    }

    /**
     * Para la bandeja: si la IA va a responder un chat que espera y a qué hora, o si ahora atiende el equipo.
     *
     * @return array{reply_at: string|null, team_hours: bool}
     */
    public static function status(Conversation $conversation, AgentSettings $settings, Workspace $workspace, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        if (! $settings->enabled || $conversation->ai_mode !== 'auto' || in_array($conversation->ai_hold, ['person', 'review'], true) || OtherAssistant::holds($conversation, $now)
            || self::aiAttending($conversation)) {
            return ['reply_at' => null, 'team_hours' => false];
        }
        $rules = $settings->attentionRules();
        $outOfHours = self::outOfHours($workspace, $settings, $now);
        if ($rules['when'] === 'out_of_hours' && ! $outOfHours) {
            return ['reply_at' => null, 'team_hours' => true];
        }
        if ($rules['when'] !== 'no_reply' || ($outOfHours && $rules['instant_out_of_hours']) || $conversation->awaiting_since === null) {
            return ['reply_at' => null, 'team_hours' => false];
        }
        $at = self::deadline($conversation, $rules['wait_minutes'], $now);

        return ['reply_at' => $at->greaterThan($now) ? $at->toIso8601String() : null, 'team_hours' => false];
    }

    /** La IA ya está conversando en este ciclo: lo último que salió por la bandeja lo escribió ella. */
    public static function aiAttending(Conversation $conversation): bool
    {
        $last = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')
            ->when($conversation->opened_at !== null, fn ($q) => $q->where('created_at', '>=', $conversation->opened_at))
            ->orderByDesc('created_at')->orderByDesc('id')->value('actor');

        return $last === 'ai';
    }

    /**
     * Un contacto nuevo: no ha comprado y no conversó antes de este ciclo (en ningún chat). Sin contacto, se trata
     * como nuevo.
     */
    public static function isNewContact(?Contact $contact, Conversation $conversation): bool
    {
        if ($contact === null) {
            return true;
        }
        if ((int) ($contact->getAttribute('orders_count') ?? 0) > 0) {
            return false;
        }
        $since = $conversation->opened_at ?? now();

        return ! ConversationEvent::query()->where('kind', 'opened')->where('created_at', '<', $since)
            ->whereIn('conversation_id', Conversation::query()->where('contact_id', $contact->id)->select('id'))->exists();
    }

    /**
     * Fuera del horario del equipo: el único horario de Tu negocio, un horario por día (0.34.0, A11) y, sin él, los días
     * y horas que guardaba el agente antes de la 0.8.0 (lunes a viernes de 8:00 a 18:00 por defecto). Un festivo del país
     * del negocio es todo el día fuera de horario si el negocio cierra en festivos (0.26.1, E12): «Solo fuera de tu
     * horario» atiende ese día.
     */
    public static function outOfHours(Workspace $workspace, AgentSettings $settings, ?CarbonInterface $now = null): bool
    {
        return ! BusinessHours::isOpen($workspace, self::teamHours($workspace, $settings), $now);
    }

    /**
     * El horario del equipo: el de Tu negocio o, sin él, el que guardaba el agente (lo usan también la respuesta
     * automática de la bandeja para decir cuándo vuelve el equipo y «Mientras dormías»). Desde la 0.34.0 la migración
     * copia el del agente a Tu negocio; el respaldo queda para un espacio de trabajo que nunca guardó ninguno.
     *
     * @return array<string, string|bool|null>
     */
    public static function teamHours(Workspace $workspace, AgentSettings $settings): array
    {
        $saved = BusinessHours::of($workspace);
        if ($saved !== null) {
            return $saved;
        }
        $legacy = (array) (($settings->handoff_rules ?? [])['hours'] ?? []);

        return isset($legacy['days']) ? BusinessHours::fromLegacy($legacy) : BusinessHours::DEFAULT;
    }

    private static function deadline(Conversation $conversation, int $minutes, CarbonImmutable $now): CarbonImmutable
    {
        $since = $conversation->awaiting_since !== null ? CarbonImmutable::instance($conversation->awaiting_since) : $now;

        return $since->addMinutes(min($minutes, (int) config('igr-ai.agent.max_wait_minutes', 120)));
    }

    private static function secondsUntil(CarbonImmutable $at, CarbonImmutable $now): int
    {
        return max(0, (int) ceil($now->diffInSeconds($at, false)));
    }
}
