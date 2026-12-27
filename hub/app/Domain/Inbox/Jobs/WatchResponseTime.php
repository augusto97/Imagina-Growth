<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\ChatReminders;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Actions\MarkAbsent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Inbox\Support\WaitingChats;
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
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tiempo máximo de respuesta (0.47.0, `ServiceLevel`): `OnInboundMessage` lo programa al empezar cada espera del cliente
 * para la hora en que vence (`ServiceLevel::dueAt`, con el horario del equipo si así se pidió), y `UpdateConversation::handoff` al
 * pasarlo la IA (0.88.0). Si a esa hora el chat sigue esperando **la misma** espera (`WaitingChats::clock` igual: que la IA le siga
 * haciendo compañía no la corta) y no se cerró, queda marcado (`response_late_at`), deja el
 * evento `response_late` en la historia, avisa a quien lo tiene (o a quienes ven los chats sin dueño,
 * `conversation.response_late`) y, con `reassign`, lo pasa a otra persona disponible (`AssignConversation::reassignLate`). Con
 * `away` (0.88.0), quien deja pasar varios sin hacer nada queda «Ausente» (`MarkAbsent`).
 *
 * Si la IA que lo atiende o una persona respondió antes, esa hora ya cambió y no hace nada. Familia, amigos y los tipos de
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

    /**
     * Lo llaman `OnInboundMessage` cuando empieza una espera y `UpdateConversation::handoff` cuando la IA pasa el chat (0.88.0: su
     * despedida quita la espera que se estaba contando y nadie avisaba); no hace nada con el tiempo máximo apagado.
     *
     * @param  CarbonInterface|null  $from  desde cuándo cuenta el aviso si el chat ya esperaba de antes: a quien lo recibe se le da el tiempo completo
     */
    public static function schedule(Workspace $workspace, Conversation $conversation, AgentSettings $settings, ?CarbonInterface $from = null): void
    {
        $since = WaitingChats::clock($conversation);
        $response = ServiceLevel::responseFor($workspace, $conversation);
        if (! $response['enabled'] || $since === null) {
            return;
        }
        $due = ServiceLevel::dueAt($workspace, $response, AgentAttention::teamHours($workspace, $settings), $from ?? $since);
        self::dispatch($workspace->id, $conversation->id, $since->getTimestamp())->delay($due);
    }

    /** Una espera que no empezó con un mensaje (0.88.0): una llamada perdida o el chat que devuelve otro asistente. */
    public static function begin(Conversation $chat, ?CarbonInterface $from = null): void
    {
        self::schedule(Workspace::query()->findOrFail($chat->workspace_id), $chat, AgentSettings::current($chat->workspace_id), $from);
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
        $since = WaitingChats::clock($conversation);
        if ($since === null || $since->getTimestamp() !== $this->since) {
            return;
        }
        // Lo pospusieron a propósito (0.88.0): a esa hora vuelve y le avisa a quien lo tiene.
        if (ChatReminders::snoozed($conversation)) {
            return;
        }
        $response = ServiceLevel::responseFor($workspace, $conversation);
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
            $minutes = $response['minutes'];
            $time = $minutes >= 60 && $minutes % 60 === 0 ? trans_choice('{1} 1 hora|[2,*] :count horas', intdiv($minutes, 60)) : __(':count min', ['count' => $minutes]);
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.response_late', group: 'conversations', title: __(':name lleva mucho esperando', ['name' => ChatPreview::name($conversation)]),
                body: $moved !== null
                    ? __('Pasó el tiempo máximo de respuesta (:time) y el chat se pasó a otra persona.', ['time' => $time])
                    : __('Pasó el tiempo máximo de respuesta (:time). Respóndele ya.', ['time' => $time]),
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
