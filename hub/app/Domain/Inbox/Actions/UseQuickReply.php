<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Support\QuickReplyContent;
use App\Domain\Inbox\Support\QuickReplySteps;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use InvalidArgumentException;

/**
 * Usar una respuesta rápida en un chat (0.32.0, revisión de módulos C6): lo que llega al editor antes de enviar.
 *
 * - El texto con los datos **del contacto de ese chat** (`QuickReplyContent::render`).
 * - El archivo, si el canal lo manda (`ChannelCapabilities::sends`): una copia queda a la espera del envío como si se
 *   hubiera adjuntado (`InboxMedia::stageQuickReplyFile`) y sale por `SendInboxMessage` con `media`; si el canal no lo
 *   manda, `attachment_blocked = channel`, y si ya no está, `missing`.
 * - La ubicación: si el proveedor la manda (`ChannelCapabilities::$location`), aparte para enviarla después del texto
 *   (`SendInboxMessage` con `type = location`); si no, al final del texto con el enlace de mapas.
 * - Lo que va a pasar al enviarla (`does`, 0.88.0): los pasos corren cuando el mensaje sale (`RunQuickReplySteps::afterSend`).
 *
 * `compose` arma lo mismo sin preparar el archivo: es lo que se muestra y se manda a varios chats a la vez (`SendToChats`).
 */
final class UseQuickReply
{
    public function __construct(
        private readonly QuickReplyContent $content,
        private readonly DriverRegistry $drivers,
    ) {}

    /**
     * @return array{text: string, upload: array{id: string, name: string, kind: string, mime: string, size: int}|null, attachment_blocked: string|null, location: array{lat: float, lng: float, name?: string, address?: string}|null, does: list<array{type: string, text: string, problem: string|null}>}
     */
    public function handle(Workspace $workspace, Conversation $conversation, QuickReply $reply): array
    {
        $made = $this->compose($workspace, Contact::query()->find($conversation->contact_id), ChannelAccount::query()->find($conversation->channel_account_id), $reply);
        $upload = $made['file'] !== null ? InboxMedia::stageQuickReplyFile($workspace->id, $conversation->id, $made['file']) : null;

        return ['text' => $made['text'], 'upload' => $upload, 'attachment_blocked' => $made['blocked'] ?? ($made['file'] !== null && $upload === null ? 'missing' : null),
            'location' => $made['location'], 'does' => (new QuickReplySteps($workspace))->describe($reply->steps)];
    }

    /**
     * Lo que le llega a esta persona por este canal: `blocked` es `channel` si el canal no manda el archivo.
     *
     * @return array{text: string, file: array{path: string, name: string, kind: string, mime: string, size: int}|null, blocked: string|null, location: array{lat: float, lng: float, name?: string, address?: string}|null}
     *
     * @throws InvalidArgumentException si el texto no se puede leer
     */
    public function compose(Workspace $workspace, ?Contact $contact, ?ChannelAccount $account, QuickReply $reply): array
    {
        $text = $this->content->render($workspace, $contact, $reply->body);
        $caps = $account !== null ? $this->drivers->capabilitiesOf($account) : null;
        $file = is_array($reply->attachment) ? $reply->attachment : null;
        $blocked = $file !== null && ($caps === null || ! $caps->sends((string) ($file['kind'] ?? '')));
        $place = QuickReplyContent::location($reply->location);
        if ($place !== null && ($caps === null || ! $caps->location)) {
            [$text, $place] = [trim($text."\n\n".QuickReplyContent::locationText($place)), null];
        }

        return ['text' => $text, 'file' => $blocked ? null : $file, 'blocked' => $blocked ? 'channel' : null, 'location' => $place];
    }
}
