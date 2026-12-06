<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Intelligence\Ai\Agent\Actions\ReviewAgentKnowledge;
use App\Domain\Intelligence\Ai\Agent\Jobs\OrganizeKnowledge;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Cada hora (0.14.0, inteligencia.md §6.11): en los espacios con el agente prendido y «Ordena lo que sabe» activo, si
 * algo de lo que sabe cambió, lo revisa todo junto una vez al día como mucho, en horario de oficina del negocio
 * (OrganizeKnowledge en la cola `ai`). Con `--now`, revisa ya mismo, sin esperar su hora ni que algo cambie.
 */
final class AgentOrganizeCommand extends Command
{
    protected $signature = 'igr:agent:organize {--now : Revisar ya, sin esperar el horario}';

    protected $description = 'El agente con IA ordena lo que sabe (choques, repetidos y lo que está en otro lugar)';

    public function __construct(private readonly CurrentWorkspace $current)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $queued = 0;
        $rows = AgentSettings::withoutWorkspaceScope()->where('enabled', true)->get(['workspace_id', 'learning']);
        foreach ($rows as $row) {
            if (! $row->learningRules()['organize']) {
                continue;
            }
            $workspace = Workspace::query()->find($row->workspace_id);
            if ($workspace === null || $workspace->status !== 'active') {
                continue;
            }
            // `due` compara la huella de lo que sabe: lee sus tablas con el espacio de trabajo como actual.
            if (! $this->option('now') && ! $this->current->run($workspace, fn () => ReviewAgentKnowledge::due($workspace))) {
                continue;
            }
            OrganizeKnowledge::dispatch($workspace->id);
            $queued++;
        }
        $this->line("Revisiones encoladas: {$queued}");

        return self::SUCCESS;
    }
}
