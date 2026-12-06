<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Brief\LeadBrief;

/**
 * Lo que el agente aprendió del equipo, para sus instrucciones (0.12.0, inteligencia.md §6.9).
 *
 * - `active()`: las lecciones que usa (las más recientes, hasta `igr-ai.learning.max_active`). Van en el `system` de
 *   `PromptBuilder` (cambian poco: la caché casi no se rompe) y las de datos cuentan como hechos para `ReplyGuard`.
 * - `queueFromTeamReply()`: cuando alguien del equipo escribe en un chat donde la IA no respondió sola el último mensaje
 *   del cliente (dejó una sugerencia o pasó el chat porque no sabía), encola `LearnFromTeam` para ver qué se aprende.
 * - `hash()` y `similar()` unen las repetidas: lo mismo aprendido dos veces suma `times` en lugar de otra lección.
 */
final class AgentLessons
{
    /** Traspasos de los que se aprende: no sabía, no pudo respaldar una cifra o no supo qué decir. */
    public const LEARN_FROM_HANDOFFS = ['needs_person', 'unverified_numbers', 'empty_reply'];

    /** @return list<AgentLesson> */
    public static function active(string $workspaceId): array
    {
        return array_values(AgentLesson::query()->where('workspace_id', $workspaceId)->where('status', 'active')
            ->orderByDesc('updated_at')->limit(max(1, (int) config('igr-ai.learning.max_active', 40)))->get()->all());
    }

    /** @param list<AgentLesson> $lessons */
    public static function prompt(array $lessons): string
    {
        $lines = array_values(array_filter(array_map(fn (AgentLesson $l) => trim($l->lesson), $lessons), fn (string $t) => $t !== ''));

        return $lines === [] ? '' : '- '.implode("\n- ", $lines);
    }

    /**
     * Los datos del negocio que aprendió (con sus cifras): `ReplyGuard` los cuenta como hechos, igual que la ficha.
     *
     * @param  list<AgentLesson>  $lessons
     */
    public static function facts(array $lessons): string
    {
        return implode("\n", array_map(fn (AgentLesson $l) => $l->lesson, array_values(array_filter($lessons, fn (AgentLesson $l) => $l->kind === 'fact'))));
    }

    public static function hash(string $text): string
    {
        return sha1(LeadBrief::normalize($text));
    }

    /** Un dato del negocio si la IA lo dijo o si trae cifras (siempre pasa por una persona antes de usarse). */
    public static function kindOf(string $text, ?string $suggested = null): string
    {
        return $suggested === 'fact' || preg_match('/\d/u', $text) === 1 ? 'fact' : 'behavior';
    }

    /** Dos lecciones que dicen lo mismo con otras palabras (las mismas palabras con contenido, casi todas). */
    public static function similar(string $a, string $b): bool
    {
        $x = array_values(array_unique(array_map(fn (string $t) => mb_substr($t, 0, 5), KnowledgeText::terms($a))));
        $y = array_values(array_unique(array_map(fn (string $t) => mb_substr($t, 0, 5), KnowledgeText::terms($b))));
        if ($x === [] || $y === []) {
            return false;
        }
        $shared = count(array_intersect($x, $y));

        return $shared >= 3 && $shared / max(count($x), count($y)) >= 0.8;
    }

    /**
     * Alguien del equipo respondió en el chat: si la IA había dejado una sugerencia para el último mensaje del cliente o
     * pasó el chat porque no sabía, se mira (unos segundos después, por si escribe más de un mensaje) qué se aprende.
     */
    public static function queueFromTeamReply(Conversation $conversation): void
    {
        $settings = AgentSettings::current($conversation->workspace_id);
        if (! $settings->enabled || $settings->learningRules()['mode'] === 'off') {
            return;
        }
        $last = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->orderByDesc('id')->first();
        if ($last === null) {
            return;
        }
        $turn = AgentTurn::query()->where('conversation_id', $conversation->id)->where('inbound_message_id', $last->id)
            ->where('is_test', false)->orderByDesc('id')->first();
        if ($turn === null || ! self::learnable($turn)) {
            return;
        }
        LearnFromTeam::dispatch($conversation->workspace_id, $conversation->id, $turn->id)
            ->delay(max(0, (int) config('igr-ai.learning.lesson_delay_seconds', 90)));
    }

    /** Un turno del que se puede aprender: sugerencia, revisión aprobada con cambios o traspaso por no saber, y que no se haya mirado ya. */
    public static function learnable(AgentTurn $turn): bool
    {
        if (array_key_exists('lesson', (array) ($turn->validation ?? []))) {
            return false;
        }

        return $turn->status === 'suggested'
            // Una respuesta del revisor que la persona aprobó con cambios (0.22.0) cuenta como respuesta del equipo.
            || ($turn->status === 'awaiting_approval' && $turn->approval_status === 'edited')
            || ($turn->status === 'handoff' && in_array((string) $turn->handoff_reason, self::LEARN_FROM_HANDOFFS, true));
    }
}
