<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/** Cuántas apps y cuántas herramientas prendidas entre todas (0.90.0): con más, el agente se confunde y cada respuesta cuesta más. */
final class AppLimits
{
    public static function apps(): int
    {
        return max(1, (int) config('igr-ai.apps.max_per_workspace', 10));
    }

    public static function tools(): int
    {
        return max(1, (int) config('igr-ai.apps.max_tools_on', 15));
    }

    public static function connected(string $workspaceId): int
    {
        return AgentApp::query()->where('workspace_id', $workspaceId)->count();
    }

    /** Las herramientas prendidas entre todas las apps. */
    public static function on(string $workspaceId): int
    {
        return AgentAction::query()->where('workspace_id', $workspaceId)->where('type', 'mcp')->where('status', 'active')->count();
    }

    public static function left(string $workspaceId): int
    {
        return self::tools() - self::on($workspaceId);
    }

    /**
     * De a uno por negocio: contar cuántas hay prendidas y prender otra es una sola cosa.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function alone(string $workspaceId, callable $do): mixed
    {
        return Cache::lock('igr-agent:apps:'.$workspaceId, 20)->block(8, $do);
    }

    /**
     * Antes de guardar una acción `mcp`, se prenda desde donde se prenda (su app, el selector de permisos o la lista de acciones): no pasa del tope,
     * no vuelve sin revisarla si cambió, y una que solo consulta no le pide confirmación al cliente, porque al confirmar se le mandaría tal cual todo lo
     * que contestó la app.
     */
    public static function guard(AgentAction $action): void
    {
        if ($action->type !== 'mcp') {
            return;
        }
        if ($action->kind === 'read' && $action->permission === 'customer' && $action->isDirty(['permission', 'kind'])) {
            throw ValidationException::withMessages(['permission' => __('«:name» solo consulta un dato en :app: tu agente la usa sola o le pregunta a tu equipo.', self::names($action))]);
        }
        if ($action->status !== 'active' || ! $action->isDirty('status')) {
            return;
        }
        if (self::changed($action)) {
            throw ValidationException::withMessages(['status' => __('«:name» cambió en :app. Ábrela y revísala para volver a usarla.', self::names($action))]);
        }
        if (self::left($action->workspace_id) <= 0) {
            throw ValidationException::withMessages(['status' => self::full()]);
        }
        // Apagada no contaba para el tope de acciones (`SaveAgentAction::used`).
        $workspace = $action->getOriginal('status') === 'paused' ? Workspace::query()->find($action->workspace_id) : null;
        $save = app(SaveAgentAction::class);
        if ($workspace !== null && $save->used($workspace) >= $save->max($workspace)) {
            throw ValidationException::withMessages(['status' => __('Llegaste al tope de :max acciones. Borra las que no uses.', ['max' => $save->max($workspace)])]);
        }
    }

    /** ¿Lo que hace ahora es lo que alguien aprobó? La apagada no se compara cada día: se compara al prenderla. */
    private static function changed(AgentAction $action): bool
    {
        $own = AppTool::of($action);
        if ($own->change !== null) {
            return true;
        }
        $app = AgentApp::query()->where('workspace_id', $action->workspace_id)->find($action->agent_app_id, ['id', 'workspace_id', 'tools', 'tools_complete']);
        $now = $app?->tool($own->name);

        return $app !== null && $own->seen !== [] && ($now !== null || $app->tools_complete) && ToolChange::between($own->seen, $now, $action->kind === 'write') !== [];
    }

    /** Dos personas prendieron dos a la vez por caminos distintos: la que sobra se apaga y se dice. */
    public static function settle(AgentAction $action): void
    {
        if ($action->type === 'mcp' && $action->status === 'active' && $action->wasChanged('status') && self::left($action->workspace_id) < 0) {
            AgentAction::query()->whereKey($action->id)->toBase()->update(['status' => 'paused']);
            $action->forceFill(['status' => 'paused'])->syncOriginalAttribute('status');
            throw ValidationException::withMessages(['status' => self::full()]);
        }
    }

    public static function full(): string
    {
        return __('Ya tienes :max prendidas entre todas tus apps. Con más, tu agente se confunde al elegir y cada respuesta cuesta más. Apaga una para prender esta.', ['max' => self::tools()]);
    }

    /** @return array{name: string, app: string} */
    private static function names(AgentAction $action): array
    {
        return ['name' => $action->name, 'app' => AppTool::of($action)->appName];
    }
}
