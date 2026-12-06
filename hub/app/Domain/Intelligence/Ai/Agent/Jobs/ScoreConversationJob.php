<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Intelligence\Ai\Agent\Actions\ScoreConversation;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Califica un chat en calma o cerrado (0.18.0, cola `ai`, `ScoreConversation`). Solo lleva IDs; uno a la vez por chat.
 * Si la IA no está disponible, el chat se vuelve a tomar en la siguiente vuelta de `igr:agent:score`.
 */
final class ScoreConversationJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 1800;

    public function __construct(public string $workspaceIdValue, public string $conversationId)
    {
        $this->onQueue('ai');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->conversationId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(ScoreConversation $score): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $conversation = Conversation::query()->find($this->conversationId);
        if ($workspace === null || $conversation === null || ScoreConversation::skipped($workspace->id, $conversation->id, $conversation->last_message_at)) {
            return;
        }
        $score->handle($workspace, $conversation);
    }
}
