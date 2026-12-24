<?php

declare(strict_types=1);

namespace App\Domain\Home\Console;

use App\Domain\Home\Jobs\SendDailySummaryJob;
use App\Domain\Home\Morning\DailySummary;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * El resumen de cada mañana (0.15.0, `DailySummary`). Corre cada hora y encola un trabajo por cada negocio activo donde es de mañana: cada
 * persona lo recibe a la hora que eligió en «Mis avisos», una vez al día.
 */
final class DailySummaryCommand extends Command
{
    protected $signature = 'igr:home:daily-summary {--now= : fecha y hora ISO para pruebas}';

    protected $description = 'Envía a dueños y administradores el resumen de la mañana: cómo fue ayer y los puntos de «Para hoy» (según «Mis avisos»).';

    public function handle(): int
    {
        $given = is_string($this->option('now')) ? $this->option('now') : null;
        $now = $given !== null ? CarbonImmutable::parse($given) : CarbonImmutable::now();
        $morning = Workspace::query()->where('status', 'active')->orderBy('ch_id')->get(['id', 'timezone'])->filter(fn (Workspace $workspace) => DailySummary::open($workspace, $now));
        foreach ($morning as $workspace) {
            SendDailySummaryJob::dispatch($workspace->id, $given);
        }
        $this->info(trans_choice('{0} En ningún negocio es de mañana.|{1} Un negocio por revisar.|[2,*] :count negocios por revisar.', $morning->count()));

        return self::SUCCESS;
    }
}
