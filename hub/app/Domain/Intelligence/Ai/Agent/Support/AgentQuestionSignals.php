<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use Carbon\CarbonInterface;

/**
 * Lo que el agente revisa para saber qué preguntarle al dueño (0.13.0, inteligencia.md §6.10). Solo hechos de sus
 * conversaciones, sin nombres, correos ni teléfonos:
 *
 * - `gap`: preguntas de clientes que buscó y no encontró («Preguntas sin responder»), con cuántas veces las hicieron.
 * - `handoff`: chats que pasó a una persona porque no sabía, no pudo respaldar una cifra o no supo qué decir, con lo que
 *   respondió el equipo después (si respondió).
 * - `wrong`: respuestas que alguien marcó como error en la revisión.
 * - `reply`: algunas de sus respuestas recientes, para revisarse a sí mismo (lo que dijo sin estar seguro).
 *
 * Lo que ya sirvió para una pregunta (pendiente, respondida o descartada) no vuelve a entrar.
 */
final class AgentQuestionSignals
{
    private const MAX_GAPS = 15;

    private const MAX_HANDOFFS = 10;

    private const MAX_WRONG = 5;

    private const MAX_REPLIES = 12;

    private const TEXT_CHARS = 400;

    /**
     * @return list<array{id: string, kind: string, customer: string, ai: string, team: string, times: int, gap: ?string, turn: ?string}>
     */
    public static function collect(string $workspaceId, CarbonInterface $since): array
    {
        [$usedGaps, $usedTurns] = self::used($workspaceId);
        $signals = [];

        $gaps = KnowledgeGap::query()->where('workspace_id', $workspaceId)->where('status', 'open')
            ->where(fn ($q) => $q->where('last_asked_at', '>=', $since)->orWhere('times', '>=', 2))
            ->orderByDesc('times')->orderByDesc('last_asked_at')->limit(self::MAX_GAPS + count($usedGaps))->get()
            ->reject(fn (KnowledgeGap $g) => isset($usedGaps[$g->id]))->take(self::MAX_GAPS);
        foreach ($gaps as $gap) {
            $signals[] = self::signal('gap', (string) $gap->question, '', '', (int) $gap->times, $gap->id, null);
        }

        $turns = AgentTurn::query()->where('workspace_id', $workspaceId)->where('is_test', false)->where('created_at', '>=', $since)
            ->whereNotNull('inbound_message_id')->orderByDesc('id')->limit(300)->get()
            // Ni los que ya son de un asunto de «Lo que más te frena» (0.89.0).
            ->reject(fn (AgentTurn $t) => isset($usedTurns[$t->id]) || (string) $t->friction_id > FrictionSignals::WAITING);
        $handoffs = $turns->filter(fn (AgentTurn $t) => $t->status === 'handoff' && in_array((string) $t->handoff_reason, AgentLessons::LEARN_FROM_HANDOFFS, true))->take(self::MAX_HANDOFFS);
        $wrong = $turns->filter(fn (AgentTurn $t) => $t->review_status === 'wrong' && ! $handoffs->contains('id', $t->id))->take(self::MAX_WRONG);
        $replies = $turns->filter(fn (AgentTurn $t) => in_array($t->status, ['replied', 'suggested'], true) && $t->review_status !== 'wrong')->take(self::MAX_REPLIES);

        foreach ([['handoff', $handoffs], ['wrong', $wrong], ['reply', $replies]] as [$kind, $list]) {
            foreach ($list as $turn) {
                $customer = self::customerText($turn);
                if ($customer === '') {
                    continue;
                }
                $team = $kind === 'reply' ? '' : self::teamText($turn);
                $signals[] = self::signal($kind, $customer, self::aiText($turn), $team, 1, null, $turn->id);
            }
        }

        foreach ($signals as $i => $s) {
            $signals[$i]['id'] = 's'.($i + 1);
        }

        return $signals;
    }

    /** ¿Hay algo nuevo que revisar? (barato: sin leer los textos) */
    public static function hasNew(string $workspaceId, CarbonInterface $since): bool
    {
        return KnowledgeGap::query()->where('workspace_id', $workspaceId)->where('status', 'open')->where('last_asked_at', '>=', $since)->exists()
            || AgentTurn::query()->where('workspace_id', $workspaceId)->where('is_test', false)->where('created_at', '>=', $since)
                ->where(fn ($q) => $q->where(fn ($h) => $h->where('status', 'handoff')->whereIn('handoff_reason', AgentLessons::LEARN_FROM_HANDOFFS))
                    ->orWhere('review_status', 'wrong'))->exists();
    }

    /**
     * Las preguntas sin responder y los turnos que ya usó alguna pregunta.
     *
     * @return array{0: array<string, true>, 1: array<string, true>}
     */
    private static function used(string $workspaceId): array
    {
        $gaps = [];
        $turns = [];
        foreach (AgentQuestion::query()->where('workspace_id', $workspaceId)->orderByDesc('id')->limit(500)->pluck('refs') as $refs) {
            $refs = is_array($refs) ? $refs : (array) json_decode((string) $refs, true);
            foreach ((array) ($refs['gaps'] ?? []) as $id) {
                $gaps[(string) $id] = true;
            }
            foreach ((array) ($refs['turns'] ?? []) as $id) {
                $turns[(string) $id] = true;
            }
        }

        return [$gaps, $turns];
    }

    /** @return array{id: string, kind: string, customer: string, ai: string, team: string, times: int, gap: ?string, turn: ?string} */
    private static function signal(string $kind, string $customer, string $ai, string $team, int $times, ?string $gap, ?string $turn): array
    {
        return ['id' => '', 'kind' => $kind, 'customer' => self::clean($customer), 'ai' => self::clean($ai), 'team' => self::clean($team),
            'times' => max(1, $times), 'gap' => $gap, 'turn' => $turn];
    }

    private static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) PiiScrubber::scrub($text)));

        return mb_strlen($text) > self::TEXT_CHARS ? mb_substr($text, 0, self::TEXT_CHARS - 1).'…' : $text;
    }

    /** Lo que escribió el cliente: el mensaje del turno y los dos anteriores seguidos (una ráfaga). */
    public static function customerText(AgentTurn $turn): string
    {
        $inbound = Message::query()->find($turn->inbound_message_id);
        if ($inbound === null) {
            return '';
        }
        $previous = Message::query()->where('conversation_id', $inbound->conversation_id)->where('id', '<', $inbound->id)->orderByDesc('id')->limit(2)->get()->reverse();
        $lines = [];
        foreach ($previous as $m) {
            if ($m->direction !== 'in') {
                $lines = [];

                continue;
            }
            $lines[] = trim(SharedContent::forAi((array) $m->payload));
        }
        $lines[] = trim(SharedContent::forAi((array) $inbound->payload));

        return implode(' / ', array_filter($lines));
    }

    private static function aiText(AgentTurn $turn): string
    {
        if ($turn->reply_message_id !== null) {
            $reply = Message::query()->find($turn->reply_message_id);

            return $reply !== null ? trim(SharedContent::forAi((array) $reply->payload)) : '';
        }

        return trim((string) ($turn->suggestion ?? ''));
    }

    /** Lo que respondió alguien del equipo después del mensaje (bandeja o celular), sin lo de la IA. */
    private static function teamText(AgentTurn $turn): string
    {
        return implode(' / ', self::teamMessages($turn, 3));
    }

    /** @return list<string> los primeros mensajes del equipo después del que atendió ese turno */
    public static function teamMessages(AgentTurn $turn, int $limit, ?CarbonInterface $until = null): array
    {
        if ($turn->conversation_id === null) {
            return [];
        }

        return array_values(Message::query()->where('conversation_id', $turn->conversation_id)->where('direction', 'out')
            ->whereIn('source_type', ['inbox', ...BusinessAppMessages::SOURCES])->where('id', '>', (string) $turn->inbound_message_id)
            ->where(fn ($q) => $q->whereNull('idempotency_key')->orWhere(fn ($q) => $q->where('idempotency_key', 'not like', 'agent:%')->where('idempotency_key', 'not like', AutoReply::KEY_PREFIX.'%')))
            ->when($until !== null, fn ($q) => $q->where('created_at', '<=', $until))
            ->orderBy('id')->limit($limit)->get()
            ->map(fn (Message $m) => trim(SharedContent::withoutSentFiles((array) $m->payload)))->filter()->all());
    }
}
