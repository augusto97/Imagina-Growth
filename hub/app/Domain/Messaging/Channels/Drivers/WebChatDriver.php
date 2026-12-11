<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\ChannelDriver;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Channels\ShowsTyping;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\WebChatPresence;
use Illuminate\Http\Request;

/**
 * Chat de la web (0.21.0, docs/diseno/chat-web.md §3.1). No hay proveedor: el mensaje queda en la base y el navegador
 * lo recoge cuando consulta (`GET /p/{clave}/chat/messages`). Enviar es dejarlo listo: el estado pasa a `sent` y luego a
 * `delivered` y `read` cuando el navegador lo recoge. `to` es la conversación. Sin plantillas, sin ventana de 24 h y nunca
 * marketing (`SendPolicy`: `web_chat_service_only`). Desde la 0.32.0 (C9) manda fotos y PDF: el archivo queda en
 * `payload.media` y el navegador lo pide con un enlace firmado (`WebChat::present`; el chat del plugin 0.1.11 lo muestra,
 * los de antes reciben el enlace en el texto).
 */
final class WebChatDriver implements ChannelDriver, ShowsTyping
{
    public const PROVIDER = 'web';

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        // La respuesta salió: el visitante deja de ver «escribiendo…».
        WebChatPresence::stopTyping((string) $account->workspace_id, $message->to);

        return SendResult::sent('web:out:'.$message->messageId);
    }

    /** «Escribiendo…» en el chat de la página mientras el agente prepara la respuesta (20 s). */
    public function typing(ChannelAccount $account, string $providerMessageId): void
    {
        $conversationId = Message::query()->withoutGlobalScopes()->where('workspace_id', $account->workspace_id)
            ->where('channel_account_id', $account->id)->where('provider_message_id', $providerMessageId)->value('conversation_id');
        if (is_string($conversationId)) {
            WebChatPresence::typing((string) $account->workspace_id, $conversationId);
        }
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        return new WebhookBatch;
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    /** El chat de la web no le cuesta nada al negocio por mensaje. */
    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): float
    {
        return 0.0;
    }

    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            official: true,
            marketing: false,
            templates: false,
            freeText: true,
            buttons: false,
            lists: false,
            templateButtons: false,
            templateMediaHeader: false,
            media: ['image', 'document'],
            location: false,
            contactCard: false,
            reactions: false,
            window24h: false,
            maxText: 2000,
            ratePerSecond: 50,
        );
    }
}
