<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Intelligence\Ai\Agent\Actions\GroupAgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Jobs\GroupFrictions;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Console\Command;

/**
 * Cada hora (0.89.0, docs/diseno/se-mantiene-solo.md §6): en cada negocio donde el agente atendió hace poco, una vez por noche en su hora, junta
 * los chats en los que se quedó sin respuesta (`GroupFrictions`, cola `ai`). También con el agente apagado: lo que ya pasó se sigue viendo, sin
 * usar la IA. Con `--now`, ya mismo.
 */
final class AgentFrictionsCommand extends Command
{
    protected $signature = 'igr:agent:frictions {--now : Revisar ya, sin esperar la madrugada}';

    protected $description = 'Junta por asunto los chats en los que el agente con IA no supo qué responder (una vez por noche)';

    public function handle(): int
    {
        $queued = 0;
        foreach (AgentSettings::withoutWorkspaceScope()->get(['workspace_id']) as $row) {
            $workspace = Workspace::query()->find($row->workspace_id);
            if ($workspace === null || $workspace->status !== 'active' || (! $this->option('now') && ! GroupAgentFrictions::due($workspace))) {
                continue;
            }
            GroupFrictions::dispatch($workspace->id);
            $queued++;
        }
        $this->line("Negocios encolados: {$queued}");

        return self::SUCCESS;
    }
}
