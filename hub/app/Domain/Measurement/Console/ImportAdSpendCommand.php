<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Console;

use App\Domain\Measurement\AdSpend\ImportAdSpend;
use App\Domain\Measurement\AdSpend\SpendHistory;
use App\Domain\Measurement\Models\AdDestination;
use App\Support\Console\WorkspaceOption;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Importación diaria del gasto en anuncios (modulos.md M06). Reimporta los últimos días porque las plataformas ajustan
 * cifras y, si hubo noches que fallaron, pide desde el último día completo (0.75.0). Las cuentas sin su historia la
 * encolan aquí; `--pending` (cada hora) hace solo eso con las que nunca la pidieron, así al actualizar se rellenan una vez.
 */
final class ImportAdSpendCommand extends Command
{
    protected $signature = 'igr:ad-spend:import {--days=3 : Días hacia atrás} {--workspace=* : ws_…} {--pending : Solo pedir la historia de las cuentas que no la tienen}';

    protected $description = 'Importa el gasto diario de Meta, Google Ads y TikTok';

    public function handle(ImportAdSpend $import, SpendHistory $history, CurrentWorkspace $current): int
    {
        $workspaces = WorkspaceOption::resolve((array) $this->option('workspace'));
        $to = CarbonImmutable::yesterday();
        $from = $to->subDays(max(1, (int) $this->option('days')) - 1);
        $pending = (bool) $this->option('pending');
        $failed = 0;

        foreach ($workspaces as $workspace) {
            $current->run($workspace, function () use ($import, $history, $from, $to, $pending, $workspace, &$failed): void {
                foreach (AdDestination::query()->where('status', 'active')->get() as $destination) {
                    if (! $import->supports($destination)) {
                        continue;
                    }
                    if ($pending) {
                        $history->start($destination);

                        continue;
                    }
                    try {
                        $rows = $history->import($destination, SpendHistory::resumeFrom($destination, $from, $to), $to);
                        $history->start($destination, again: true);
                        $this->line(sprintf('%s · %s: %d filas.', $workspace->name, $destination->platform->label(), $rows));
                    } catch (Throwable $e) {
                        $failed++;
                        $this->error(sprintf('%s · %s: %s', $workspace->name, $destination->platform->label(), Pii::scrub($e->getMessage())));
                    }
                }
            });
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
