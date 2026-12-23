<?php

declare(strict_types=1);

namespace App\Domain\Payments\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Queries\ContactChats;
use App\Domain\Inbox\Support\NotYet;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use InvalidArgumentException;

/** Mandar un enlace de cobro por el chat, con los permisos y las reglas de la bandeja: desde un chat, un lead o una cita (0.82.0). */
final class ChargeByChat
{
    public function __construct(private readonly ContactChats $chats, private readonly SendInboxMessage $send) {}

    /** El chat más reciente de la persona que quien cobra puede abrir (los permisos de la bandeja); null si no hay. */
    public function visibleChat(Contact $contact): ?Conversation
    {
        $chat = $this->chats->forViewer([(string) $contact->id])[(string) $contact->id] ?? null;
        $id = is_array($chat) && is_string($chat['conversation_id'] ?? null) ? $chat['conversation_id'] : null;

        return $id !== null ? Conversation::findByPublicId($id) : null;
    }

    /**
     * La respuesta trae el resultado del envío como el de la bandeja; si no salió, `message` dice por qué y el enlace queda creado.
     *
     * @return array{0: array<string, mixed>, 1: int} el cuerpo y el código
     */
    public function send(Conversation $c, PaymentLink $link, string $clientId, string $userId): array
    {
        try {
            $result = $this->send->handle($c, ['type' => 'charge', 'payment_link_id' => $link->publicId(), 'client_id' => $clientId], $userId);
        } catch (InvalidArgumentException $e) {
            return [['message' => $e->getMessage(), 'link' => PaymentLinks::present($link)], 422];
        }
        $messageId = $result['message_id'] !== null ? PrefixedId::decode(Message::ID_PREFIX, $result['message_id']) : null;
        if ($messageId !== null) {
            $link->forceFill(['message_id' => $messageId])->save();
        }
        $contact = Contact::query()->find($link->contact_id);
        $body = $result + ['link' => PaymentLinks::present($link), 'links' => $contact !== null ? PaymentLinks::forContact($contact) : []];

        return match ($result['status']) {
            DispatchResult::QUEUED, DispatchResult::DUPLICATE => [$body, $result['status'] === DispatchResult::QUEUED ? 201 : 200],
            DispatchResult::DEFERRED => [$body + ['message' => NotYet::message(app(CurrentWorkspace::class)->get(), $result['reason'], $result['until']).' '.__('El enlace quedó creado: puedes copiarlo.')], 409],
            default => [$body + ['message' => InboxController::denied((string) $result['reason'], ChannelAccount::query()->find($c->channel_account_id)?->channel)], 422],
        };
    }
}
