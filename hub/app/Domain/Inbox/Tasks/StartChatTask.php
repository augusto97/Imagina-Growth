<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Models\ChatQuestionSet;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\DeliveryProblem;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use Throwable;

/**
 * Inicia una acción en un chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §4.2, §4.3 y §8.6): revisa que se pueda,
 * reserva el chat (una acción a la vez: la segunda persona recibe el nombre de la primera), pone la IA a un lado y manda el
 * primer mensaje. Si no sale, el chat queda como estaba y dice por qué. Corre con el espacio de trabajo activo.
 */
final class StartChatTask
{
    public function __construct(
        private readonly BookingTask $booking,
        private readonly QuestionsTask $questions,
        private readonly AiServiceMessage $messages,
        private readonly DriverRegistry $drivers,
        private readonly AssignConversation $assign,
        private readonly UpdateConversation $update,
        private readonly Entitlements $entitlements,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * Por qué no se puede iniciar una acción en este chat, o null si se puede.
     *
     * @param  'booking'|'questions'  $kind
     */
    public function blocked(Workspace $workspace, Conversation $conversation, string $kind): ?ChatTaskBlocked
    {
        $running = ChatTasks::live($conversation->id);
        if ($running !== null) {
            return ChatTaskBlocked::because('running', self::starter($running));
        }
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $reason = self::channelBlock($conversation, $account)
            // En un correo (0.96.0) no: son preguntas de a una con opciones para tocar.
            ?? ($account === null || $conversation->contact_id === null || ! $account->holdsChats() || $conversation->isMail() ? 'unsupported' : null)
            ?? ($kind === 'booking' && ! $this->entitlements->allows($workspace, 'bookings') ? 'plan' : null)
            ?? ($kind === 'booking' && ! BookingService::query()->where('active', true)->where('on_chat', true)->exists() ? 'no_services' : null);

        return $reason !== null ? ChatTaskBlocked::because($reason) : null;
    }

    /**
     * Si ahora se le puede escribir sin plantilla: el número envía y el cliente escribió en las últimas 24 horas. También en
     * los canales sin ventana (Imagina Whats, la web): a quien dejó de escribir hace días no se le retoma solo. Y que el chat no lo
     * tenga otro asistente en Meta (0.87.0).
     */
    public static function channelBlock(Conversation $conversation, ?ChannelAccount $account): ?string
    {
        if ($account === null || ! $account->isActive()) {
            return 'channel_down';
        }
        $state = ConversationWindow::state($account->channel, $conversation->window_expires_at, $conversation->last_inbound_at, null, $account->isUnofficial());
        if ($state === ConversationWindow::HUMAN_AGENT) {
            return 'human_agent';
        }

        if ($state !== ConversationWindow::OPEN || $conversation->last_inbound_at === null || $conversation->last_inbound_at->lessThan(now()->subDay())) {
            return 'window_closed';
        }

        return OtherAssistant::holds($conversation) ? 'other_assistant' : null;
    }

    /**
     * @param  'booking'|'questions'  $kind
     * @param  array{service?: string|null, date?: string|null, part?: string|null, question_set?: string|null, skip?: list<string>, after?: string}  $input
     *
     * @throws ChatTaskBlocked
     */
    public function handle(Workspace $workspace, Conversation $conversation, string $kind, array $input, User $user): ChatTask
    {
        $blocked = $this->blocked($workspace, $conversation, $kind);
        if ($blocked !== null) {
            throw $blocked;
        }
        $contact = Contact::query()->find($conversation->contact_id) ?? throw ChatTaskBlocked::because('unsupported');
        $after = ($input['after'] ?? 'team') === 'ai' && AgentSettings::current($workspace->id)->enabled ? 'ai' : 'team';
        $task = $this->claim($workspace, $conversation, $contact, $kind, $after, $user);
        try {
            $turn = $kind === 'booking' ? $this->openBooking($workspace, $contact, $input) : $this->openQuestions($task, $conversation, $input);
            $set = $kind === 'questions' ? ChatTasks::id(ChatQuestionSet::ID_PREFIX, $input['question_set'] ?? null) : null;
            // Antes de mandar nada: si el cliente contesta enseguida, la acción ya sabe qué preguntó.
            $task->forceFill(['step' => $turn->step, 'data' => $turn->data, 'question_set_id' => $set, 'prompts' => 1, 'last_prompt_at' => now()])->save();
            $conversation->forceFill(['ai_mode' => 'off', 'ai_hold' => 'task', 'ai_resume_at' => null])->save();
            $result = $this->messages->deliver($conversation, (string) $turn->text, 'ct:'.$task->id.':1', $turn->interactive);
            if (! $result->sent()) {
                $channel = ChannelAccount::query()->find($conversation->channel_account_id)?->channel;
                throw new ChatTaskBlocked(InboxController::denied((string) $result->reason, $channel instanceof Channel ? $channel : null));
            }
            // El proveedor la rechazó al instante: `Undelivered` ya la terminó y dejó la nota; quien la inició lo ve aquí mismo.
            if ($task->refresh()->status !== 'running') {
                $message = Message::query()->findOrFail($result->messageId);
                throw new ChatTaskBlocked(DeliveryProblem::of($message, ChannelAccount::query()->find($message->channel_account_id))['text']);
            }
        } catch (Throwable $e) {
            $this->undo($task, $conversation);
            throw $e;
        }
        $this->started($task, $conversation, $user);

        return $task;
    }

    private function claim(Workspace $workspace, Conversation $conversation, Contact $contact, string $kind, string $after, User $user): ChatTask
    {
        try {
            return ChatTask::query()->create([
                'workspace_id' => $workspace->id, 'conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'active_conversation_id' => $conversation->id,
                'kind' => $kind, 'status' => 'running', 'step' => 'start', 'data' => [], 'after' => $after, 'started_by' => $user->id,
                'prior' => ['ai_mode' => (string) ($conversation->ai_mode ?: 'off'), 'ai_hold' => $conversation->ai_hold, 'ai_resume_at' => $conversation->ai_resume_at?->toIso8601String()],
                'last_inbound_id' => Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->orderByDesc('id')->value('id'),
                'expires_at' => now()->addMinutes((int) config('igr-inbox.tasks.no_answer_minutes', 120)),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Otra persona la inició en este mismo momento (`active_conversation_id` es única).
            $running = ChatTasks::live($conversation->id);
            throw ChatTaskBlocked::because('running', $running !== null ? self::starter($running) : null);
        }
    }

    /** @param array<string, mixed> $input */
    private function openBooking(Workspace $workspace, Contact $contact, array $input): TaskTurn
    {
        $service = null;
        if (($input['service'] ?? null) !== null) {
            $id = ChatTasks::id(BookingService::ID_PREFIX, (string) $input['service']);
            $service = $id !== null ? BookingService::query()->where('active', true)->find($id) : null;
            if ($service === null) {
                throw new ChatTaskBlocked(__('Ese servicio ya no está. Elige otro.'));
            }
        }

        return $this->booking->open($workspace, $contact, $service, $input['date'] ?? null, (string) ($input['part'] ?? 'any'))
            ?? throw new ChatTaskBlocked($service !== null
                ? __('No hay horarios libres de :service para esta persona. Revisa el servicio y su horario en la Agenda.', ['service' => $service->name])
                : __('Esta persona no puede agendar ninguno de tus servicios por el chat, o no tienen horarios libres.'));
    }

    /** @param array<string, mixed> $input */
    private function openQuestions(ChatTask $task, Conversation $conversation, array $input): TaskTurn
    {
        $id = ChatTasks::id(ChatQuestionSet::ID_PREFIX, (string) ($input['question_set'] ?? ''));
        $set = $id !== null ? ChatQuestionSet::query()->where('active', true)->find($id) : null;
        if ($set === null) {
            throw new ChatTaskBlocked(__('Esas preguntas ya no están. Elige otras.'));
        }

        return $this->questions->open($task->id, $set, array_values((array) ($input['skip'] ?? [])), $this->buttons($conversation))
            ?? throw new ChatTaskBlocked(__('Deja al menos una pregunta.'));
    }

    /** ¿El canal muestra botones? Sin ellos, las opciones salen con números. */
    public function buttons(Conversation $conversation): bool
    {
        $account = ChannelAccount::query()->find($conversation->channel_account_id);

        return $account !== null && $this->drivers->capabilitiesOf($account)->buttons;
    }

    /** No salió: el chat y su IA quedan como estaban, sin rastro de la acción. */
    private function undo(ChatTask $task, Conversation $conversation): void
    {
        $prior = $task->prior ?? ['ai_mode' => 'off', 'ai_hold' => null, 'ai_resume_at' => null];
        // Solo si sigue corriendo: alguien pudo escribir mientras tanto, y ese camino ya la terminó.
        if (ChatTask::query()->whereKey($task->id)->where('status', 'running')->delete() === 1 && $conversation->ai_hold === 'task') {
            $conversation->forceFill(['ai_mode' => $prior['ai_mode'], 'ai_hold' => $prior['ai_hold'], 'ai_resume_at' => $prior['ai_resume_at']])->save();
        }
    }

    /** Ya salió el primer mensaje: el chat es de quien la inició si nadie lo tenía, y queda en la historia. */
    private function started(ChatTask $task, Conversation $conversation, User $user): void
    {
        // Una respuesta de la IA que esperaba revisión queda descartada: el equipo ya siguió por su cuenta.
        if ($conversation->ai_review_turn_id !== null) {
            AgentTurn::query()->whereKey($conversation->ai_review_turn_id)->where('approval_status', 'pending')
                ->update(['approval_status' => 'discarded', 'approved_by' => $user->id, 'approved_at' => now()]);
            $conversation->forceFill(['ai_review_turn_id' => null])->save();
        }
        // Lo mismo con lo que la IA le había preguntado al equipo (0.87.0); lo que ya contestaron le queda a quien inició la acción.
        TeamQuestions::stop($conversation, 'taken', waits: false);
        if ($conversation->status === 'closed') {
            $this->update->status($conversation, 'open', $user->id);
        }
        if ($conversation->assignee_id === null) {
            try {
                $this->assign->assign($conversation, $user->id, $user->id);
            } catch (InvalidArgumentException) {
                // Quien la inició no atiende la bandeja (soporte de la agencia): el chat sigue sin dueño.
            }
        }
        ConversationEvent::record($task->workspace_id, $conversation->id, 'chat_task', $user->id,
            ['task' => $task->publicId(), 'kind' => $task->kind, 'status' => 'running', 'name' => ChatTasks::name($task)]);
        $this->audit->handle('chat_task.started', $task, ['kind' => $task->kind, 'conversation' => $conversation->publicId(), 'after' => $task->after], $task->workspace_id, null, $user->id);
        event(new InboxUpdated($task->workspace_id, $conversation->publicId(), 'task', $conversation->assignee_id));
    }

    private static function starter(ChatTask $task): ?string
    {
        return $task->started_by !== null ? User::query()->whereKey($task->started_by)->value('name') : null;
    }
}
