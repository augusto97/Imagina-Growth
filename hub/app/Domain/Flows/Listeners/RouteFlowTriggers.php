<?php

declare(strict_types=1);

namespace App\Domain\Flows\Listeners;

use App\Domain\Flows\Graph\Filters;
use App\Domain\Flows\Jobs\EnterFlowJob;
use App\Domain\Flows\Support\EventProps;
use App\Domain\Flows\Support\LiveRunHint;
use App\Domain\Flows\Support\RunSubject;
use App\Domain\Flows\Support\TriggerOrder;
use App\Domain\Flows\Triggers\FlowSignals;
use App\Domain\Flows\Triggers\TriggerIndex;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * TriggerRouter (hub/CLAUDE.md §7): por cada evento de un contacto mira el
 * índice de Redis; si algún flujo entra con ese evento (y pasan sus filtros)
 * encola la entrada, y si importa a runs vivos o recién terminados (meta o espera
 * por evento) los atiende. Nunca rompe la ingesta: los errores se reportan y se sigue.
 *
 * Contra las ráfagas (p. ej. `product.viewed` del abandono de navegación, 0.42.0): no encola si la persona ya tiene
 * un run vivo en ese flujo (`LiveRunHint`), y `EnterFlowJob` es único por flujo y contacto mientras espera en la cola. Con
 * una cita, un pedido, un envío o una suscripción, las dos cosas son por eso y no por la persona (0.84.0, `RunSubject`).
 *
 * Lo que la tienda manda más de tres días tarde no empieza nada (0.84.0, `EventIngested::lateBy`); sí detiene o despierta lo
 * que ya iba.
 */
final class RouteFlowTriggers
{
    private const PAYMENT_METHOD = 'order.payment_method.id';

    private const MAX_LATE_HOURS = 72;

    public function __construct(
        private readonly TriggerIndex $index,
        private readonly FlowSignals $signals,
        private readonly CurrentWorkspace $current,
    ) {}

    public function handle(EventIngested $event): void
    {
        // Los eventos de los propios flujos no disparan flujos (evita ciclos).
        if (str_starts_with($event->event, 'flow.') || $event->contactId === null || $event->contactId === '') {
            return;
        }
        $props = (array) ($event->envelope['properties'] ?? []);
        $this->stopOrderRuns($event, $props);
        // Borrar un pedido o restaurarlo no es algo que le pase a la persona (0.78.0): no empieza ni despierta nada.
        if ($event->event === 'order.status_changed' && in_array('trash', [$props['from'] ?? null, $props['to'] ?? null], true)) {
            return;
        }
        try {
            $lookup = $this->index->lookup($event->workspaceId, $event->event);
            if ($lookup['triggers'] === [] && ! $lookup['wake']) {
                return;
            }
            $clean = null;
            $site = $event->siteId !== '' ? $event->siteId : null;
            $subject = RunSubject::of($event->event, $props, $site);
            // Lo escribió un cliente al que atiende otro asistente (0.87.0): no empieza nada, pero lo que lo esperaba sí sigue.
            foreach (! $event->startsFlows || $event->lateBy(self::MAX_LATE_HOURS) ? [] : $lookup['triggers'] as $trigger) {
                // Ya va por ese flujo: EnterFlow lo negaría (nunca dos runs vivos); no se encola (0.42.0).
                if (LiveRunHint::has($event->workspaceId, (string) $trigger['flow'], $event->contactId, $subject)) {
                    continue;
                }
                if (Filters::matches((array) $trigger['filters'], $props) || $this->matchesCod((array) $trigger['filters'], $props, $event)) {
                    $clean ??= EventProps::of($event->event, $props);
                    EnterFlowJob::dispatch($event->workspaceId, $trigger['flow'], $event->contactId, $event->event, $event->eventId, $clean, $site);
                }
            }
            if ($lookup['wake']) {
                $workspace = Workspace::query()->find($event->workspaceId);
                if ($workspace !== null) {
                    $contactId = $event->contactId;
                    $at = is_string($event->envelope['occurred_at'] ?? null) ? CarbonImmutable::parse($event->envelope['occurred_at']) : null;
                    $this->current->run($workspace, fn () => $this->signals->onEvent($contactId, $event->event, $event->eventId, $props, $at, $site));
                }
            }
        } catch (Throwable $e) {
            report($e);
            Log::warning('igr.flows.router_failed', ['event' => $event->event, 'workspace' => $event->workspaceId]);
        }
    }

    /**
     * «Contraentrega» en el disparador son todos los métodos que el dueño marcó así en los ajustes de pedidos del sitio, no
     * solo el `cod` de WooCommerce (0.78.0): muchos la cobran con la transportadora y «Confirmar contraentrega» no entraba.
     *
     * @param  array<mixed>  $filters
     * @param  array<mixed>  $props
     */
    private function matchesCod(array $filters, array $props, EventIngested $event): bool
    {
        $method = data_get($props, self::PAYMENT_METHOD);
        $asksCod = array_filter($filters, fn ($f): bool => is_array($f) && ($f['prop'] ?? null) === self::PAYMENT_METHOD
            && in_array($f['operator'] ?? null, ['eq', 'in'], true) && in_array('cod', (array) ($f['value'] ?? []), true));
        if ($asksCod === [] || ! is_string($method) || $method === '' || $method === 'cod') {
            return false;
        }
        $site = Site::withoutWorkspaceScope()->where('workspace_id', $event->workspaceId)->find($event->siteId);
        if (! in_array($method, (array) ($site?->effectiveSettings()['cod_gateways'] ?? []), true)) {
            return false;
        }
        data_set($props, self::PAYMENT_METHOD, 'cod');

        return Filters::matches($filters, $props);
    }

    /**
     * El pedido se canceló, se reembolsó o se borró: terminan sus automatizaciones en curso, antes de que empiece otra (0.78.0).
     *
     * @param  array<string, mixed>  $props
     */
    private function stopOrderRuns(EventIngested $event, array $props): void
    {
        $workspace = in_array($event->event, ['order.cancelled', 'order.refunded', 'order.status_changed'], true) ? Workspace::query()->find($event->workspaceId) : null;
        if ($workspace === null) {
            return;
        }
        try {
            $this->current->run($workspace, fn () => TriggerOrder::stopRuns((string) $event->contactId, $event->event, $props));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
