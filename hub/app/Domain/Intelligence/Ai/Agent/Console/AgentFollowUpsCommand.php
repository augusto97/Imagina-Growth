<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Intelligence\Ai\Agent\Jobs\SendAgentFollowUp;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cada 15 minutos (0.10.0): en los espacios con el seguimiento automático prendido, los chats en los que el cliente dejó
 * de responder reciben su seguimiento (`AgentFollowUp::due`, `SendAgentFollowUp` en la cola `ai`). Un chat no se encola
 * dos veces por el mismo mensaje.
 */
final class AgentFollowUpsCommand extends Command
{
    protected $signature = 'igr:agent:follow-ups';

    protected $description = 'Retoma con la IA los chats en los que el cliente dejó de responder (seguimiento automático)';

    public function handle(CurrentWorkspace $current): int
    {
        $queued = 0;
        // También los negocios donde solo un agente con su función tiene el seguimiento prendido (0.73.0).
        $rows = AgentSettings::withoutWorkspaceScope()->where('enabled', true)
            ->where(fn ($q) => $q->whereNotNull('follow_up')->orWhereIn('workspace_id', AgentProfile::withoutWorkspaceScope()->whereNotNull('published')->select('workspace_id')))
            ->pluck('workspace_id');
        foreach (Workspace::query()->whereIn('id', $rows)->orderBy('id')->lazyById(200) as $workspace) {
            try {
                $queued += $current->run($workspace, function () use ($workspace): int {
                    $due = AgentFollowUp::due($workspace, AgentConfig::published($workspace->id));
                    foreach ($due as $conversation) {
                        SendAgentFollowUp::dispatch($workspace->id, $conversation->id);
                    }

                    return count($due);
                });
            } catch (Throwable $e) {
                // Un negocio con un problema no deja a los demás sin sus seguimientos.
                report($e);
            }
        }
        $this->line("Seguimientos encolados: {$queued}");

        return self::SUCCESS;
    }
}
