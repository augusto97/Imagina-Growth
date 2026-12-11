<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Console;

use App\Domain\Reviews\Actions\RefreshProductReviewSummaries;
use App\Domain\Reviews\Jobs\RefreshProductReviewSummariesJob;
use App\Domain\Reviews\Models\Review;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\WorkspaceOption;
use Illuminate\Console\Command;

/**
 * `igr:reviews:summaries` (0.34.0, W10): renueva «Lo que dicen los clientes» de los espacios de trabajo con reseñas de
 * productos publicadas. Por defecto encola un trabajo por espacio de trabajo en `ai`; con `--sync` lo hace aquí.
 * El programador lo corre cada lunes.
 */
final class ReviewSummariesCommand extends Command
{
    protected $signature = 'igr:reviews:summaries {--workspace=* : Solo estos espacios de trabajo} {--sync : Sin cola}';

    protected $description = 'Resumen con IA de las reseñas de cada producto para la ficha';

    public function handle(RefreshProductReviewSummaries $refresh): int
    {
        $only = WorkspaceOption::resolve((array) $this->option('workspace'), false)->modelKeys();
        $ids = Review::withoutWorkspaceScope()->where('status', 'published')->whereNotNull('external_product_id')
            ->when($only !== [], fn ($q) => $q->whereIn('workspace_id', $only))
            ->distinct()->pluck('workspace_id');
        foreach ($ids as $id) {
            if ($this->option('sync')) {
                $workspace = Workspace::query()->find((string) $id);
                if ($workspace !== null) {
                    $out = $refresh->handle($workspace);
                    $this->line($workspace->publicId().': '.$out['written'].' escritos, '.$out['removed'].' borrados'.($out['pending'] > 0 ? ', '.$out['pending'].' para la próxima vuelta' : '').($out['skipped'] !== null ? ' ('.$out['skipped'].')' : ''));
                }
            } else {
                RefreshProductReviewSummariesJob::dispatch((string) $id);
            }
        }

        return self::SUCCESS;
    }
}
