<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Messaging\Models\Message;
use App\Domain\Webhooks\Models\WebhookDelivery;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * El texto de un mensaje del chat en un webhook (0.80.0): solo con datos personales activados, y se toma al enviar. En la
 * entrega guardada no queda: si la persona se borró o quitó el mensaje, un reenvío ya no lo lleva.
 */
final class WebhookText
{
    public const EVENTS = ['chat.message_received', 'whatsapp.inbound', 'social.inbound', 'email.inbound', 'message.sent'];

    public const MAX = 4096;

    public static function fill(WebhookSubscription $sub, WebhookDelivery $delivery): string
    {
        $body = (string) $delivery->payload;
        if (! $sub->include_pii || ! in_array($delivery->event, self::EVENTS, true)) {
            return $body;
        }
        $json = json_decode($body);
        $data = $json instanceof \stdClass && ($json->data ?? null) instanceof \stdClass ? $json->data : null;
        $text = $data !== null && is_string($data->message_id ?? null) ? self::of($delivery->workspace_id, $data->message_id) : null;
        if ($data === null || $text === null) {
            return $body;
        }
        $data->text = $text;

        return (string) json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Lo que se escribió, o lo que dijo la nota de voz. Null si no es de un chat, ya no está o es un chat personal. */
    private static function of(string $workspaceId, string $publicId): ?string
    {
        $id = PrefixedId::decode(Message::ID_PREFIX, $publicId);
        $message = $id !== null ? Message::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->find($id) : null;
        if ($message === null || $message->conversation_id === null) {
            return null;
        }
        $payload = (array) $message->payload;
        $text = $payload['text'] ?? null;
        $text = is_string($text) && $text !== '' ? $text : ($payload['transcript']['text'] ?? null);
        if (! empty($payload['revoked']) || ! is_string($text) || $text === '') {
            return null;
        }

        return self::isBusiness($workspaceId, $message->contact_id) ? mb_substr($text, 0, self::MAX) : null;
    }

    /** ¿Es un contacto del negocio? Los chats con familia, amigos o el equipo no salen por un webhook. */
    public static function isBusiness(string $workspaceId, ?string $contactId): bool
    {
        $contact = $contactId !== null ? Contact::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->find($contactId) : null;
        $workspace = $contact?->getAttribute('relationship') !== null ? Workspace::query()->find($workspaceId) : null;

        // Los tipos propios se leen del negocio actual, que al enviar no siempre está puesto.
        return $workspace === null || app(CurrentWorkspace::class)->run($workspace, fn (): bool => ContactRelationship::contactIsBusiness($contact));
    }
}
