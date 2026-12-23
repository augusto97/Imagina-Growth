<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Jobs;

use App\Analytics\Builders\KpiDailyBuilder;
use App\Domain\Intelligence\Insights\InsightEngine;
use App\Domain\Intelligence\Rfm\RfmCalculator;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\Pii;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Trabajo nocturno de un espacio de trabajo (hub/CLAUDE.md §15): KPI diarios
 * de los últimos 3 días, RFM y hallazgos. Se encola escalonado por espacio de
 * trabajo en la cola `analytics`.
 *
 * Cada paso corre aunque otro falle (0.84.0, R16): el RFM y casi todas las
 * recomendaciones no necesitan ClickHouse. Lo que no salió se repite solo eso,
 * a los 10, 30 y 90 minutos; de las recomendaciones, solo los detectores que
 * fallaron. Agotados los reintentos queda como trabajo fallido.
 */
final class RunNightlyIntelligence implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** En este orden: los hallazgos leen el RFM y las visitas del día. */
    public const STEPS = ['kpi', 'rfm', 'insights'];

    /** Minutos de espera antes de cada reintento de lo que falló. */
    public const RETRY_MINUTES = [10, 30, 90];

    public int $timeout = 1800;

    /** @var list<string> lo que falta por correr (con valor de fábrica: un trabajo encolado antes de actualizar no lo trae) */
    public array $steps = self::STEPS;

    public int $round = 1;

    /** @var list<string>|null solo esos detectores (los que fallaron); null, los de la noche */
    public ?array $detectors = null;

    /**
     * @param  list<string>  $steps
     * @param  list<string>|null  $detectors
     */
    public function __construct(public string $workspaceIdValue, array $steps = self::STEPS, int $round = 1, ?array $detectors = null)
    {
        $this->steps = $steps;
        $this->round = $round;
        $this->detectors = $detectors;
        $this->onQueue('analytics');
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

    public function handle(KpiDailyBuilder $kpi, RfmCalculator $rfm, InsightEngine $insights): void
    {
        $workspace = Workspace::query()->findOrFail($this->workspaceIdValue);
        $detectors = null;
        $run = [
            'kpi' => fn () => $kpi->build($workspace, 3),
            'rfm' => fn () => $rfm->run($workspace),
            'insights' => function () use ($insights, $workspace, &$detectors): void {
                $insights->run($workspace, only: $this->detectors);
                $detectors = InsightEngine::failed($workspace, $this->detectors);
                if ($detectors !== []) {
                    throw new RuntimeException('Detectores sin revisar: '.implode(', ', $detectors));
                }
            },
        ];
        $failed = [];
        $error = null;
        foreach (self::STEPS as $step) {
            if (! in_array($step, $this->steps, true)) {
                continue;
            }
            try {
                $run[$step]();
            } catch (Throwable $e) {
                Log::error('igr.nightly.step_failed', ['workspace' => $workspace->id, 'step' => $step, 'round' => $this->round, 'error' => Pii::error($e, 300)]);
                $failed[] = $step;
                $error = $e;
            }
        }
        if ($error === null) {
            return;
        }
        $wait = self::RETRY_MINUTES[$this->round - 1] ?? null;
        if ($wait === null) {
            throw $error;
        }
        // Si el motor entero falló (no un detector), se repiten los mismos.
        self::dispatch($workspace->id, $failed, $this->round + 1, in_array('insights', $failed, true) ? ($detectors ?: $this->detectors) : null)
            ->delay(now()->addMinutes($wait));
    }
}
