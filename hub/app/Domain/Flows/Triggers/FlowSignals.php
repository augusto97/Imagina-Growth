<?php

declare(strict_types=1);

namespace App\Domain\Flows\Triggers;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Commerce\Models\Order;
use App\Domain\Flows\Actions\FinishRun;
use App\Domain\Flows\Engine\FlowEngine;
use App\Domain\Flows\Graph\Filters;
use App\Domain\Flows\Jobs\AdvanceFlowRun;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Flows\Support\EventProps;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Un evento de un contacto que importa a sus runs (corre dentro del contexto del
 * espacio de trabajo):
 *
 * - **Meta:** si es el evento meta del flujo (con sus filtros), el run termina
 *   `goal_reached` y guarda la conversión (pedido e ingreso) para la analítica.
 * - **Meta después de terminar (0.76.0):** casi todos los flujos acaban con el mensaje, así que la compra llega cuando el
 *   run ya cerró. Se sigue midiendo los días de la atribución (`MoneyGenerated::clickDays`), igual para el grupo de
 *   control: solo cambia el motivo y la fecha del cierre; no reabre el run, no envía nada ni repite `flow.exited`. Cuenta
 *   la última vez que la persona pasó por el flujo, así una compra no suma dos veces si entró de nuevo.
 * - **«Esperar hasta un evento»:** despierta los runs que lo esperan y siguen por
 *   la rama `event`.
 */
final class FlowSignals
{
    /** Cierres que no se miden después: no pasó el filtro de entrada (no la recorrió) o se unió con otro perfil que ya la recorría. */
    private const NOT_MEASURED = ['filter', 'merged'];

    public function __construct(private readonly FinishRun $finish, private readonly CurrentWorkspace $current) {}

    /**
     * @param  array<string, mixed>  $props
     * @param  CarbonImmutable|null  $at  cuándo pasó (el sitio manda por lotes: lo de antes de entrar no es una meta de después)
     */
    public function onEvent(string $contactId, string $event, string $eventId, array $props, ?CarbonImmutable $at = null): void
    {
        $at = ($at ?? CarbonImmutable::now())->min(CarbonImmutable::now())->utc();
        $since = $at->subDays(MoneyGenerated::clickDays($this->current->get()));
        // Una sola consulta, los runs de esta persona (índice `(workspace_id, contact_id, status)`): corre en cada evento.
        $runs = FlowRun::query()->where('contact_id', $contactId)
            ->where(fn ($q) => $q->whereIn('status', FlowRun::LIVE)->orWhere(fn ($q) => $q->where('ended_at', '>=', $since)->where('started_at', '<=', $at)
                ->whereNotIn('exit_reason', self::NOT_MEASURED)))
            ->orderBy('started_at')->orderBy('id')->get()->reject(fn (FlowRun $run) => $run->isTest());
        if ($runs->isEmpty()) {
            return;
        }
        // El evento que hizo entrar al run no es su meta (p. ej. «Venta cruzada»: entra y sale con order.paid).
        $isTrigger = fn (FlowRun $run): bool => (($run->context ?? [])['event_id'] ?? null) === $eventId;
        $flows = Flow::query()->whereKey($runs->pluck('flow_id')->unique()->all())->get()->keyBy('id');
        $isGoal = fn (Flow $flow): bool => $flow->goalEvent() === $event && Filters::matches((array) ($flow->goal['filters'] ?? []), $props);
        $latest = $runs->reject($isTrigger)->keyBy('flow_id'); // deja la última de cada flujo
        foreach ($runs as $run) {
            $flow = $flows->get($run->flow_id);
            if (! $flow instanceof Flow) {
                continue;
            }
            try {
                if (! $isTrigger($run) && ($run->isLive() || $latest->get($run->flow_id)?->id === $run->id) && $isGoal($flow)) {
                    $this->goal($run, $event, $eventId, $props, $at);

                    continue;
                }
                if ($run->status === FlowRun::WAITING && $run->waiting_for === $event) {
                    $this->wake($run, $event, $eventId, $props);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * La meta: cierra el run o, si ya había cerrado (0.76.0), cambia su motivo. `ended_at` pasa a ser el momento de la meta,
     * como en un run vivo: los resultados del mes la cuentan cuando ocurrió. El cierre de verdad queda en `context._ended`.
     *
     * @param  array<string, mixed>  $props
     */
    private function goal(FlowRun $run, string $event, string $eventId, array $props, CarbonImmutable $at): void
    {
        if ($run->exit_reason === 'goal_reached') {
            return;
        }
        $orderId = $props['order']['order_id'] ?? $props['order_id'] ?? null;
        $order = is_scalar($orderId) ? Order::query()->where('external_id', (string) $orderId)->orderByDesc('created_at')->first(['id', 'total_ws']) : null;
        $goal = array_filter([
            'event' => $event,
            'event_id' => $eventId,
            'order_id' => $order?->id,
            'revenue_ws' => $order !== null ? (string) $order->total_ws : null,
            'at' => $at->toIso8601String(),
        ], fn ($v) => $v !== null);
        $lock = Cache::lock(FlowEngine::lockKey($run->id), 30);
        $lock->block(10);
        try {
            $run->refresh();
            if ($run->isLive()) {
                $this->finish->handle($run, FlowRun::COMPLETED, 'goal_reached', ['_goal' => $goal], $event);
            } elseif (! in_array($run->exit_reason, [...self::NOT_MEASURED, 'goal_reached'], true)) {
                $ended = ['reason' => $run->exit_reason, 'at' => $run->ended_at?->toIso8601String()];
                $run->forceFill(['exit_reason' => 'goal_reached', 'ended_at' => $at, 'context' => ['_goal' => $goal, '_ended' => $ended] + (array) ($run->context ?? [])])->save();
            }
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, mixed> $props */
    private function wake(FlowRun $run, string $event, string $eventId, array $props): void
    {
        $nodeId = (string) $run->current_node_id;
        $attempt = $run->attemptFor($nodeId);
        $step = FlowRunStep::query()->where('run_id', $run->id)->where('node_id', $nodeId)->where('attempt', $attempt)->first();
        if (! Filters::matches((array) ($step?->details['filters'] ?? []), $props)) {
            return;
        }
        $lock = Cache::lock(FlowEngine::lockKey($run->id), 30);
        $lock->block(10);
        try {
            $run->refresh();
            if ($run->status !== FlowRun::WAITING || $run->waiting_for !== $event) {
                return;
            }
            $context = (array) ($run->context ?? []);
            $context['_woken'] = ['node' => $nodeId, 'attempt' => $attempt, 'event' => $event, 'event_id' => $eventId, 'props' => EventProps::of($event, $props)];
            $run->forceFill(['context' => $context, 'waiting_for' => null, 'status' => FlowRun::ACTIVE, 'next_run_at' => now()])->save();
        } finally {
            $lock->release();
        }
        AdvanceFlowRun::dispatch($run->workspace_id, $run->id);
    }
}
