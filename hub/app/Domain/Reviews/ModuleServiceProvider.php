<?php

declare(strict_types=1);

namespace App\Domain\Reviews;

use App\Domain\Intelligence\Ai\Features\Classifiers\AiReviewModerator;
use App\Domain\Reviews\Console\ProjectStoreReviewsCommand;
use App\Domain\Reviews\Console\ReviewSummariesCommand;
use App\Domain\Reviews\Console\SendReviewRequestsCommand;
use App\Domain\Reviews\Contracts\ReviewClassifier;
use App\Domain\Reviews\Listeners\ReviewEventsListener;
use App\Domain\Reviews\Support\ProductQa;
use App\Domain\Sites\Models\Site;
use App\Ingest\Events\EventIngested;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Reseñas, NPS y prueba social (modulos.md M15): solicitudes y encuestas por
 * pedido, formulario público, moderación, publicación en WooCommerce y los
 * endpoints públicos de los widgets.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Fase 4: moderación con IA (Claude Haiku) sumada a las heurísticas; sin IA, solo las heurísticas.
        $this->app->bind(ReviewClassifier::class, AiReviewModerator::class);
    }

    public function boot(): void
    {
        Event::listen(EventIngested::class, ReviewEventsListener::class);
        // Preguntas de la ficha (0.56.0): al pasar al plugin 0.1.19 el sitio recibe las listas ya publicadas.
        Site::updated(fn (Site $site) => ProductQa::pluginUpdated($site));

        if ($this->app->runningInConsole()) {
            $this->commands([SendReviewRequestsCommand::class, ProjectStoreReviewsCommand::class, ReviewSummariesCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:reviews:send')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            // Las reseñas que la tienda ya tenía antes de la 0.78.0: una vez por negocio, en la primera hora tras actualizar.
            $schedule->command('igr:reviews:project-store --pending')->hourlyAt(9)->withoutOverlapping()->onOneServer();
            // «Lo que dicen los clientes» (0.34.0, W10): cada lunes, solo los productos cuyas reseñas cambiaron.
            $schedule->command('igr:reviews:summaries')->weeklyOn(1, '04:23')->withoutOverlapping()->onOneServer();
        });
    }
}
