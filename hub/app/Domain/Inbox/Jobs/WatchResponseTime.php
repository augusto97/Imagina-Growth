<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Actions\MarkAbsent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tiempo máximo de respuesta (0.47.0, `ServiceLevel`): `OnInboundMessage` lo programa al empezar cada espera del cliente
 * para la hora en que vence (`ServiceLevel::dueAt`, con el horario del equipo si así se pidió). Si a esa hora el chat
 * sigue esperando **la misma** espera (`awaiting_since` igual) y no se cerró, queda marcado (`response_late_at`), deja el
 * evento `response_late` en la historia, avisa a quien lo tiene (o a quienes ven los chats sin dueño,
 * `conversation.response_late`) y, con `reassign`, lo pasa a otra persona disponible (`AssignConversation::reassignLate`). Con
 * `away` (0.88.0), quien deja pasar varios sin hacer nada queda «Ausente» (`MarkAbsent`).
 *
 * Si la IA o una persona respondió antes, `awaiting_since` ya cambió y no hace nada. Familia, amigos y los tipos de
 * contacto sin avisos (`ContactRelationship::alerts`) no cuentan.
 */
final class WatchResponseTime implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 30;

    /** Cuántas veces ha vuelto a mirar porque alguien ya escribió y todavía lo puede deshacer (0.88.0, `HeldSends`). */
    public int $held = 0;

    public function __construct(public string $workspaceIdValue, public string $conversationId, public int $since)
    {
        $this->onQueue('default');
    }

    /** Lo llama `OnInboundMessage` cuando empieza una espera; no hace nada con el tiempo máximo apagado. */
    public static function schedule(Workspace $workspace, Conversation $conversation, AgentSettings $settings): void
    {
        $since = $conversation->getAttribute('awaiting_since');
        $response = ServiceLevel::of($workspace)['response'];
        if (! $response['enabled'] || $since === null) {
            return;
        }
        $due = ServiceLevel::dueAt($workspace, $response, AgentAttention::teamHours($workspace, $settings), $since);
        self::dispatch($workspace->id, $conversation->id, $since->getTimestamp())->delay($due);
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(AssignConversation $assign): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $conversation = Conversation::query()->find($this->conversationId);
        if ($workspace === null || $conversation === null || $conversation->status === 'closed') {
            return;
        }
        $since = $conversation->getAttribute('awaiting_since');
        if ($since === null || $since->getTimestamp() !== $this->since) {
            return;
        }
        $response = ServiceLevel::of($workspace)['response'];
        if (! $response['enabled'] || ServiceLevel::isLate($since, $conversation->getAttribute('response_late_at'))) {
            return;
        }
        // Todavía no vence (un reintento temprano o un horario que cambió): no marca nada antes de tiempo.
        $due = ServiceLevel::dueAt($workspace, $response, AgentAttention::teamHours($workspace, AgentSettings::current($workspace->id)), $since);
        if (now()->lessThan($due->subMinute())) {
            return;
        }
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        if ($contact !== null && ! ContactRelationship::alerts($contact->relationship)) {
            return;
        }
        // Le contestaron a tiempo y en segundos sale (0.88.0): el tiempo cuenta desde el clic. Si lo deshacen, sí queda tarde.
        if ($this->held < HeldSends::LOOKS && HeldSends::pending($conversation->id)) {
            $again = new self($this->workspaceIdValue, $this->conversationId, $this->since);
            $again->held = $this->held + 1;
            dispatch($again)->delay(HeldSends::LOOK_SECONDS);

            return;
        }
        $conversation->forceFill(['response_late_at' => now()])->save();
        $before = $conversation->assignee_id;
        ConversationEvent::record($workspace->id, $conversation->id, 'response_late', 'system', array_filter([
            'minutes' => $response['minutes'],
            'user' => $before !== null ? PrefixedId::encode(User::ID_PREFIX, $before) : null,
        ], fn ($v) => $v !== null));
        $moved = $response['reassign'] ? $assign->reassignLate($conversation) : null;
        $targets = array_values(array_unique(array_filter([...InboxAlerts::targets($workspace, $before, $conversation->team_id), $moved])));
        if ($targets !== []) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.response_late', group: 'conversations', title: __(':name lleva mucho esperando', ['name' => ChatPreview::name($conversation)]),
                body: $moved !== null
                    ? __('Pasó el tiempo máximo de respuesta (:minutes min) y el chat se pasó a otra persona.', ['minutes' => $response['minutes']])
                    : __('Pasó el tiempo máximo de respuesta (:minutes min). Respóndele ya.', ['minutes' => $response['minutes']]),
                path: 'bandeja/'.$conversation->publicId(),
                dedupe: 'conversation:'.$conversation->id.':late:'.$this->since, subjectType: 'conversation', subjectId: $conversation->id,
                userIds: $targets, contactId: $conversation->contact_id, quoteChat: $conversation->id,
            ));
        }
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'late', $conversation->assignee_id));
        // «Ausente si deja de responder» (0.88.0): varios de sus chats tarde sin que haga nada.
        if ($response['away'] && $before !== null) {
            app(MarkAbsent::class)->handle($workspace, $before, $response['minutes']);
        }
    }
}
