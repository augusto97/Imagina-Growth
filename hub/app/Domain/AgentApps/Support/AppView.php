<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Actions\SetAppTool;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Support\LooseTools;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/** Lo que ve una persona de las apps conectadas (0.90.0): su nombre y su dominio, nunca el enlace ni una clave. */
final class AppView
{
    /** @return array<string, mixed> todas, con cuántas hay prendidas y qué tan cerca se está del tope */
    public static function index(Workspace $workspace): array
    {
        $apps = AgentApp::query()->where('workspace_id', $workspace->id)->orderBy('created_at')->orderBy('id')
            ->get(['id', 'workspace_id', 'name', 'service', 'host', 'auth', 'tools_count', 'tools_complete', 'status', 'problem', 'problem_at', 'checked_at', 'created_at']);
        $actions = AgentAction::query()->where('workspace_id', $workspace->id)->where('type', 'mcp')->get(['id', 'agent_app_id', 'status', 'request'])->groupBy('agent_app_id');

        return [
            'apps' => $apps->map(fn (AgentApp $app): array => self::app($app, $actions->get($app->id) ?? collect()))->values()->all(),
            'limits' => self::limits($workspace),
            // Un proveedor de IA no aceptó estas herramientas y hubo que ofrecérselas de otra forma: puede equivocarse más con ellas.
            'loose' => LooseTools::failing($workspace->id),
        ];
    }

    /** @return array{apps: int, connected: int, tools: int, on: int} */
    public static function limits(Workspace $workspace): array
    {
        return ['apps' => AppLimits::apps(), 'connected' => AppLimits::connected($workspace->id), 'tools' => AppLimits::tools(), 'on' => AppLimits::on($workspace->id)];
    }

    /** @return array<string, mixed> una, con todo lo que sabe hacer */
    public static function detail(AgentApp $app): array
    {
        $actions = AppState::actions($app);
        $uses = AgentActionRun::query()->where('workspace_id', $app->workspace_id)->whereIn('action_id', $actions->pluck('id')->all())->where('is_test', false)
            ->where('created_at', '>=', now()->subDays(30))->whereNotIn('status', ['simulated', 'rejected'])->groupBy('action_id')->selectRaw('action_id, count(*) as c')->pluck('c', 'action_id')->all();
        $byTool = $actions->keyBy(fn (AgentAction $a): string => AppTool::of($a)->name)->all();
        $tools = [];
        foreach ($app->tools ?? [] as $tool) {
            $tools[] = self::tool($tool, $byTool[$tool['name']] ?? null, $uses);
            unset($byTool[$tool['name']]);
        }
        // Las que alguien prendió y la app ya no tiene.
        $gone = array_map(fn (AgentAction $a): array => ['gone' => $app->tools_complete] + self::tool(AppTool::of($a)->seen, $a, $uses), array_values(array_filter($byTool, fn (AgentAction $a): bool => AppTool::of($a)->seen !== [])));

        return self::app($app, $actions) + ['tools' => [...$gone, ...$tools]];
    }

    /**
     * @param  Collection<int, AgentAction>  $actions
     * @return array<string, mixed>
     */
    private static function app(AgentApp $app, Collection $actions): array
    {
        return [
            'id' => $app->publicId(), 'name' => $app->name, 'service' => $app->service, 'host' => $app->host, 'auth' => $app->auth, 'status' => $app->status,
            'problem' => $app->problem, 'problem_text' => $app->status === 'on' || $app->problem === null ? null : AppProblems::text($app->problem, $app->name, $app->auth, alone: true),
            'problem_at' => $app->status === 'on' ? null : $app->problem_at?->toIso8601String(), 'checked_at' => $app->checked_at?->toIso8601String(),
            'tools_count' => $app->tools_count, 'tools_complete' => $app->tools_complete,
            'on' => $actions->where('status', 'active')->count(),
            'changed' => $actions->filter(fn (AgentAction $a): bool => $a->status !== 'active' && is_array(((array) $a->request)['change'] ?? null))->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $tool  `ToolCatalog`
     * @param  array<string, int|string>  $uses
     * @return array<string, mixed>
     */
    public static function tool(array $tool, ?AgentAction $action, array $uses = []): array
    {
        return [
            'gone' => false, 'name' => $tool['name'], 'title' => $tool['title'], 'about' => $tool['about'], 'reads' => $tool['reads'], 'destroys' => $tool['destroys'], 'hash' => $tool['hash'],
            'why' => $tool['why'], 'why_text' => ToolCatalog::why($tool['why']), 'more' => $tool['more'],
            'fields' => array_values(array_map(fn (array $f): array => [
                'key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'], 'type_text' => ToolChange::type($f), 'required' => $f['required'] && ! ($f['nullable'] ?? false),
                'about' => $f['description'] ?? null, 'options' => array_map(fn (mixed $o): string => is_bool($o) ? ($o ? 'true' : 'false') : (string) $o, $f['options'] ?? []),
                // Quién lo puede poner además del agente: la ficha del cliente y siempre lo mismo.
                'from_contact' => $f['type'] === 'string', 'fixable' => in_array($f['type'], SetAppTool::SIMPLE, true) && ! SetAppTool::looksSecret($f['key']),
            ], array_filter($tool['fields'], fn (array $f): bool => $f['type'] !== 'const'))),
            'proposal' => ToolCatalog::proposal($tool) + ['fill' => (object) array_map(fn (array $f): string => $f['from'], AppTool::proposedFill($tool['fields']))],
            'action' => $action !== null ? self::action($action, (int) ($uses[$action->id] ?? 0)) : null,
        ];
    }

    /** @return array<string, mixed> cómo quedó la que alguien prendió */
    private static function action(AgentAction $action, int $uses): array
    {
        $own = AppTool::of($action);

        return [
            'id' => $action->publicId(), 'on' => $action->status === 'active', 'name' => $action->name, 'when' => $action->when, 'kind' => $action->kind, 'permission' => $action->permission,
            'labels' => (object) $own->labels, 'fill' => (object) $own->fill, 'change' => $own->change, 'down' => ActionHealth::view($action), 'uses_30d' => $uses,
            'last_used_at' => $action->last_used_at?->toIso8601String(),
        ];
    }
}
