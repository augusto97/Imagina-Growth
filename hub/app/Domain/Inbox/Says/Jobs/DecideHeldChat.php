<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Jobs;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Says\SaysRouting;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Se acabó el tiempo de la IA para leer lo que escribió (0.93.0, `SaysRouting`): el chat se reparte con la regla de abajo. Fuera de la cola de la IA. */
final class DecideHeldChat implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 30;

    public function __construct(public string $workspaceIdValue, public string $conversationId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(AssignConversation $assign): void
    {
        $conversation = Conversation::query()->find($this->conversationId);
        $held = $conversation !== null ? SaysRouting::release($conversation) : null;
        if ($conversation !== null && $held !== null) {
            $assign->auto($conversation, reopened: $held['reopened']);
        }
    }
}
