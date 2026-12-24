<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\DeliveryProblem;
use App\Domain\Inbox\Support\ResponseClock;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Messaging\Actions\ResolveStuckMessages;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Email\Mailbox\MailReply;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Phone\Phone;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * «Volver a enviar» un mensaje del chat que no salió (0.84.0). Es **el mismo mensaje**: vuelve a la fila con lo que llevaba y
 * baja al final del chat, así no quedan dos burbujas. El paso de «no salió» a «en la fila» es atómico: dos toques, o dos
 * personas, lo mandan una sola vez.
 *
 * Pasa por las reglas de cualquier envío (`SendPolicy`: la ventana de 24 horas, una baja, un bloqueo, el número en pausa), con
 * el teléfono que la persona tiene ahora y un enlace nuevo para su archivo (el de antes vale un día). Si lo escribió la IA, la IA
 * sigue atendiendo; si lo escribió el equipo, se pausa como al escribir.
 */
final class RetryInboxMessage
{
    /** Con estos no sabemos si el proveedor lo recibió: va con la misma clave, para que quien la reconozca no lo entregue dos veces. */
    private const UNSURE = ['connection', 'no_response', ResolveStuckMessages::CODE];

    public function __construct(private readonly SendPolicy $policy, private readonly UpdateConversation $update) {}

    /**
     * @param  string  $actor  el id de quien lo vuelve a enviar
     * @return array{status: string, message_id: string, until: string|null, reason: string|null}
     *
     * @throws InvalidArgumentException si ese mensaje no se puede volver a enviar
     */
    public function handle(Conversation $conversation, Message $message, string $actor): array
    {
        $result = fn (string $status, ?string $reason = null, ?CarbonImmutable $until = null): array => [
            'status' => $status, 'message_id' => $message->publicId(), 'until' => $until?->toIso8601String(), 'reason' => $reason];
        if (! in_array($message->status, Undelivered::STATUSES, true)) {
            return $result(DispatchResult::DUPLICATE); // ya va en camino o ya salió
        }
        if (! DeliveryProblem::byHand($message) || $message->policy_reason === PolicyDecision::TEAM_FIRST) {
            throw new InvalidArgumentException(__('Ese mensaje no se puede volver a enviar. Escríbelo de nuevo.'));
        }
        HeldSends::flush($conversation, $actor); // baja al final del chat: lo que esa persona escribió antes va primero (0.88.0)
        $workspace = Workspace::query()->findOrFail($conversation->workspace_id);
        $account = ChannelAccount::query()->find($message->channel_account_id);
        $contact = Contact::query()->find($conversation->contact_id);
        $now = CarbonImmutable::now();
        $mail = null;
        if ($conversation->isMail()) {
            // Un correo (0.96.0): si se le puede responder lo dice la dirección que lo recibió, y sale por el correo que el negocio tiene ahora.
            $box = ChannelAccount::query()->find($conversation->channel_account_id);
            $may = $this->policy->check(new PolicyRequest($workspace, $contact, $message->channel, $message->kind, $message->source_type, $box, $now, humanAgent: true));
            $quoted = ((array) $message->payload)['reply_to'] ?? null;
            $mail = $may->allowed() && $box !== null && $contact !== null
                ? MailReply::for($workspace, $box, $contact, $conversation->id, is_string($quoted) ? PrefixedId::decode(Message::ID_PREFIX, $quoted) : null) : null;
            if ($mail === null) {
                return $result(DispatchResult::DENIED, $may->reason ?? PolicyDecision::EMAIL_NO_SENDER);
            }
            $account = $mail->sender;
        }
        $payload = ($mail !== null ? ['to' => $mail->to, 'mail' => $mail->mail] : []) + $this->payload($conversation, $message, $contact, $workspace, $account, $actor, $now);
        if ($message->kind->isCommercial() && ! app(Entitlements::class)->allows($workspace, 'marketing_sends')) {
            return $result(DispatchResult::DENIED, 'billing_suspended');
        }
        $request = new PolicyRequest($workspace, $contact, $message->channel, $message->kind, $message->source_type, $account, $now, humanAgent: true, to: (string) ($payload['to'] ?? ''));
        $decision = $this->policy->checkAndReserve($request);
        if (! $decision->allowed()) {
            return $result($decision->deferred() ? DispatchResult::DEFERRED : DispatchResult::DENIED, $decision->reason, $decision->until);
        }

        $fresh = (clone $message)->forceFill(['status' => 'queued', 'payload' => $payload, 'policy_reason' => null, 'deferred_until' => null, 'failed_reason' => null, 'error_code' => null,
            'provider_message_id' => null, 'sent_at' => null, 'delivered_at' => null, 'read_at' => null, 'conversation_id' => $conversation->id, 'queued_at' => $now, 'created_at' => $now, 'quota_at' => null]
            + ($mail !== null ? ['channel_account_id' => $mail->sender->id, 'provider' => $mail->sender->provider] : []));
        if (Message::query()->whereKey($message->id)->whereIn('status', Undelivered::STATUSES)->update($fresh->getDirty() + ['updated_at' => $now]) !== 1) {
            $this->policy->release($request, $now); // otra persona lo tocó al mismo tiempo

            return $result(DispatchResult::DUPLICATE);
        }
        $this->record($conversation, $message, $actor);
        SendMessageJob::dispatch($workspace->id, $message->id)->onQueue(SendMessageJob::queueFor($message->channel->value, $message->source_type, $message->kind))->afterCommit();
        Undelivered::check($message->id);
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'outbound', $conversation->assignee_id));

        return $result(DispatchResult::QUEUED);
    }

    /**
     * Lo que llevaba el mensaje, listo para otro intento.
     *
     * @return array<string, mixed>
     */
    private function payload(Conversation $conversation, Message $message, ?Contact $contact, Workspace $workspace, ?ChannelAccount $account, string $actor, CarbonImmutable $now): array
    {
        $payload = (array) $message->payload;
        unset($payload['messaging_tag'], $payload['clicked_at']);
        $payload = ['attempts' => 0, 'retried_by' => $actor, 'retries' => (int) ($payload['retries'] ?? 0) + 1] + $payload;
        if (! in_array($message->error_code, self::UNSURE, true)) {
            $payload['round'] = (int) ($payload['round'] ?? 0) + 1; // con la misma clave, contestaría el mismo rechazo
        }
        if ($message->sent_at !== null) {
            $payload['sent_before'] = true; // ya se contó como enviado
        }
        // La corrigieron porque el de antes no servía.
        $phone = $message->channel === Channel::WhatsApp && $contact?->phone !== null
            ? Phone::toE164((string) $contact->phone, strtoupper((string) ($contact->getAttribute('country') ?: $workspace->country ?: 'CO'))) : null;
        if ($phone !== null) {
            $payload['to'] = $phone;
        }
        if ($account !== null && ConversationWindow::state($account->channel, $conversation->window_expires_at, $conversation->last_inbound_at, $now, $account->isUnofficial()) === ConversationWindow::HUMAN_AGENT) {
            $payload['messaging_tag'] = ConversationWindow::HUMAN_AGENT_TAG;
        }
        $file = is_array($payload['media'] ?? null) ? MessageAttachment::query()->where('message_id', $message->id)->first() : null;
        if ($file !== null) {
            $path = $file->getAttribute('disk_path') ?? throw new InvalidArgumentException(__('El archivo ya no está: vuelve a adjuntarlo.'));
            $payload['media']['url'] = InboxMedia::publicUrl((string) $path, (string) ($payload['media']['filename'] ?? basename((string) $path)));
        }

        return $payload;
    }

    /** El chat deja de esperar, como al escribirlo; la espera queda en el evento del mensaje por si vuelve a fallar. */
    private function record(Conversation $conversation, Message $message, string $actor): void
    {
        $waited = Undelivered::waited($conversation->awaiting_since);
        $now = now();
        $reopened = ResponseClock::reopen($conversation, $now);
        $conversation->forceFill(['last_outbound_at' => $now, 'last_message_at' => $now, 'answered_at' => $now, 'unread_count' => 0, 'awaiting_since' => null])->save();
        if ($reopened) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'opened', 'system');
        }
        $event = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')->where('message_id', $message->publicId())->first();
        // El mismo autor, y ahora es lo último que se dijo.
        $author = $event->actor ?? $actor;
        $event?->delete();
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', $author, $waited + array_diff_key((array) ($event->data ?? ['message' => $message->publicId(), 'type' => 'text']), ['waiting' => true]));
        if ($author !== 'ai') {
            $this->update->pauseForTeam($conversation, $actor);
        }
    }
}
