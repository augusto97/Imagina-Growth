<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Actions;

use App\Domain\AgentApps\Login\LoginDiscovery;
use App\Domain\AgentApps\Mcp\AppClient;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\AgentApps\Mcp\ToolList;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Support\AppLimits;
use App\Domain\AgentApps\Support\AppLink;
use App\Domain\AgentApps\Support\AppName;
use App\Domain\AgentApps\Support\AppState;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Conecta otra app, o le cambia el enlace o la clave a una (0.90.0, docs/diseno/conexiones-abiertas.md §4.2): primero se entra y se lee lo que sabe
 * hacer; solo si contesta se guarda. Nace con todo apagado. Si pide entrar, contesta cómo: con la cuenta (`login`) o con una clave (`key`).
 */
final class ConnectApp
{
    public function __construct(private readonly AppState $state, private readonly RecordAuditLog $audit) {}

    /**
     * @param  AgentApp|null  $app  la que se está arreglando
     * @return AgentApp|'login'|'key'
     *
     * @throws AppError
     */
    public function handle(Workspace $workspace, AppLink $link, ?string $userId, ?AgentApp $app = null): AgentApp|string
    {
        $this->roomFor($workspace, $app);
        foreach (AgentApp::query()->where('workspace_id', $workspace->id)->get() as $other) {
            if ($other->id !== $app?->id && $other->auth !== 'login' && $other->secret('url') === $link->url && $other->secret('key') === $link->key) {
                throw ValidationException::withMessages(['link' => __('Ya conectaste esa app: es «:name».', ['name' => $other->name])]);
            }
        }
        $client = new AppClient($link->access(), null, Deadline::in(AppClient::seconds()));
        try {
            $list = $client->tools();
        } catch (AppError $e) {
            if ($e->needsAccess() && $link->key === null) {
                return LoginDiscovery::find($link->url, $e->challenge, Deadline::in(AppClient::seconds())) !== null ? 'login' : 'key';
            }
            throw $e;
        } finally {
            $client->close();
        }

        return $this->keep($workspace, $app, ['service' => $link->service, 'host' => $link->host, 'auth' => $link->key !== null ? 'key' : 'none', 'secrets' => $link->secrets(), 'expires_at' => null],
            $list, $client, $userId);
    }

    /**
     * Ya contestó: se guarda. La usan también las que entran con la cuenta (`FinishLogin`).
     *
     * @param  array<string, mixed>  $data
     */
    public function keep(Workspace $workspace, ?AgentApp $app, #[SensitiveParameter] array $data, ToolList $list, AppClient $client, ?string $userId): AgentApp
    {
        $app = AppLimits::alone($workspace->id, function () use ($workspace, $app, $data, $client, $userId): AgentApp {
            $this->roomFor($workspace, $app);
            $new = $app === null;
            $app ??= new AgentApp(['workspace_id' => $workspace->id, 'created_by' => $userId, 'name' => AppName::for($workspace->id, $data['service'], $client->serverName(), $data['host'])]);
            $before = $new ? null : self::auditView($app);
            DB::transaction(function () use ($app, $data, $new): void {
                $app->forceFill($data)->save();
                if (! $new) {
                    self::tellActions($app);
                }
            });
            $this->audit->handle($new ? 'agent.app_connected' : 'agent.app_updated', $app, ['before' => $before, 'after' => self::auditView($app)], $workspace->id, null, $userId);

            return $app;
        });
        $this->state->listed($app, $list, $client->protocol(), $userId);

        return $app;
    }

    public function rename(Workspace $workspace, AgentApp $app, string $name, ?string $userId): AgentApp
    {
        $before = self::auditView($app);
        $app->forceFill(['name' => AppName::free($workspace->id, $name, $app->id)]);
        if ($app->isDirty('name')) {
            DB::transaction(function () use ($app): void {
                $app->save();
                self::tellActions($app);
            });
            $this->audit->handle('agent.app_updated', $app, ['before' => $before, 'after' => self::auditView($app)], $workspace->id, null, $userId);
        }

        return $app;
    }

    /**
     * Lo que va a la auditoría y a cualquier parte: nunca el enlace ni una clave.
     *
     * @return array<string, mixed>
     */
    public static function auditView(AgentApp $app): array
    {
        return ['name' => $app->name, 'service' => $app->service, 'host' => $app->host, 'auth' => $app->auth];
    }

    /** Cada acción lleva el nombre de su app consigo (`SetAppTool::app`). */
    private static function tellActions(AgentApp $app): void
    {
        foreach (AppState::actions($app) as $action) {
            $action->forceFill(['request' => SetAppTool::app($app) + (array) $action->request])->save();
        }
    }

    private function roomFor(Workspace $workspace, ?AgentApp $app): void
    {
        if ($app === null && AppLimits::connected($workspace->id) >= AppLimits::apps()) {
            throw ValidationException::withMessages(['link' => __('Ya tienes :max apps conectadas, que es el tope. Desconecta una que no uses.', ['max' => AppLimits::apps()])]);
        }
    }
}
