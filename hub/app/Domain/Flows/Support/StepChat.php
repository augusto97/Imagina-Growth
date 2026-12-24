<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Flows\Watches\WatchedRun;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonInterface;

/**
 * ¿Un paso de una automatización todavía puede tocar este chat (0.93.0)? Si alguien del equipo lo tomó o le contestó mientras tanto, ya se está
 * haciendo cargo: la automatización no se lo quita, no se lo cierra ni le cambia nada. Tampoco cierra ni deja en espera a un cliente que
 * escribió después de lo último que ella miró. Ante la duda no actúa, y el recorrido dice por qué (`details.reason`).
 *
 * Se mira con la fila del chat bloqueada, en la misma transacción que lo cambia.
 */
final class StepChat
{
    /** Estos dos solo anotan: también sirven en un chat cerrado. */
    private const NOTES = [NodeTypes::CHAT_LABEL, NodeTypes::CHAT_NOTE];

    /** Lo que hace alguien del equipo cuando se encarga de un chat (`conversation_events.kind`). */
    private const HANDLES = ['message', 'assigned', 'unassigned', 'team', 'status', 'ai_mode', 'handoff', 'chat_task', 'call'];

    /** @return array{reason: string, by?: string}|null null si puede; `by`, quién lo tiene (`usr_…`) */
    public static function why(FlowRun $run, Conversation $chat, string $step): ?array
    {
        $why = match (true) {
            $chat->isBlocked() => 'blocked',
            in_array($step, self::NOTES, true) => null,
            $chat->status === 'closed' => 'closed',
            $step === NodeTypes::ASSIGN_AGENT => null, // pasárselo a quien sí está no toca la respuesta de la IA que espera aprobación
            $chat->ai_hold === 'review' => 'review',
            $chat->ai_hold === 'task' => 'chat_busy',
            default => null,
        };
        if ($why !== null) {
            return ['reason' => $why];
        }
        $who = self::handledBy($run, $chat);
        if ($who !== null) {
            return ['reason' => 'taken'] + ($who !== '' ? ['by' => $who] : []);
        }

        return in_array($step, [NodeTypes::CHAT_CLOSE, NodeTypes::CHAT_PENDING], true) && $chat->awaiting_since !== null && $chat->last_inbound_at?->greaterThan(self::looked($run)) === true
            ? ['reason' => 'client_waiting'] : null;
    }

    /** Quién del equipo se está encargando desde que empezó el recorrido (`usr_…`; '' si contestó desde el celular), o null si nadie. */
    private static function handledBy(FlowRun $run, Conversation $chat): ?string
    {
        // Lo que empezó con algo que hizo una persona (cerró el chat, movió el lead) no se frena por eso mismo; lo que no pasaba, sí mira desde ese segundo.
        $did = ConversationEvent::query()->where('conversation_id', $chat->id)->where('created_at', WatchedRun::thing($run) !== null ? '>=' : '>', $run->started_at)
            ->whereIn('kind', self::HANDLES)->orderByDesc('id')->get(['actor'])->first(fn (ConversationEvent $e): bool => ChatActor::isTeam($e->actor));
        if ($did !== null) {
            return PrefixedId::isUlid($did->actor) ? PrefixedId::encode(User::ID_PREFIX, $did->actor) : '';
        }

        return HeldSends::pending($chat->id) ? '' : null; // le escribió hace un instante y todavía lo puede deshacer
    }

    /** Lo último que la automatización miró del chat: cuando empezó, o cuando la despertó lo que esperaba (que el cliente respondiera). */
    private static function looked(FlowRun $run): CarbonInterface
    {
        $woken = FlowRunStep::query()->where('run_id', $run->id)->where('outcome', 'continue')->whereRaw("JSON_VALUE(details, '$.branch') = 'event'")->orderByDesc('executed_at')->first()?->executed_at;

        return $woken !== null && $woken->greaterThan($run->started_at) ? $woken : $run->started_at;
    }
}
