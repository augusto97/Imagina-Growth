<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Intelligence\Ai\Agent\Jobs\SendAgentFollowUp;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Cada 15 minutos (0.10.0): en los espacios con el seguimiento automático prendido, los chats en los que el cliente dejó
 * de responder a la IA reciben su seguimiento (`AgentFollowUp`, `SendAgentFollowUp` en la cola `ai`). Un chat no se
 * encola dos veces por el mismo mensaje de la IA.
 */
final class AgentFollowUpsCommand extends Command
{
    protected $signature = 'igr:agent:follow-ups';

    protected $description = 'Retoma con la IA los chats en los que el cliente dejó de responder (seguimiento automático)';

    public function handle(CurrentWorkspace $current): int
    {
        $queued = 0;
        $rows = AgentSettings::withoutWorkspaceScope()->where('enabled', true)->whereNotNull('follow_up')->get(['workspace_id']);
        foreach ($rows as $row) {
            $workspace = Workspace::query()->find($row->workspace_id);
            if ($workspace === null) {
                continue;
            }
            $queued += $current->run($workspace, function () use ($workspace): int {
                $n = 0;
                foreach (AgentFollowUp::due($workspace, AgentSettings::current($workspace->id)) as $item) {
                    $c = $item['conversation'];
                    if (Cache::add('ws:'.$workspace->id.':agent-follow-up:'.$c->id.':'.$c->last_outbound_at?->getTimestamp(), 1, now()->addHours(6))) {
                        SendAgentFollowUp::dispatch($workspace->id, $c->id);
                        $n++;
                    }
                }

                return $n;
            });
        }
        $this->line("Seguimientos encolados: {$queued}");

        return self::SUCCESS;
    }
}
