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
use App\Domain\Flows\Support\PurchaseSinceTrigger;
use App\Domain\Flows\Support\RunSubject;
use App\Domain\Flows\Support\TriggerQuote;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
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
 * - **Cada cosa, el suyo (0.84.0, `RunSubject`):** con dos citas, dos pedidos o dos envíos a la vez hay un run por cada uno.
 *   Si el evento es de una de esas cosas, o una respuesta a su mensaje, solo le toca a ese run; y una compra que no es de
 *   ninguno cuenta una sola vez, en el último.
 */
final class FlowSignals
{
    /** Cierres que no se miden después: no pasó el filtro de entrada (no la recorrió), se unió con otro perfil que ya la recorría o siguió en otro. */
    private const NOT_MEASURED = ['filter', 'merged', TriggerQuote::REPLACED];

    public function __construct(private readonly FinishRun $finish, private readonly CurrentWorkspace $current) {}

    /**
     * @param  array<string, mixed>  $props
     * @param  CarbonImmutable|null  $at  cuándo pasó (el sitio manda por lotes: lo de antes de entrar no es una meta de después)
     * @param  string|null  $site  la tienda del evento
     */
    public function onEvent(string $contactId, string $event, string $eventId, array $props, ?CarbonImmutable $at = null, ?string $site = null): void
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
        // El evento que hizo entrar al run no es su meta (p. ej. «Venta cruzada»: entra y sale con order.paid) ni lo despierta.
        $runs = $runs->reject(fn (FlowRun $run): bool => (($run->context ?? [])['event_id'] ?? null) === $eventId);
        $flows = Flow::query()->whereKey($runs->pluck('flow_id')->unique()->all())->get()->keyBy('id');
        $sender = $runs->contains(fn (FlowRun $run): bool => RunSubject::ofRun($run) !== null) ? self::sender($event, $props) : null;
        foreach ($runs->groupBy('flow_id') as $flowId => $all) {
            $flow = $flows->get($flowId);
            if (! $flow instanceof Flow) {
                continue;
            }
            $mine = self::concerned($all, $event, $props, $site, $sender);
            $goal = $flow->goalEvent() === $event && Filters::matches((array) ($flow->goal['filters'] ?? []), $props)
                ? $mine->last(fn (FlowRun $run): bool => $run->isLive()) ?? $mine->last() : null;
            $waiting = $mine->filter(fn (FlowRun $run): bool => $run->id !== $goal?->id && $run->status === FlowRun::WAITING && $run->waiting_for === $event);
            // Una respuesta que no se sabe a qué mensaje es despierta el último recorrido, no todos.
            if (str_starts_with($event, 'message.') && ($sender['flow'] ?? null) !== $flow->id) {
                $waiting = $waiting->take(-1);
            }
            try {
                if ($goal !== null) {
                    $this->goal($goal, $event, $eventId, $props, $at, $site);
                }
                foreach ($waiting as $run) {
                    $this->wake($run, $event, $eventId, $props);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * De los runs de una automatización, a cuáles les toca este evento (0.84.0). Los que son por persona (una visita, un lead,
     * un grupo) siguen igual: les toca todo lo que haga la persona.
     *
     * @param  Collection<int, FlowRun>  $runs
     * @param  array<string, mixed>  $props
     * @param  array{run: string, flow: string}|null  $sender
     * @return Collection<int, FlowRun>
     */
    private static function concerned(Collection $runs, string $event, array $props, ?string $site, ?array $sender): Collection
    {
        $exact = $runs->filter(fn (FlowRun $run): bool => RunSubject::ofRun($run)?->isIn($props, $site) === true);
        if ($exact->isNotEmpty()) {
            return $exact->values();
        }

        return $runs->filter(fn (FlowRun $run): bool => RunSubject::ofRun($run) === null
            || (($sender === null || $sender['flow'] !== $run->flow_id || $sender['run'] === $run->id) && ! RunSubject::belongsToAnother($run, $event, $props, $site)))->values();
    }

    /**
     * El run que mandó el mensaje de un evento `message.*` (la respuesta, el clic), si lo mandó una automatización.
     *
     * @param  array<string, mixed>  $props
     * @return array{run: string, flow: string}|null
     */
    private static function sender(string $event, array $props): ?array
    {
        if (! str_starts_with($event, 'message.') || ($props['source_type'] ?? null) !== 'flow' || ! is_string($props['message_id'] ?? null)) {
            return null;
        }
        $message = Message::findByPublicId($props['message_id']);
        $run = $message !== null ? PurchaseSinceTrigger::runId($message) : null;

        return $run !== null && $message?->flow_id !== null ? ['run' => $run, 'flow' => $message->flow_id] : null;
    }

    /**
     * La meta: cierra el run o, si ya había cerrado (0.76.0), cambia su motivo. `ended_at` pasa a ser el momento de la meta,
     * como en un run vivo: los resultados del mes la cuentan cuando ocurrió. El cierre de verdad queda en `context._ended`.
     *
     * @param  array<string, mixed>  $props
     */
    public function goal(FlowRun $run, string $event, string $eventId, array $props, CarbonImmutable $at, ?string $site): void
    {
        if ($run->exit_reason === 'goal_reached') {
            return;
        }
        $orderId = $props['order']['order_id'] ?? $props['order_id'] ?? null;
        // El número de un pedido es de su tienda: con dos conectadas puede repetirse (0.84.0).
        $order = is_scalar($orderId) ? Order::query()->when($site !== null, fn ($q) => $q->where('site_id', $site))->where('external_id', (string) $orderId)
            ->orderByDesc('created_at')->first(['id', 'total_ws']) : null;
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
