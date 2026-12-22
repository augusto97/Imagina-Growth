<?php

declare(strict_types=1);

namespace App\Domain\Agency\Console;

use App\Domain\Agency\Jobs\SendMonthlyReportJob;
use App\Domain\Agency\Reports\MonthlyReportReviews;
use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\WorkspaceOption;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Reporte mensual con marca (M22): desde las 08:00 del día 1 de cada espacio de
 * trabajo (en su zona horaria) se genera el del mes anterior y se envía a los
 * dueños; si ese día no salió, se intenta cada hora hasta el día 3 (0.76.0).
 * Con --month=AAAA-MM se genera ese mes; con --force se regenera y reenvía. Un
 * mes sin terminar queda como borrador: el comando no lo manda.
 */
final class MonthlyReportsCommand extends Command
{
    protected $signature = 'igr:agency:monthly-reports {--workspace=*} {--due : Solo a los que les toca (del día 1 al 3, desde las 08:00 locales, si no ha salido)} {--month= : AAAA-MM} {--force} {--sync : Sin cola}';

    protected $description = 'Genera y envía el reporte mensual con marca';

    public static function isDue(string $timezone, ?CarbonImmutable $now = null): bool
    {
        $local = ($now ?? CarbonImmutable::now())->setTimezone($timezone !== '' ? $timezone : 'America/Bogota');

        return $local->day <= 3 && $local->hour >= 8;
    }

    /** Ya se intentó (salió o no había a quién mandarlo) o el negocio se creó después de ese mes: no hay nada que contar. */
    private static function settled(Workspace $workspace, CarbonImmutable $period): bool
    {
        $report = MonthlyReportReviews::report($workspace, $period);

        return ($report !== null && $report->recipients !== null && MonthlyReports::dataUntil($report, $workspace) === null)
            || $workspace->created_at?->gte($period->addMonth()) === true;
    }

    public function handle(): int
    {
        $value = $this->option('workspace');
        $month = $this->option('month');
        foreach (WorkspaceOption::resolve(is_array($value) && $value !== [] ? $value : null) as $ws) {
            if ($ws->status !== 'active') {
                continue;
            }
            if ($this->option('due') && ! self::isDue((string) $ws->timezone)) {
                continue;
            }
            $period = is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) === 1
                ? CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01', (string) ($ws->timezone ?: 'America/Bogota')) ?: MonthlyReports::lastMonth($ws)
                : MonthlyReports::lastMonth($ws);
            if ($this->option('due') && ! $this->option('force') && self::settled($ws, $period)) {
                continue;
            }
            $job = new SendMonthlyReportJob($ws->id, $period->format('Y-m'), (bool) $this->option('force'));
            $this->option('sync') ? dispatch_sync($job) : dispatch($job);
            $this->line(sprintf('%s: %s', $ws->name, $period->format('Y-m')));
        }

        return self::SUCCESS;
    }
}
