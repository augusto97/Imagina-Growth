<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Jobs;

use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Support\AppCheck;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Revisa una app conectada en la cola (0.90.0, `AppCheck`). Solo lleva ids: su enlace y sus claves nunca viajan en un trabajo. */
final class CheckAgentApp implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 120;

    /** @param  bool  $sure  acaba de fallar también al usarla */
    public function __construct(public readonly string $workspaceId, public readonly string $appId, public readonly bool $sure = false)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->appId;
    }

    public function handle(CurrentWorkspace $current, AppCheck $check): void
    {
        $workspace = Workspace::query()->find($this->workspaceId);
        if ($workspace === null) {
            return;
        }
        $current->run($workspace, function () use ($workspace, $check): void {
            $app = AgentApp::query()->where('workspace_id', $workspace->id)->find($this->appId);
            if ($app !== null) {
                $check->now($app, sure: $this->sure);
            }
        });
    }
}
