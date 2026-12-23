<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Console;

use App\Analytics\Ch;
use App\Domain\Reviews\Actions\ProjectStoreReview;
use App\Domain\Reviews\Models\Review;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Console\WorkspaceOption;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Proyecta en `reviews` las reseñas nativas que llegaron con la importación
 * histórica antes de la 0.78.0 (desde entonces entran con la ingesta, con su
 * texto). Lee los eventos de ClickHouse, que no lo guardan; es idempotente.
 * Con `--pending` corre sola una vez por negocio: nadie tiene que acordarse al actualizar.
 */
final class ProjectStoreReviewsCommand extends Command
{
    protected $signature = 'igr:reviews:project-store {--workspace=* : ws_… (por defecto todos)}
        {--pending : Solo los negocios donde no se ha hecho; lo corre el programador después de actualizar}';

    protected $description = 'Proyecta las reseñas de WooCommerce importadas (review.submitted) en la tabla de reseñas';

    public function handle(ProjectStoreReview $projector, CurrentWorkspace $current): int
    {
        // El que falla se queda sin marcar y se intenta en la siguiente vuelta; los demás siguen (0.84.0).
        KeepGoing::each('reviews.project_store', WorkspaceOption::resolve((array) $this->option('workspace')), function (Workspace $workspace) use ($current, $projector): void {
            $done = 'igr:reviews:projected:'.$workspace->id;
            if ($this->option('pending') && Cache::has($done)) {
                return;
            }
            $count = $current->run($workspace, function () use ($workspace, $projector): int {
                $sites = Site::query()->get()->keyBy('ch_id');
                // Las que ya están siguen como están: rehacerlas devolvería a la vista las que se rechazaron aquí (0.78.0).
                $known = Review::query()->whereNotNull('external_review_id')->get(['site_id', 'external_review_id'])
                    ->mapWithKeys(fn (Review $r) => [$r->site_id.':'.$r->external_review_id => true]);
                $rows = Ch::forWorkspace($workspace)->select(
                    "SELECT site_id, contact_id, toString(occurred_at) AS at, event_id, toJSONString(properties) AS p FROM events
                     WHERE workspace_id = {workspace_id:UInt32} AND event IN ('review.submitted', 'review.updated') ORDER BY received_at, event_id",
                );
                $done = 0;
                foreach ($rows as $row) {
                    $site = $sites->get((int) $row['site_id']);
                    $props = json_decode((string) $row['p'], true);
                    if ($site === null || ! is_array($props) || $known->has($site->id.':'.($props['review_id'] ?? ''))) {
                        continue;
                    }
                    $envelope = ['occurred_at' => (string) $row['at'].'Z', 'properties' => $props];
                    $projector->handle($site, $envelope, ($row['contact_id'] ?? '') !== '' ? (string) $row['contact_id'] : null);
                    $done++;
                }

                return $done;
            });
            Cache::forever($done, true);
            $this->line(sprintf('%s: %d reseñas de la tienda proyectadas.', $workspace->name, $count));
        }, fn (Workspace $workspace): array => ['workspace' => $workspace->id]);

        return self::SUCCESS;
    }
}
