<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Console;

use App\Domain\Commerce\Actions\RecomputePaidOrders;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Console\WorkspaceOption;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Devuelve la venta a los pedidos pagados que la perdieron al pasar a «Enviado», «Entregado» o un estado propio de la
 * tienda (0.75.0, `RecomputePaidOrders`), por tandas y sin mandar nada a Meta ni a Google.
 *
 * Con `--pending` (lo que corre el programador cada hora) solo toma los espacios de trabajo que aún no se revisaron y los
 * marca (`settings.paid_orders_recovered_at`): después de actualizar nadie tiene que correrlo. Sin `--pending` los revisa
 * otra vez; repetirlo no cambia nada.
 */
final class RecoverPaidOrdersCommand extends Command
{
    public const RECOVERED = 'paid_orders_recovered_at';

    protected $signature = 'igr:orders:recover-paid {--workspace=* : ws_…} {--batch=500 : Pedidos por tanda} {--pending : Solo los que aún no se revisaron}';

    protected $description = 'Vuelve a contar como venta los pedidos pagados que la perdieron al despacharse';

    public function handle(RecomputePaidOrders $recompute, CurrentWorkspace $current): int
    {
        $batch = max(50, min(5000, (int) $this->option('batch')));
        // El que falla se queda sin marcar y se intenta en la siguiente vuelta; los demás siguen (0.84.0).
        KeepGoing::each('orders.recover_paid', WorkspaceOption::resolve((array) $this->option('workspace')), function (Workspace $workspace) use ($recompute, $current, $batch): void {
            if ((bool) $this->option('pending') && $workspace->setting(self::RECOVERED) !== null) {
                return;
            }
            $done = $current->run($workspace, function () use ($recompute, $workspace, $batch): int {
                $paid = 0;
                foreach (Site::query()->get() as $site) {
                    $paid += $recompute->handle($workspace, $site, null, $batch)['paid'];
                }

                return $paid;
            });
            // Solo esta clave, sin pisar los demás ajustes que alguien guarde al mismo tiempo.
            DB::update("UPDATE workspaces SET settings = JSON_SET(COALESCE(settings, '{}'), '$.".self::RECOVERED."', ?) WHERE id = ?", [now()->toIso8601String(), $workspace->id]);
            if ($done > 0) {
                $this->line(__(':name: :count pedidos vuelven a contar como venta.', ['name' => (string) $workspace->name, 'count' => $done]));
            }
        }, fn (Workspace $workspace): array => ['workspace' => $workspace->id]);

        return self::SUCCESS;
    }
}
