<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Listeners;

use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Webhooks\Actions\PublishWebhookEvent;
use App\Domain\Webhooks\Support\SubscriptionIndex;
use App\Domain\Webhooks\Support\WebhookText;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Los avisos que nacen en el hub y no son eventos del contrato (0.80.0, docs/api-publica.md §9): el chat (un mensaje del
 * cliente por cualquier canal, un chat abierto, asignado, pasado a una persona o cerrado) y los enlaces de pago (pagado,
 * vencido o devuelto). Salen solo a los webhooks que los piden: sin ninguno, no se toca la base. Nunca llevan el texto del mensaje;
 * con datos personales activados lo pone `WebhookText` al enviar. Un chat personal
 * (`ContactRelationship`) no sale.
 */
final class PublishHubChanges
{
    /** El ID de cada aviso sale del registro que lo causó: repetir el proceso no lo manda dos veces. */
    private const ID = 'igr:hub:';

    public function __construct(private readonly PublishWebhookEvent $publish) {}

    public function message(InboundMessageReceived $event): void
    {
        if (SubscriptionIndex::matching($event->workspaceId, 'chat.message_received') === []) {
            return;
        }
        $message = Message::withoutWorkspaceScope()->where('workspace_id', $event->workspaceId)->find($event->messageId);
        if ($message === null || ! WebhookText::isBusiness($event->workspaceId, $event->contactId)) {
            return;
        }
        $this->publish->handle($event->workspaceId, 'chat.message_received', self::id('message:'.$message->id), self::at($message->queued_at), null, $event->contactId, [
            'message_id' => $message->publicId(),
            'conversation_id' => $event->conversationId !== null ? PrefixedId::encode(Conversation::ID_PREFIX, $event->conversationId) : null,
            'channel' => $message->channel->value,
            'type' => (string) (((array) $message->payload)['type'] ?? 'text'),
            'opted_out' => $event->optedOutByKeyword,
        ]);
    }

    /** La historia del chat (`conversation_events`) ya dice cada cambio, lo haga una persona, la IA o el sistema. */
    public function conversation(ConversationEvent $event): void
    {
        $data = (array) ($event->data ?? []);
        $name = match (true) {
            $event->kind === 'opened', $event->kind === 'status' && ($data['from'] ?? null) === 'closed' => 'chat.opened',
            $event->kind === 'status' && ($data['to'] ?? null) === 'closed' => 'chat.closed',
            $event->kind === 'assigned' => 'chat.assigned',
            $event->kind === 'handoff' => 'chat.handoff',
            default => null,
        };
        if ($name === null || SubscriptionIndex::matching($event->workspace_id, $name) === []) {
            return;
        }
        $this->afterCommit(function () use ($event, $data, $name): void {
            $chat = Conversation::withoutWorkspaceScope()->where('workspace_id', $event->workspace_id)->find($event->conversation_id);
            if ($chat === null || ! WebhookText::isBusiness($event->workspace_id, $chat->contact_id)) {
                return;
            }
            $by = match (true) {
                in_array($event->actor, ['ai', 'contact', 'api'], true) => $event->actor,
                PrefixedId::isUlid($event->actor) => 'team',
                default => 'system',
            };
            $this->publish->handle($event->workspace_id, $name, self::id('chat:'.$event->id), self::at($event->created_at), null, $chat->contact_id, [
                'conversation_id' => $chat->publicId(),
                'channel' => ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $event->workspace_id)->find($chat->channel_account_id)?->channel->value,
                'by' => $by,
            ] + match ($name) {
                'chat.assigned' => ['assigned_to' => $data['user'] ?? null],
                // El motivo es una clave cuando lo pasa la IA; el que escribe una persona no sale.
                'chat.handoff' => $by === 'ai' ? ['reason' => $data['reason'] ?? null] : [],
                // Cómo terminó (0.88.0): su clave no cambia; el nombre es el que le tiene el negocio.
                'chat.closed' => ['resolution_seconds' => $data['resolution_seconds'] ?? null, 'outcome' => $data['outcome'] ?? null, 'outcome_name' => $data['outcome_name'] ?? null],
                default => [],
            });
        });
    }

    public function payment(PaymentLink $link): void
    {
        $name = ['paid' => 'payment_link.paid', 'refunded' => 'payment_link.refunded', 'expired' => 'payment_link.expired'][$link->status] ?? null;
        if ($name === null || ! $link->wasChanged('status') || SubscriptionIndex::matching($link->workspace_id, $name) === []) {
            return;
        }
        $data = [
            'payment_link_id' => $link->publicId(),
            'kind' => $link->kind,
            'concept' => $link->concept,
            'amount' => (string) $link->amount,
            'paid_amount' => $link->paid_amount !== null ? (string) $link->paid_amount : null,
            'currency' => $link->currency,
            'provider' => $link->provider,
            'payment_method' => $link->payment_method,
            'paid_at' => $link->paid_at?->toIso8601String(),
            'conversation_id' => $link->conversation_id !== null ? PrefixedId::encode(Conversation::ID_PREFIX, $link->conversation_id) : null,
            'lead_id' => $link->lead_id !== null ? PrefixedId::encode('ld', $link->lead_id) : null,
            'appointment_id' => ($appointment = $link->booking_id ?? $link->balance_for) !== null ? PrefixedId::encode('ap', $appointment) : null,
            'quote_id' => $link->sales_quote_id !== null ? PrefixedId::encode(SalesQuote::ID_PREFIX, $link->sales_quote_id) : null,
        ];
        $at = $link->status === 'paid' ? self::at($link->paid_at) : self::at(null);
        $this->afterCommit(fn () => $this->publish->handle($link->workspace_id, $name, self::id($name.':'.$link->id), $at, null, $link->contact_id, $data));
    }

    /** Después de guardar y sin tumbar lo que lo causó: un webhook que no se pudo preparar no deshace un cobro ni un chat. */
    private function afterCommit(callable $do): void
    {
        DB::afterCommit(fn () => rescue($do));
    }

    private static function id(string $of): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, self::ID.$of)->toString();
    }

    private static function at(?CarbonInterface $at): string
    {
        return ($at ?? now())->toIso8601String();
    }
}
