<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Console;

use App\Domain\AgentApps\Jobs\CheckAgentApp;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Console\Command;

/**
 * Las apps conectadas que toca revisar (0.90.0, docs/diseno/conexiones-abiertas.md §4.1): una vez al día, y más seguido la que está fallando. Solo
 * las encola: cada una se revisa por su lado y una lenta no frena a las demás.
 */
final class CheckAgentAppsCommand extends Command
{
    protected $signature = 'igr:agent:apps-check';

    protected $description = 'Encola la revisión de las apps conectadas al agente que ya les toca';

    private const PER_RUN = 500;

    public function handle(): int
    {
        $apps = AgentApp::withoutWorkspaceScope()->where('next_check_at', '<=', now())->orderBy('next_check_at')->limit(self::PER_RUN)->get(['id', 'workspace_id']);
        $open = Workspace::query()->whereIn('id', $apps->pluck('workspace_id')->unique()->all())->where('status', 'active')->pluck('id')->flip();
        $queued = 0;
        foreach ($apps as $app) {
            if (! $open->has($app->workspace_id)) {
                // Un negocio cerrado o en pausa: que no vuelva a salir en cada vuelta.
                AgentApp::withoutWorkspaceScope()->whereKey($app->id)->toBase()->update(['next_check_at' => now()->addDay()]);

                continue;
            }
            CheckAgentApp::dispatch($app->workspace_id, $app->id);
            $queued++;
        }
        $this->line("Apps por revisar: {$queued}");

        return self::SUCCESS;
    }
}
