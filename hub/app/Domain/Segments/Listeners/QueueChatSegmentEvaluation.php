<?php

declare(strict_types=1);

namespace App\Domain\Segments\Listeners;

use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Segments\Support\SegmentSignals;

/**
 * Llegó un mensaje de la persona por cualquier canal de la bandeja (0.33.0, K5): los grupos según los chats de ese
 * contacto se reevalúan (escribió en los últimos N días, lo atendió la IA…).
 */
final class QueueChatSegmentEvaluation
{
    public function handle(InboundMessageReceived $event): void
    {
        SegmentSignals::chatChanged($event->workspaceId, $event->contactId);
    }
}
