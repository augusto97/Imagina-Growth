<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Listeners;

use App\Domain\Measurement\AdChats\ChatConversions;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;

/** El lead que nace en el chat de un anuncio de clic a WhatsApp se le avisa a Meta (`LeadSubmitted`, 0.75.0). */
final class ReportChatLead
{
    public function __construct(private readonly ChatConversions $chats, private readonly CurrentWorkspace $current) {}

    public function handle(EventIngested $event): void
    {
        $workspace = $event->event === 'lead.created' ? Workspace::query()->find($event->workspaceId) : null;
        if ($workspace !== null) {
            $this->current->run($workspace, fn () => $this->chats->leadCreated($workspace, $event));
        }
    }
}
