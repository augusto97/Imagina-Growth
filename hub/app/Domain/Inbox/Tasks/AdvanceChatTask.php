<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Bookings\Chat\ChatBookingReply;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Jobs\PushInboundMessage;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * El paso siguiente de una acción del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.6): lee lo que respondió la
 * persona y pregunta lo que sigue, termina o se la pasa a alguien. Uno a la vez por chat: con varios mensajes seguidos, el
 * trabajo del último responde todo junto. Antes de escribir revisa que la acción siga viva: si el asesor escribió mientras
 * tanto, no sale nada.
 */
final class AdvanceChatTask implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 90;

    public int $backoff = 5;

    /** Vueltas esperando a saber si sale lo que alguien del equipo escribió y todavía puede deshacer (0.88.0, `HeldSends`). */
    public int $held = 0;

    /** @param int $waited vueltas esperando a que se transcriba una nota de voz */
    public function __construct(public string $workspaceIdValue, public string $conversationId, public string $messageId, public int $waited = 0)
    {
        $this->onQueue('default');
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

    public function handle(BookingTask $booking, QuestionsTask $questions, StartChatTask $start, EndChatTask $end, AiServiceMessage $messages, UpdateConversation $update): void
    {
        // Si lo que escribió la persona del equipo sale, la acción termina; si lo deshace, sigue.
        if ($this->held < HeldSends::LOOKS && HeldSends::pending($this->conversationId)) {
            $again = new self($this->workspaceIdValue, $this->conversationId, $this->messageId, $this->waited);
            $again->held = $this->held + 1;
            dispatch($again)->delay(HeldSends::LOOK_SECONDS);

            return;
        }
        try {
            Cache::lock('igr-chat-task:'.$this->conversationId, 100)->block(20, function () use ($booking, $questions, $start, $end, $messages, $update): void {
                $conversation = Conversation::query()->find($this->conversationId);
                $task = $conversation !== null ? ChatTasks::live($conversation->id) : null;
                if ($conversation === null) {
                    return;
                }
                if ($task === null) {
                    $this->leftover($conversation);

                    return;
                }
                $replies = $this->replies($task, $conversation);
                $last = $replies[count($replies) - 1] ?? null;
                if ($replies === [] || $last === null) {
                    return; // ya se respondió con otro mensaje
                }
                // Sigue escribiendo: el trabajo de su último mensaje responde todo junto.
                $quiet = max(0, (int) config('igr-inbox.tasks.debounce_seconds', 3));
                if ($last->id !== $this->messageId && $quiet > 0 && $last->created_at !== null && $last->created_at->greaterThan(now()->subSeconds($quiet))) {
                    return;
                }
                $poll = max(1, (int) config('igr-ai.media.poll_seconds', 5));
                if ($this->waited < (int) ceil(max(0, (int) config('igr-ai.media.wait_seconds', 60)) / $poll) && MediaUnderstanding::waitingIn($conversation, $last)) {
                    self::dispatch($this->workspaceIdValue, $conversation->id, $last->id, $this->waited + 1)->delay($poll);

                    return;
                }
                $workspace = Workspace::query()->findOrFail($this->workspaceIdValue);
                $contact = Contact::query()->findOrFail($conversation->contact_id);
                $reply = TaskReply::of($task, $replies);
                $turn = match (true) {
                    ChatTasks::endsAt($task)->isPast() => TaskTurn::end('too_long', (array) $task->data),
                    $task->kind === 'booking' => $this->accept($task, $contact, $reply) ?? $booking->answer($workspace, $contact, (array) $task->data, $task->step, $reply),
                    default => $questions->answer($workspace, $contact, $task, (array) $task->data, $reply, $start->buttons($conversation), $conversation->publicId()),
                };
                $this->apply($task, $conversation, $turn, $last, $end, $messages, $update);
            });
        } catch (LockTimeoutException) {
            // Otra respuesta de este chat está en curso: se mira de nuevo en unos segundos, sin gastar los intentos.
            self::dispatch($this->workspaceIdValue, $this->conversationId, $this->messageId, $this->waited)->delay(5);
        }
    }

    /** Se acabaron los intentos: el chat no puede quedarse «en curso» sin que nadie responda. */
    public function failed(?Throwable $e = null): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        app(CurrentWorkspace::class)->run($workspace, function (): void {
            $task = ChatTasks::live($this->conversationId);
            if ($task !== null && ($task->last_inbound_id === null || $task->last_inbound_id < $this->messageId)) {
                app(EndChatTask::class)->handle($task, 'send_failed');
            }
        });
    }

    /**
     * Lo que escribió desde lo último que se le respondió. El ULID ordena en el tiempo con milisegundos.
     *
     * @return list<Message>
     */
    private function replies(ChatTask $task, Conversation $conversation): array
    {
        return array_values(Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')
            ->when($task->last_inbound_id !== null, fn ($q) => $q->where('id', '>', $task->last_inbound_id))
            ->orderBy('id')->limit(20)->get()->filter(fn (Message $m) => ChatTaskInbound::mine($conversation, $m))->all());
    }

    /**
     * Le ofrecimos una sola hora y dijo «sí»: es como tocarla. El mensaje queda con la opción elegida, igual que una respuesta
     * con el número, y lo sigue `ChatBookingReply`.
     */
    private function accept(ChatTask $task, Contact $contact, TaskReply $reply): ?TaskTurn
    {
        $choice = $task->step === BookingTask::TIME ? BookingTask::accepted($contact, (array) $task->data, $reply) : null;
        if ($choice === null) {
            return null;
        }
        $message = $reply->last;
        $message->forceFill(['payload' => ['button_payload' => $choice, 'option_reply' => true] + (array) $message->payload])->save();
        ChatTask::query()->whereKey($task->id)->where('status', 'running')->update(['last_inbound_id' => $message->id]);
        app(ChatBookingReply::class)->handle(new InboundMessageReceived($this->workspaceIdValue, $message->id, $task->conversation_id, $contact->id, false));

        return TaskTurn::quiet((array) $task->data);
    }

    private function apply(ChatTask $task, Conversation $conversation, TaskTurn $turn, Message $last, EndChatTask $end, AiServiceMessage $messages, UpdateConversation $update): void
    {
        // Mientras se leía la respuesta, el asesor pudo escribir o detenerla.
        $fresh = ChatTask::query()->whereKey($task->id)->where('status', 'running')->first();
        if ($fresh === null) {
            return;
        }
        if ($turn->kind === 'quiet') {
            if ($fresh->last_inbound_id === $last->id && $fresh->kind === 'booking') {
                return; // «sí» a la única hora: ya la atendió `ChatBookingReply`, con sus propios datos
            }
            $this->keep($fresh, ['data' => $turn->data, 'last_inbound_id' => $last->id, 'expires_at' => ChatTasks::expiresAt($fresh)]);

            return;
        }
        $fresh->forceFill(['data' => $turn->data, 'last_inbound_id' => $last->id]);
        $conversation->refresh();
        $max = (int) config('igr-inbox.tasks.max_messages.'.$fresh->kind, 12);
        $reason = match (true) {
            $turn->kind === 'end' => $turn->reason,
            $turn->kind === 'unclear' && $fresh->misses >= 1 => 'not_understood',
            $turn->kind !== 'person' && $fresh->prompts >= $max => 'too_long',
            default => null,
        };
        if ($reason !== null) {
            $this->finish($fresh, $conversation, $reason, $turn->kind === 'end' ? $turn->text : null, $end, $messages);

            return;
        }
        $result = $messages->deliver($conversation, (string) $turn->text, 'ct:'.$fresh->id.':'.($fresh->prompts + 1), $turn->interactive);
        if (! $result->sent()) {
            $end->handle($fresh, $result->reason === 'channel_unavailable' ? 'channel_down' : 'send_failed', conversation: $conversation);

            return;
        }
        $this->keep($fresh, ['step' => $turn->step ?? $fresh->step, 'prompts' => $fresh->prompts + 1, 'misses' => $turn->kind === 'unclear' ? $fresh->misses + 1 : 0,
            'last_prompt_at' => now(), 'expires_at' => ChatTasks::expiresAt($fresh)]);
        if ($turn->kind === 'person') {
            // Ya se le dijo que sigue una persona: el chat queda esperándola y se avisa (`handoff` termina la acción).
            $update->handoff($conversation, 'needs_person', 'ai');
        }
    }

    /**
     * Guarda lo que cambió, solo si nadie la terminó mientras tanto.
     *
     * @param  array<string, mixed>  $values
     */
    private function keep(ChatTask $task, array $values): void
    {
        $task->forceFill($values);
        ChatTask::query()->whereKey($task->id)->where('status', 'running')->update($task->getDirty());
        $task->syncOriginal();
    }

    /** Termina y se despide. Si ahora sigue una persona, el chat queda esperando respuesta desde que escribió. */
    private function finish(ChatTask $task, Conversation $conversation, string $reason, ?string $text, EndChatTask $end, AiServiceMessage $messages): void
    {
        $since = $conversation->awaiting_since;
        $text ??= self::farewell($task, $conversation, $reason);
        if (! $end->handle($task, $reason, conversation: $conversation)) {
            return;
        }
        $messages->deliver($conversation, $text, 'ct:'.$task->id.':end');
        if (in_array($reason, EndChatTask::NEEDS_PERSON, true)) {
            $conversation->forceFill(['awaiting_since' => $since ?? now()])->save();
        }
    }

    private static function farewell(ChatTask $task, Conversation $conversation, string $reason): string
    {
        $person = Str::before(trim((string) ChatTasks::person($task, $conversation)?->name), ' ');
        $next = $person !== '' ? __('Te paso con :name para seguir.', ['name' => $person]) : __('Te paso con una persona del equipo para seguir.');

        return match ($reason) {
            'not_now' => __('Listo, sin problema. Cuando quieras seguir, escríbeme por aquí.'),
            'answered' => __('¡Gracias! Ya tengo tus datos.').($task->after === 'ai' ? '' : ' '.$next),
            default => $next,
        };
    }

    /**
     * La acción terminó cuando este mensaje ya estaba en camino (agendó y enseguida escribió «gracias, ¿dónde queda?»): sigue
     * el camino de cualquier mensaje, que `OnInboundMessage` no recorrió porque la acción corría.
     */
    private function leftover(Conversation $conversation): void
    {
        $message = Message::query()->where('conversation_id', $conversation->id)->find($this->messageId);
        $ended = ChatTask::query()->where('conversation_id', $conversation->id)->orderByDesc('id')->first();
        if ($message === null || $conversation->awaiting_since === null || RunConversationAgent::answered($conversation, $message)
            || ($ended?->last_inbound_id !== null && $ended->last_inbound_id >= $message->id)) {
            return;
        }
        if ($conversation->ai_mode !== 'off') {
            RunConversationAgent::dispatch($this->workspaceIdValue, $conversation->id, $message->id);

            return;
        }
        PushInboundMessage::dispatch($this->workspaceIdValue, $conversation->id);
        WatchResponseTime::schedule(Workspace::query()->findOrFail($this->workspaceIdValue), $conversation, AgentSettings::current($this->workspaceIdValue));
    }
}
