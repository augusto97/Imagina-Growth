<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Intelligence\Ai\Agent\Actions\GenerateAgentQuestions;
use App\Domain\Intelligence\Ai\Agent\Jobs\AskOwner;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Console\Command;

/**
 * Cada hora (0.13.0, inteligencia.md §6.10): en los espacios con el agente prendido y «Te pregunta para mejorar» activo,
 * el agente revisa sus conversaciones una vez al día, en horario de oficina del negocio, y le pregunta al dueño lo que no
 * sabe (AskOwner en la cola `ai`). Con `--now`, revisa ya mismo sin esperar su hora.
 */
final class AgentQuestionsCommand extends Command
{
    protected $signature = 'igr:agent:questions {--now : Revisar ya, sin esperar el horario}';

    protected $description = 'El agente con IA le pregunta al dueño lo que no sabe (una vez al día)';

    public function handle(): int
    {
        $queued = 0;
        $rows = AgentSettings::withoutWorkspaceScope()->where('enabled', true)->get(['workspace_id', 'learning']);
        foreach ($rows as $row) {
            if (! $row->learningRules()['ask']) {
                continue;
            }
            $workspace = Workspace::query()->find($row->workspace_id);
            if ($workspace === null || $workspace->status !== 'active' || (! $this->option('now') && ! GenerateAgentQuestions::due($workspace))) {
                continue;
            }
            AskOwner::dispatch($workspace->id);
            $queued++;
        }
        $this->line("Revisiones encoladas: {$queued}");

        return self::SUCCESS;
    }
}
