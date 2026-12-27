<?php

declare(strict_types=1);

namespace App\Domain\Agency;

use App\Domain\Agency\Console\AgencyAlertsCommand;
use App\Domain\Agency\Console\AgencyChargesCommand;
use App\Domain\Agency\Console\MonthlyReportsCommand;
use App\Domain\Agency\Console\ResumeRolloutsCommand;
use App\Domain\Agency\Domains\DnsResolver;
use App\Domain\Agency\Domains\SystemDnsResolver;
use App\Domain\Agency\Rollout\RolloutFollow;
use App\Domain\Agency\Support\AgencyBranding;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Workspaces\Contracts\Branding;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * M22 Capa de agencia: panel de clientes, plantillas maestras, reporte mensual
 * con marca, marca blanca (marca de la cuenta y dominios propios), el aviso de lo que se les
 * cae a los clientes (0.87.0) y llevarles una mejora a todos (0.94.0).
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // La marca sale de account_branding de la cuenta del espacio de trabajo (reemplaza DefaultBranding).
        $this->app->scoped(Branding::class, AgencyBranding::class);
        $this->app->bindIf(DnsResolver::class, SystemDnsResolver::class);
    }

    public function boot(): void
    {
        // Una mejora de la agencia que esperaba a Meta se publica cuando responde (0.94.0).
        WaTemplate::updated(RolloutFollow::metaAnswered(...));
        if (! $this->app->runningInConsole()) {
            return;
        }
        $this->commands([MonthlyReportsCommand::class, AgencyAlertsCommand::class, ResumeRolloutsCommand::class, AgencyChargesCommand::class]);
        // «Hoy te toca cobrarle a…» (0.94.0): a los dueños de la agencia, desde las 8 de la mañana.
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('igr:agency:charges')->hourlyAt(6)->withoutOverlapping()->onOneServer());
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:agency:monthly-reports --due')->hourlyAt(17)->withoutOverlapping()->onOneServer();
            // Lo que se le cayó a un cliente, junto con lo de los demás, y cuando vuelve (0.87.0).
            $schedule->command('igr:agency:alerts')->everyMinute()->withoutOverlapping()->onOneServer();
            // Las mejoras que la agencia llevó a sus clientes: lo que se quedó a la mitad y lo que espera a Meta (0.94.0).
            $schedule->command('igr:agency:rollouts')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        });
    }
}
