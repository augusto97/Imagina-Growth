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
        $contact = Contact::query()->find($conversation->contact_id);
        $text = $this->content->render($workspace, $contact, $reply->body);
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $caps = $account !== null ? $this->drivers->capabilitiesOf($account) : null;

        $upload = null;
        $blocked = null;
        if (is_array($reply->attachment)) {
            if ($caps === null || ! $caps->sends((string) ($reply->attachment['kind'] ?? ''))) {
                $blocked = 'channel';
            } else {
                $upload = InboxMedia::stageQuickReplyFile($workspace->id, $conversation->id, $reply->attachment);
                $blocked = $upload === null ? 'missing' : null;
            }
        }

        $location = null;
        $place = QuickReplyContent::location($reply->location);
        if ($place !== null && $caps !== null && $caps->location) {
            $location = $place;
        } elseif ($place !== null) {
            $text = trim($text."\n\n".QuickReplyContent::locationText($place));
        }

        return ['text' => $text, 'upload' => $upload, 'attachment_blocked' => $blocked, 'location' => $location, 'does' => (new QuickReplySteps($workspace))->describe($reply->steps)];
    }
}
