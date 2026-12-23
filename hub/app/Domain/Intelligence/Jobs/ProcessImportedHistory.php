<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Jobs;

use App\Analytics\Builders\KpiDailyBuilder;
use App\Domain\Commerce\Models\Order;
use App\Domain\Intelligence\Insights\InsightEngine;
use App\Domain\Intelligence\Predictions\Actions\RunPredictions;
use App\Domain\Intelligence\Predictions\Jobs\RunPredictionsJob;
use App\Domain\Intelligence\Predictions\Support\MlClient;
use App\Domain\Intelligence\Rfm\RfmCalculator;
use App\Domain\Measurement\Attribution\OrderAttributor;
use App\Domain\Measurement\Attribution\TouchQuery;
use App\Domain\Segments\Actions\ComputeSegmentsQuietly;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\IngestStream;
use App\Support\Pii\Pii;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Al terminar la importación histórica (docs/auditoria-2026-11.md F8): atribución de los pedidos, KPI diarios,
 * RFM, predicciones, hallazgos y grupos. Antes había que esperar al trabajo nocturno y el panel quedaba en cero el
 * primer día. Espera a que el stream de ingesta de ese espacio quede al día (hasta ~10 minutos).
 *
 * Predicciones (R12, 0.33.0): las que no necesitan el servicio `hub/ml` (fecha esperada, abandono por días sin comprar,
 * afinidad, siguiente producto, rango de precio, mejor hora e interacción) se calculan aquí, antes de los hallazgos y los
 * grupos que las usan; el valor futuro (BG/NBD y Gamma-Gamma) se entrena en su propia cola si el servicio está
 * configurado. `igr-predictions.compute_after_import` lo apaga.
 */
final class ProcessImportedHistory implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    public int $tries = 12;

    public int $uniqueFor = 3600;

    public function __construct(public string $workspaceIdValue)
    {
        $this->onQueue('analytics');
    }

    public function uniqueId(): string
    {
        return $this->workspaceIdValue;
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(IngestStream $stream, OrderAttributor $attributor, TouchQuery $touches, KpiDailyBuilder $kpi, RfmCalculator $rfm, InsightEngine $insights, RunPredictions $predictions, MlClient $ml): void
    {
        $workspace = Workspace::query()->findOrFail($this->workspaceIdValue);
        if ($this->attempts() < $this->tries && $this->backlog($stream, $workspace) > 0) {
            $this->release(60);

            return;
        }

        try {
            $useTracker = $touches->hasBrowserData($workspace);
        } catch (Throwable) {
            $useTracker = false;
        }
        Order::query()->whereNull('channel_last')->orderBy('id')->chunkById(500, function ($orders) use ($workspace, $attributor, $useTracker): void {
            foreach ($orders as $order) {
                $attributor->attribute($workspace, $order, [], $useTracker);
            }
        });

        // Los KPI diarios salen de las sesiones del tracker (las ventas, de `orders`): la importación no trae visitas,
        // así que basta con el último mes, que cubre todo lo que el tracker pudo medir desde que se conectó el sitio.
        $kpi->build($workspace, 35);
        $rfm->run($workspace);
        $this->predictions($workspace, $predictions, $ml);
        // Todo, también lo semanal (0.84.0): lo que se revisó al conectar el sitio salió sin pedidos.
        $insights->run($workspace, all: true);
        // K8 (0.32.0): los grupos con la historia importada, ya y sin disparar automatizaciones.
        app(ComputeSegmentsQuietly::class)->all($workspace);
    }

    /** R12: las predicciones básicas ya y el valor futuro en su cola; una falla no detiene los hallazgos ni los grupos. */
    private function predictions(Workspace $workspace, RunPredictions $predictions, MlClient $ml): void
    {
        if (! (bool) config('igr-predictions.compute_after_import', true)) {
            return;
        }
        try {
            $predictions->handle($workspace, false);
        } catch (Throwable $e) {
            Log::error('igr.predictions.after_import_failed', ['workspace' => $workspace->id, 'error' => Pii::error($e, 300)]);
        }
        if ($ml->configured()) {
            RunPredictionsJob::dispatch($workspace->id, true, ['lifetime']);
        }
    }

    /** Eventos sin procesar en el shard de este espacio de trabajo. */
    private function backlog(IngestStream $stream, Workspace $workspace): int
    {
        try {
            /** @var \Redis $redis */
            $redis = $stream->connection()->client();
            $key = $stream->key($stream->shardFor($workspace->ch_id));
            $group = (string) config('igr.ingest.consumer_group');
            $pending = $redis->xPending($key, $group);
            $lag = 0;
            foreach ((array) $redis->xInfo('GROUPS', $key) as $g) {
                if (is_array($g) && ($g['name'] ?? null) === $group) {
                    $lag = (int) ($g['lag'] ?? 0);
                }
            }

            return $lag + (is_array($pending) ? (int) ($pending[0] ?? 0) : 0);
        } catch (Throwable) {
            return 0;
        }
    }
}
