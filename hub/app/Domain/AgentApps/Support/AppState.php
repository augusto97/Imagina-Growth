<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\ToolList;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Cómo va cada app conectada (0.90.0, docs/diseno/conexiones-abiertas.md §4.1): **el** lugar donde se anota que contestó con su lista (`listed`) o
 * que no (`failed`), con lo que eso le hace a las herramientas prendidas. Se avisa una vez por cada cosa, y por la app entera.
 *
 * - No nos deja entrar (`login`): sus herramientas esperan a que alguien vuelva a entrar.
 * - No contesta (`down`): con dos revisiones malas seguidas, o una después de una falla de verdad. Se vuelve a intentar cada vez más espaciado y,
 *   cuando contesta, vuelven solas.
 * - Una herramienta cambió (`ToolChange`): esa queda en pausa con el antes y el después. Si la app la deja otra vez como estaba, vuelve sola: es la
 *   misma que la persona aprobó.
 */
final class AppState
{
    /** Cada cuánto se reintenta una que no contesta: diez minutos más cada vez, hasta una hora. */
    private const RETRY_MINUTES = 10;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** Su lista de ahora. Devuelve si la app había dejado de funcionar y volvió. */
    public function listed(AgentApp $app, ToolList $list, ?string $protocol, ?string $userId = null): bool
    {
        // Hay apps que repiten su propio enlace en lo que dicen de sí mismas.
        /** @var list<array<string, mixed>> $tools */
        $tools = ToolAnswer::without(ToolCatalog::from($list), $app->secretTexts());
        $known = array_column($app->tools ?? [], 'name');
        $back = $app->status !== 'on';
        $app->forceFill(['tools' => $tools, 'tools_count' => count($tools), 'tools_complete' => $list->complete, 'protocol' => $protocol ?? $app->protocol, 'status' => 'on', 'problem' => null,
            'problem_at' => null, 'failures' => 0, 'checked_at' => now(), 'next_check_at' => self::tomorrow()])->save();
        $actions = self::actions($app);
        if ($back) {
            ActionHealth::wake($actions);
        }
        $this->compare($app, $actions, $tools, $list->complete, $known);
        if ($back && $actions->where('status', 'active')->isNotEmpty()) {
            AppNotices::back($app, $userId);
        }

        return $back;
    }

    /** @param  bool  $sure  acaba de fallar también al usarla: no hay que esperar otra revisión */
    public function failed(AgentApp $app, AppError $error, bool $sure = false): void
    {
        $login = $error->needsAccess();
        $failures = min($app->failures + 1, 1000);
        // Sin volver a entrar no va a contestar otra cosa: una caída no tapa eso.
        $status = $login || $app->status === 'login' ? 'login' : ($sure || $failures >= 2 || $app->status === 'down' ? 'down' : 'on');
        $first = $status !== 'on' && $app->status !== $status;
        $app->forceFill([
            'status' => $status, 'failures' => $failures, 'problem' => $login || $app->status !== 'login' ? $error->reason : $app->problem, 'problem_at' => $first ? now() : ($app->problem_at ?? now()),
            // Un «no te dejo entrar» puede ser pasajero: se vuelve a mirar cada vez más espaciado, hasta una vez al día.
            'next_check_at' => now()->addMinutes($status === 'login' ? min(1440, self::RETRY_MINUTES * 2 ** min($failures - 1, 8)) : min(60, self::RETRY_MINUTES * $failures)),
        ])->save();
        if ($status === 'on') {
            return;
        }
        $actions = self::actions($app)->where('status', 'active');
        self::rest($app, $actions, $error->status);
        if ($first) {
            Log::info('igr.agent.app_'.$status, ['app' => $app->id, 'reason' => $error->reason, 'http_status' => $error->status]);
            // Sin nada prendido no le importa a nadie todavía: se ve al abrir la pantalla.
            if ($actions->isNotEmpty()) {
                AppNotices::stopped($app);
            }
        }
    }

    /**
     * Esperan a que la app vuelva: el agente no las ofrece.
     *
     * @param  Collection<int, AgentAction>  $actions
     */
    public static function rest(AgentApp $app, Collection $actions, ?int $httpStatus = null): void
    {
        $login = $app->status === 'login';
        ActionHealth::rest($actions, $login ? 'auth' : self::fault((string) $app->problem), $httpStatus ?? ($app->problem === 'forbidden' ? 403 : null), $login ? now()->addYears(5) : now()->addHours(2));
    }

    /** El motivo de una falla de la app como lo entiende `ActionHealth`. */
    public static function fault(string $reason): string
    {
        return match ($reason) {
            'auth', 'forbidden' => 'auth', 'timeout', 'connection', 'unsafe_url', 'too_large', 'http_5xx', 'busy', 'gone' => $reason, 'unpaid' => 'unpaid', 'moved' => 'changed', default => 'not_json',
        };
    }

    /** @return Collection<int, AgentAction> las herramientas de esa app que alguien prendió alguna vez */
    public static function actions(AgentApp $app): Collection
    {
        return AgentAction::query()->where('workspace_id', $app->workspace_id)->where('agent_app_id', $app->id)->orderBy('id')->get()->toBase();
    }

    /**
     * @param  Collection<int, AgentAction>  $actions
     * @param  list<array<string, mixed>>  $tools
     * @param  list<string>  $known  las que tenía antes de esta lista
     */
    private function compare(AgentApp $app, Collection $actions, array $tools, bool $complete, array $known): void
    {
        $now = array_column($tools, null, 'name');
        $changed = collect();
        $restored = collect();
        foreach ($actions as $action) {
            $request = (array) $action->request;
            $seen = is_array($request['seen'] ?? null) ? $request['seen'] : null;
            $waiting = is_array($request['change'] ?? null);
            // Una que apagó una persona no se toca: si la vuelve a prender, la ve como es ahora.
            if ($seen === null || ($action->status !== 'active' && ! $waiting)) {
                continue;
            }
            $tool = $now[$request['tool'] ?? ''] ?? null;
            if ($tool === null && ! $complete) {
                continue; // puede estar en lo que no se leyó
            }
            $name = $tool === null ? ToolChange::renamed($seen, $tools, $known) : null;
            $rows = ToolChange::between($seen, $tool, $action->kind === 'write', $name);
            if ($rows === [] && $waiting) {
                if ($this->restore($action)) {
                    $restored->push($action);
                }
            } elseif ($rows !== []) {
                $action->forceFill(['request' => ['change' => ['at' => $request['change']['at'] ?? now()->toIso8601String(), 'rows' => $rows, 'name' => $name]] + $request]);
                if ($action->status === 'active') {
                    $changed->push($action);
                    $this->pause($action);
                } else {
                    $action->save();
                }
            }
        }
        AppNotices::changed($app, $changed);
        AppNotices::restored($app, $restored);
    }

    private function pause(AgentAction $action): void
    {
        $action->forceFill(['status' => 'paused'] + ActionHealth::CLEAN)->save();
        // Lo que esperaba la confirmación de un cliente era con la de antes.
        SaveAgentAction::expirePending($action);
        $this->audit->handle('agent.action_status', $action, ['before' => ['status' => 'active'], 'after' => ['status' => 'paused', 'reason' => 'changed']], $action->workspace_id);
    }

    /** La app la dejó como estaba. Si mientras tanto se prendieron otras y ya no cabe, sigue en pausa. */
    private function restore(AgentAction $action): bool
    {
        try {
            AppLimits::alone($action->workspace_id, fn () => $action->forceFill(['status' => 'active', 'request' => array_diff_key((array) $action->request, ['change' => 1])] + ActionHealth::CLEAN)->save());
        } catch (ValidationException|LockTimeoutException) {
            $action->refresh();

            return false;
        }
        $this->audit->handle('agent.action_status', $action, ['before' => ['status' => 'paused'], 'after' => ['status' => 'active', 'reason' => 'restored']], $action->workspace_id);

        return true;
    }

    private static function tomorrow(): \DateTimeInterface
    {
        // Repartidas: que no se revisen todas las apps a la misma hora.
        return now()->addMinutes(max(1, (int) config('igr-ai.apps.check_hours', 24)) * 60 - random_int(0, 60));
    }
}
