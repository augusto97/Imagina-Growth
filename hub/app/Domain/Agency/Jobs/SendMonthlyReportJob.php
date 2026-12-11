<?php

declare(strict_types=1);

namespace App\Domain\Agency\Jobs;

use App\Domain\Agency\Reports\MonthlyReportReviews;
use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Genera el reporte mensual de un espacio de trabajo y lo envía (una vez por mes salvo `force`). */
final class SendMonthlyReportJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    /** El candado de «uno por cliente y mes» vence como la cola de «Enviar a todos»: un trabajo perdido no lo deja tomado. */
    public int $uniqueFor = MonthlyReportReviews::QUEUED_MINUTES * 60;

    public function __construct(public string $workspaceId, public string $month, public bool $force = false) {}

    public function uniqueId(): string
    {
        return $this->workspaceId.':'.$this->month;
    }

    public function handle(MonthlyReports $reports): void
    {
        $ws = Workspace::query()->find($this->workspaceId);
        if ($ws === null) {
            return;
        }
        $period = CarbonImmutable::createFromFormat('!Y-m-d', $this->month.'-01', (string) ($ws->timezone ?: 'America/Bogota'));
        if ($period === null) {
            return;
        }
        $report = $reports->generate($ws, $period, $this->force);
        $result = $reports->send($ws, $report, $this->force);
        // «Enviar a todos» de la agencia (0.29.0) muestra cómo terminó cada uno.
        MonthlyReportReviews::finished($ws->id, $this->month, $result['status']);
    }

    /** Corre sin el contexto del espacio de trabajo: solo marca la revisión, sin modelos con alcance. */
    public function failed(?Throwable $e = null): void
    {
        MonthlyReportReviews::finished($this->workspaceId, $this->month, 'error');
    }
}
