<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Payments\Console\CheckPaymentLinksCommand;
use App\Domain\Payments\Watches\PaymentLinkUnpaid;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Cobros sin WooCommerce (0.51.0, modulos.md M11 y M18): las cuentas de Mercado Pago y Wompi del negocio, los enlaces de
 * pago o anticipo desde el chat y el lead, los avisos de pago y la revisión de los enlaces pendientes cada 10 minutos.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PaymentLinkUnpaid::class], WatchedMoment::TAG); // «Cuando algo no pasa» (0.93.0)
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CheckPaymentLinksCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:payments:check')->everyTenMinutes()->withoutOverlapping()->onOneServer();
        });
    }
}
