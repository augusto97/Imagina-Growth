<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Intelligence\Ai\Agent\Actions\LearnFromTeamReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Mira qué aprende el agente de una respuesta del equipo (0.12.0, cola `ai`). Sale unos segundos después de que alguien
 * del equipo escribe (`igr-ai.learning.lesson_delay_seconds`, por si manda varios mensajes) y es único por turno. Solo
 * lleva IDs: los textos se leen cifrados de la base.
 */
final class LearnFromTeam implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 90;

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue, public string $conversationId, public string $turnId)
    {
        $this->onQueue('ai');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->turnId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(LearnFromTeamReply $learn): void
    {
        $conversation = Conversation::query()->find($this->conversationId);
        $turn = AgentTurn::query()->find($this->turnId);
        if ($conversation !== null && $turn !== null) {
            $learn->handle($conversation, $turn);
        }
    }
}
