<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Console;

use App\Domain\Commerce\Actions\FillMissingRates;
use App\Domain\Commerce\Jobs\ChangeCurrency;
use App\Domain\Commerce\Support\CurrencyChange;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Console\WorkspaceOption;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Completa los pedidos y carritos en otra moneda que quedaron en cero por falta de tasa (0.75.0, `FillMissingRates`).
 * Corre cada noche después de `igr:fx:update`: la primera noche arregla los viejos y, desde ahí, los que esperaban una
 * tasa (también la que el superadmin fija a mano desde una fecha anterior).
 */
final class FillMissingRatesCommand extends Command
{
    protected $signature = 'igr:fx:fill-missing {--workspace=* : ws_…} {--batch=500 : Pedidos por tanda}';

    protected $description = 'Convierte a la moneda del negocio los pedidos y carritos que quedaron sin tasa de cambio';

    public function handle(FillMissingRates $fill, CurrentWorkspace $current): int
    {
        $batch = max(50, min(5000, (int) $this->option('batch')));
        // Un negocio con un dato dañado no deja sin tasas a los demás (0.84.0).
        KeepGoing::each('fx.fill_missing', WorkspaceOption::resolve((array) $this->option('workspace')), function (Workspace $workspace) use ($fill, $current, $batch): void {
            // Un cambio de moneda que se cortó (0.76.0): lo termina su propio trabajo, que ya completa lo que falte.
            if (CurrencyChange::running($workspace)) {
                ChangeCurrency::dispatch($workspace->id);

                return;
            }
            $done = $current->run($workspace, fn () => $fill->handle($workspace, $batch));
            if (array_sum($done) > 0) {
                $this->line(__(':name: :orders pedidos y :carts carritos convertidos; :missing pedidos siguen sin tasa.', ['name' => (string) $workspace->name] + $done));
            }
        }, fn (Workspace $workspace): array => ['workspace' => $workspace->id]);

        return self::SUCCESS;
    }
}
