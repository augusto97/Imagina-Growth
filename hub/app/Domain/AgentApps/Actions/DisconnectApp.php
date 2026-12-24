<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Actions;

use App\Domain\AgentApps\Login\LoginClient;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Support\AppLimits;
use App\Domain\AgentApps\Support\AppState;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentAction;
use App\Domain\Intelligence\Ai\Support\LooseTools;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Desconecta una app (0.90.0): el agente deja de tener sus acciones y se borran su enlace y sus claves. Si se entró con una cuenta, además se le dice
 * a la app que ese permiso ya no se usa; si no contesta, no importa: aquí ya no está.
 */
final class DisconnectApp
{
    private const GOODBYE_SECONDS = 3;

    public function __construct(private readonly SaveAgentAction $save, private readonly RecordAuditLog $audit) {}

    public function handle(Workspace $workspace, AgentApp $app, ?string $userId): void
    {
        $login = $app->auth === 'login' ? $app->secrets : [];
        $removed = AppLimits::alone($workspace->id, fn (): int => DB::transaction(function () use ($workspace, $app, $userId): int {
            $actions = AppState::actions($app);
            foreach ($actions as $action) {
                $this->save->delete($workspace, $action, $userId);
            }
            $app->delete();

            return $actions->count();
        }));
        LooseTools::forget($workspace->id);
        $this->audit->handle('agent.app_disconnected', $app, ['before' => ConnectApp::auditView($app) + ['actions' => $removed]], $workspace->id, null, $userId);
        $token = $login['refresh_token'] ?? $login['access_token'] ?? null;
        if (is_string($token) && $token !== '') {
            LoginClient::revoke($login, $token, Deadline::in(self::GOODBYE_SECONDS));
        }
    }
}
