<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Intelligence\Ai\Agent\Support\ReviewTopics;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use Illuminate\Support\Facades\Cache;

/**
 * El revisor retiene una respuesta (0.22.0, docs/diseno/acciones-revisor.md §3.3): en modo automático, con un tema
 * delicado, la respuesta ya validada no sale. El turno queda `awaiting_approval` con la respuesta como sugerencia (con
 * las opciones escritas si traía botones), el tema y cuándo vence; el chat guarda `ai_review_turn_id` y `ai_hold =
 * review` (la IA no vuelve a responder ahí hasta que se resuelva; el motivo de antes queda en el turno para devolverlo).
 * Si está encendido, al cliente le sale el texto de espera (una vez por chat cada 30 min). Evento `review_requested` y
 * aviso `agent.review` a quien atiende el chat (push con «Revisar»).
 */
final class HoldAgentReply
{
    /** Cada cuánto, como mucho, se le dice al cliente que lo están revisando en el mismo chat. */
    private const HOLD_EVERY_SECONDS = 1800;

    public function __construct(private readonly AiServiceMessage $messages) {}

    public function handle(AgentRun $run, AgentTurn $turn, Conversation $conversation, string $reply, string $topic): void
    {
        $rules = $run->settings->reviewRules();
        $suggestion = $run->interactive !== null ? WhatsAppInteractive::asText(WhatsAppInteractive::withBody($run->interactive, $reply)) : $reply;
        $why = $run->reviewRequest !== null && $run->reviewRequest['why'] !== '' ? (string) PiiScrubber::scrub($run->reviewRequest['why']) : null;
        $previous = $conversation->ai_review_turn_id;
        $described = ReviewTopics::describe($run->settings, $topic);
        $validation = (array) ($turn->validation ?? []);
        $validation['review'] = $described + ['why' => $why, 'prior_hold' => $conversation->ai_hold === 'review' ? null : $conversation->ai_hold];
        $turn->forceFill([
            'status' => 'awaiting_approval', 'suggestion' => $suggestion, 'approval_topic' => mb_substr($topic, 0, 40), 'approval_status' => 'pending',
            'approval_due_at' => now()->addMinutes($rules['timeout_minutes']), 'validation' => $validation,
        ])->save();
        // Una revisión anterior del mismo chat que seguía pendiente queda reemplazada por esta (no deberían convivir).
        if ($previous !== null && $previous !== $turn->id) {
            AgentTurn::query()->whereKey($previous)->where('approval_status', 'pending')->update(['approval_status' => 'replaced']);
        }
        $conversation->forceFill(['ai_hold' => 'review', 'ai_review_turn_id' => $turn->id])->save();
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'review_requested', 'ai', ['turn' => $turn->publicId()] + $described);
        // En un correo (0.96.0) no: un «lo estamos revisando» que sale solo es lo que otra máquina contestaría.
        if ($rules['hold_message'] && ! $conversation->isMail() && Cache::add('ws:'.$conversation->workspace_id.':review-hold:'.$conversation->id, 1, self::HOLD_EVERY_SECONDS)) {
            $this->messages->send($conversation, ReviewTopics::holdText($run->settings), 'agent:'.$turn->id.':hold');
        }
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'review', $conversation->assignee_id));
        $targets = InboxAlerts::targets($run->workspace, $conversation->assignee_id, $conversation->team_id);
        if ($targets !== []) {
            DeliverTeamNotice::for($run->workspace, new TeamNotice(
                kind: 'agent.review', group: 'conversations',
                title: __(':name: la IA espera tu aprobación (:topic)', ['name' => ChatPreview::name($conversation), 'topic' => ReviewTopics::title($run->settings, $topic)]),
                body: $why, path: 'bandeja/'.$conversation->publicId(), dedupe: 'conversation:'.$conversation->id.':review:'.$turn->id,
                subjectType: 'conversation', subjectId: $conversation->id, userIds: array_values($targets), contactId: $conversation->contact_id,
                pushActions: [['action' => 'review', 'title' => __('Revisar')]], quoteChat: $conversation->id, privateBody: true,
            ));
        }
    }
}
