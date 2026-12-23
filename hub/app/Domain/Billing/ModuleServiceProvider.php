<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Billing\Console\BillingStatusCommand;
use App\Domain\Billing\Console\BillingUsageCommand;
use App\Domain\Billing\Console\PlansSyncCommand;
use App\Domain\Billing\Console\SubscriptionsCommand;
use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Http\EnsurePlatformAdmin;
use App\Domain\Billing\Invoices\FakePaymentLinkProvider;
use App\Domain\Billing\Invoices\ManualPaymentLinkProvider;
use App\Domain\Billing\Invoices\PaymentLinkProvider;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanEntitlements;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Monitor\TaskFailures;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Pennant\Feature;

/**
 * M21 Planes y facturación: `Entitlements` con planes y Pennant, uso del mes,
 * avisos, periodo de gracia, facturas y el panel interno de la plataforma
 * (/api/platform, solo superadmin).
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // El plan se guarda en memoria por petición o trabajo, nunca entre trabajos.
        $this->app->scoped(PlanResolver::class);
        $this->app->scoped(BillingGateways::class);
        $this->app->bind(Entitlements::class, PlanEntitlements::class);
        $this->app->bind(PaymentLinkProvider::class, fn () => match (config('igr-plans.invoices.payment_link_provider')) {
            'fake' => new FakePaymentLinkProvider,
            default => new ManualPaymentLinkProvider,
        });
    }

    public function boot(): void
    {
        foreach (PlanCatalog::modules() as $module) {
            Feature::define(PlanResolver::feature($module), fn (mixed $scope): bool => $scope instanceof Workspace
                && app(PlanResolver::class)->moduleAllowed($scope, $module));
        }

        if (! $this->app->routesAreCached()) {
            Route::prefix('api/platform')->middleware(['api', 'auth:sanctum', EnsurePlatformAdmin::class])
                ->group(base_path('routes/platform.php'));
        }

        if (! $this->app->runningInConsole()) {
            return;
        }
        $this->commands([PlansSyncCommand::class, BillingUsageCommand::class, BillingStatusCommand::class, SubscriptionsCommand::class]);
        // Las tareas que fallan vuelta tras vuelta: enteras (lo dice el programador) o en un negocio (`KeepGoing`), 0.84.0.
        Event::listen(ScheduledTaskFailed::class, [TaskFailures::class, 'failed']);
        Event::listen(ScheduledTaskFinished::class, [TaskFailures::class, 'finished']);
        Event::listen(CommandStarting::class, static fn (CommandStarting $event) => TaskFailures::begin((string) $event->command));
        Event::listen(CommandFinished::class, static fn (CommandFinished $event) => TaskFailures::settle((string) $event->command));
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Latido del programador: igr:doctor avisa si deja de renovarse (las tareas programadas no corren).
            $schedule->call(fn () => Cache::put(InstallationDoctor::SCHEDULER_HEARTBEAT, now()->getTimestamp(), 3600))
                ->everyMinute()->name('igr:scheduler-heartbeat');
            // R13: cada 5 minutos solo los espacios con actividad; cada hora, todos (y el cierre del mes anterior).
            $schedule->command('igr:billing:usage --changed')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:billing:usage')->hourlyAt(7)->withoutOverlapping()->onOneServer();
            $schedule->command('igr:billing:status')->hourlyAt(23)->withoutOverlapping()->onOneServer();
            // Los cobros en línea (0.74.0): lo que un aviso de Mercado Pago o PayPal no haya traído.
            $schedule->command('igr:billing:subscriptions')->hourlyAt(41)->withoutOverlapping()->onOneServer();
        });
    }
}
