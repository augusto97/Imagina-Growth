<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Workspaces\Models\Workspace;

/**
 * Mostrarle al cliente que ya leyeron su mensaje (0.80.0, `workspaces.settings.inbox.read_receipts`): encendido de fábrica, se
 * apaga en los ajustes de la bandeja. Sale cuando el chat deja de estar sin leer (`UpdateConversation::markRead`, `MarkInboundSeen`)
 * y cuando la IA va a responder.
 */
final class ReadReceipts
{
    /** WhatsApp deja marcar leído un mensaje de hasta 30 días. */
    public const MAX_DAYS = 30;

    public static function on(Workspace $workspace): bool
    {
        return $workspace->setting('inbox.read_receipts', true) !== false;
    }
}
