<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;

/**
 * La IA concretó algo y te avisa, pero sigue atendiendo (0.14.0, «Cuándo te avisa y cuándo te pasa el chat»): el cliente
 * decidió comprar, dejó los datos del pedido, pidió que lo llamen. Distinto del traspaso (`handoff_to_human`), que apaga
 * la IA en el chat: aquí el chat sigue con la IA y el equipo se entera para cerrar, despachar o llamar.
 *
 * Deja el resumen como nota del chat, el evento `team_notified` en la historia y un aviso `agent.notify` (grupo
 * conversaciones, a quien atiende el chat o, sin dueño, al equipo de su cola o a quienes ven todo; `InboxAlerts::targets`) una vez por chat,
 * motivo y día. El cuerpo del aviso va sin correos ni teléfonos.
 */
final class NotifyTeamFromChat
{
    public const WHAT = ['sale', 'order_details', 'callback', 'other'];

    /** @return bool si avisó (false: ya había avisado lo mismo hoy, o no hay a quién) */
    public function handle(Workspace $workspace, Conversation $conversation, string $what, string $summary): bool
    {
        $what = in_array($what, self::WHAT, true) ? $what : 'other';
        $summary = trim(mb_substr($summary, 0, 600));
        $dedupe = 'conversation:'.$conversation->id.':agent-notify:'.$what.':'.now()->format('Ymd');
        if (ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'team_notified')
            ->where('created_at', '>=', now()->startOfDay())->get()->contains(fn (ConversationEvent $e) => ($e->data['what'] ?? null) === $what)) {
            return false;
        }
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'team_notified', 'ai', ['what' => $what]);
        if ($summary !== '') {
            ConversationNote::query()->create(['workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'user_id' => null, 'body' => $summary]);
        }
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'note', $conversation->assignee_id));
        $targets = InboxAlerts::targets($workspace, $conversation->assignee_id, $conversation->team_id);
        if ($targets === []) {
            return false;
        }
        $body = $summary !== '' ? (string) PiiScrubber::scrub($summary) : null;
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'agent.notify', group: 'conversations', title: self::title($what, ChatPreview::name($conversation)), body: $body, path: 'bandeja/'.$conversation->publicId(),
            dedupe: $dedupe, subjectType: 'conversation', subjectId: $conversation->id, userIds: array_values($targets), contactId: $conversation->contact_id,
            quoteChat: $body === null ? $conversation->id : null, privateBody: true,
        ));

        return true;
    }

    public static function title(string $what, string $name): string
    {
        return match ($what) {
            'sale' => __(':name decidió comprar (la IA sigue en el chat)', ['name' => $name]),
            'order_details' => __(':name dejó los datos de su pedido', ['name' => $name]),
            'callback' => __(':name pide que alguien le escriba o le llame', ['name' => $name]),
            default => __('La IA te avisa del chat de :name', ['name' => $name]),
        };
    }
}
