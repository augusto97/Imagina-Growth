<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Listeners;

use App\Domain\Cases\Chat\OpenedCase;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Messaging\Email\Mailbox\MailIdentity;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;

/**
 * El cliente confirma o rechaza una acción que cambia algo (0.22.0, docs/diseno/acciones-revisor.md §3.2): un toque
 * `act1:y|n:<ejecución>` de la **misma** conversación, o un texto corto («sí», «dale», «no», «cancelar»…) cuando hay una
 * sola acción esperando en ese chat (si el chat lo tiene otro asistente, solo el toque: 0.87.0; por correo, solo si está comprobado quién
 * lo escribió: 0.96.0). Con el candado de la ejecución:
 *
 * - vencida → «Esa confirmación venció; si quieres, lo intentamos de nuevo» (el agente atiende lo que siga);
 * - «No» → `declined` y «Listo, no hice ningún cambio»;
 * - «Sí» → `confirmed`, llama con `Idempotency-Key` (el id de la ejecución) y queda `succeeded` con `done_template`, o
 *   `failed` con «No pude completarlo ahora; te comunico con una persona» y el traspaso `action_failed`.
 *
 * Lo que pasó se anota en la salud de la acción (0.87.0, `ActionHealth`): si está pausada porque falló, lo que el cliente ya
 * iba a confirmar se intenta igual.
 *
 * Dos toques no llaman dos veces (la ejecución ya no espera). Las respuestas salen como mensajes de servicio con el actor
 * `ai`; el agente no responde encima (`handles`). Corre en la cola `default`, fuera del webhook.
 */
final class ActionConfirmationReply implements ShouldQueue
{
    public string $queue = 'default';

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly ActionRunners $runners,
        private readonly AiServiceMessage $messages,
        private readonly UpdateConversation $update,
        private readonly ActionHealth $health,
    ) {}

    /**
     * ¿Este mensaje es (o fue) la respuesta a una confirmación? El agente no le contesta encima: un toque `act1:`, el
     * mensaje que ya resolvió una ejecución, o un «sí»/«no» corto con una sola acción esperando en el chat.
     */
    public static function handles(Conversation $conversation, Message $inbound): bool
    {
        $payload = (array) $inbound->payload;
        $button = $payload['button_payload'] ?? null;
        if (ActionConfirmationIds::is(is_string($button) ? $button : null)) {
            return true;
        }
        $base = AgentActionRun::query()->where('workspace_id', $conversation->workspace_id)->where('conversation_id', $conversation->id);
        if ((clone $base)->where('confirmation_message_id', $inbound->id)->exists()) {
            return true;
        }

        return is_string($payload['text'] ?? null) && ! OtherAssistant::waiting($inbound) && MailIdentity::mayDecide($inbound) && ActionConfirmationIds::shortAnswer($payload['text']) !== null
            && (clone $base)->where('status', 'awaiting_confirmation')->count() === 1;
    }

    /** Solo un toque `act1:` o un «sí»/«no» corto le sirven (0.42.0): con cualquier otro mensaje no se encola. */
    public function shouldQueue(InboundMessageReceived $event): bool
    {
        return ! $event->optedOutByKeyword && $event->conversationId !== null && $event->mayBe(short: true);
    }

    public function handle(InboundMessageReceived $event): void
    {
        if (! $this->shouldQueue($event)) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $event): void {
            $message = Message::query()->find($event->messageId);
            $conversation = Conversation::query()->find($event->conversationId);
            if ($message === null || $conversation === null || $message->direction !== 'in') {
                return;
            }
            $payload = (array) $message->payload;
            $button = is_string($payload['button_payload'] ?? null) ? $payload['button_payload'] : null;
            if (ActionConfirmationIds::is($button)) {
                $choice = ActionConfirmationIds::parse($button);
                $run = $choice !== null ? AgentActionRun::query()->where('workspace_id', $workspace->id)->find($choice['run']) : null;
                // Solo un toque de la misma conversación: otro chat (o un ID inventado) no hace nada.
                if ($choice === null || $run === null || $run->conversation_id !== $conversation->id) {
                    return;
                }
                $confirm = $choice['confirm'];
            } else {
                $answer = is_string($payload['text'] ?? null) && ! OtherAssistant::waiting($message) && MailIdentity::mayDecide($message) ? ActionConfirmationIds::shortAnswer($payload['text']) : null;
                $pending = $answer === null ? collect() : AgentActionRun::query()->where('workspace_id', $workspace->id)
                    ->where('conversation_id', $conversation->id)->where('status', 'awaiting_confirmation')->limit(2)->get();
                if ($answer === null || $pending->count() !== 1) {
                    return;
                }
                $run = $pending->first();
                $confirm = $answer;
            }
            Cache::lock('igr-agent:action-run:'.$run->id, 30)->block(15, fn () => $this->resolve($workspace, $conversation, $message, $run->id, $confirm));
        });
    }

    private function resolve(Workspace $workspace, Conversation $conversation, Message $message, string $runId, bool $confirm): void
    {
        $run = AgentActionRun::query()->where('workspace_id', $workspace->id)->find($runId);
        if ($run === null) {
            return;
        }
        // Con el prefijo de la IA: no cuenta como respuesta de una persona (`answered`, lecciones).
        $key = 'agent:act:'.$message->id;
        if ($run->status !== 'awaiting_confirmation') {
            // Ya se resolvió (un segundo toque o un reintento): solo una vencida se explica.
            if ($run->status === 'expired' && $run->confirmation_message_id === null) {
                $run->forceFill(['confirmation_message_id' => $message->id])->save();
                $this->messages->send($conversation, __('Esa confirmación venció; si quieres, lo intentamos de nuevo.'), $key);
            }

            return;
        }
        // Lo que el agente ya sabía hacer (0.90.0, `OwnThings`) no tiene fila: se mira cómo está ahora para el agente de este chat.
        $own = $run->action_id === null ? OwnThings::keyOf($run->action_key) : null;
        $action = match (true) {
            $own !== null => OwnThings::now($own, $workspace->id, $conversation),
            $run->action_id !== null => AgentAction::query()->where('workspace_id', $workspace->id)->find($run->action_id),
            default => null,
        };
        $runner = $action !== null ? $this->runners->for($action) : null;
        // Si ahora la autoriza el equipo, el «Sí» del cliente ya no alcanza: el agente la pide otra vez y la decide una persona.
        if (($run->expires_at !== null && $run->expires_at->isPast()) || $action === null || $runner === null || $action->status !== 'active' || $action->permission === 'team') {
            $run->forceFill(['status' => 'expired', 'confirmation_message_id' => $message->id])->save();
            $this->event($conversation, $run);
            $this->messages->send($conversation, __('Esa confirmación venció; si quieres, lo intentamos de nuevo.'), $key);

            return;
        }
        if (! $confirm) {
            $run->forceFill(['status' => 'declined', 'confirmation_message_id' => $message->id])->save();
            $this->event($conversation, $run);
            $this->messages->send($conversation, __('Listo, no hice ningún cambio.'), $key);

            return;
        }
        // Primero queda confirmada (un segundo toque ya no la encuentra esperando) y después se llama.
        $run->forceFill(['status' => 'confirmed', 'confirmed_at' => now(), 'confirmation_message_id' => $message->id])->save();
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        $call = ActionCall::for($action, (array) ($run->input ?? []), $contact, $conversation, $run->id);
        $outcome = $runner->run($call);
        $run->forceFill([
            'status' => $outcome->ok ? 'succeeded' : 'failed', 'output' => AgentActionRun::clip($outcome->values), 'http_status' => $outcome->httpStatus,
            'ms' => $outcome->ms, 'error' => $outcome->error, 'executed_at' => now(),
        ])->save();
        $this->event($conversation, $run);
        if ($action->exists) {
            $this->health->record($action, $outcome);
        }
        if (! $outcome->ok) {
            $this->messages->send($conversation, __('No pude completarlo ahora; te comunico con una persona.'), $key);
            $this->update->handoff($conversation, 'action_failed', 'ai', $outcome->why !== null ? (string) __('El cliente confirmó «:action» y no se pudo: :why', ['action' => $action->name, 'why' => $outcome->why]) : null);

            return;
        }
        if (($said = $outcome->said()) !== null) {
            $this->left($outcome, $this->messages->send($conversation, $said, $key));

            return;
        }
        $done = ActionTemplate::done($action->done_template, $call->vars, $outcome->values);
        $read = ActionTemplate::listed($outcome->values);
        // Una que solo consulta (0.90.0) se confirma para saber el dato: sin un texto del negocio, el dato es la respuesta.
        $this->messages->send($conversation, $done !== '' ? $done : ($action->kind === 'read' && $read !== [] ? implode("\n", $read) : __('Listo, quedó hecho ✅')), $key);
    }

    /** El mensaje lleva un enlace para comprar o pagar (0.90.0): la burbuja lo dice, igual que cuando lo manda el agente en su respuesta. */
    private function left(ActionOutcome $outcome, ?string $messageId): void
    {
        if ($messageId === null) {
            return;
        }
        if (isset($outcome->left['cart'])) {
            SendInboxMessage::markSell($messageId, ['kind' => 'cart']);
        }
        if (isset($outcome->left['charge'])) {
            SendInboxMessage::markSell($messageId, ['kind' => 'charge', 'link' => $outcome->left['charge']]);
            PaymentLink::query()->whereKey($outcome->left['charge'])->update(['message_id' => $messageId]);
        }
        if (isset($outcome->left['case'])) {
            OpenedCase::find($this->current->get(), $outcome->left['case'])?->sent($messageId); // ya sabe su número (0.93.0)
        }
    }

    private function event(Conversation $conversation, AgentActionRun $run): void
    {
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'action', 'contact', AgentActionRun::eventData($run));
    }
}
