<?php

declare(strict_types=1);

namespace App\Domain\Segments\Actions;

use App\Domain\Segments\Jobs\RecomputeSegmentJob;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Calcula los grupos sin avisar a las automatizaciones (0.32.0, K8): al instalar la biblioteca (un negocio nuevo) y al
 * terminar una importación (la historia de la tienda o un CSV de personas), así los grupos dicen cuántos son desde ya en
 * lugar de «Calculando…» hasta el recálculo de la noche. Encola `RecomputeSegmentJob` sin `segment.entered` ni
 * `segment.exited` (los que entraron por la importación no disparan flujos de golpe); el trabajo es único por grupo y
 * sale después de la transacción. Se apaga con `igr.segments.compute_after_setup` (en las pruebas, salvo las suyas).
 */
final class ComputeSegmentsQuietly
{
    public static function enabled(): bool
    {
        return (bool) config('igr.segments.compute_after_setup', true);
    }

    /** @param list<string> $segmentIds IDs internos */
    public function forSegments(string $workspaceId, array $segmentIds): int
    {
        if (! self::enabled()) {
            return 0;
        }
        foreach ($segmentIds as $id) {
            RecomputeSegmentJob::dispatch($workspaceId, $id, false)->afterCommit();
        }

        return count($segmentIds);
    }

    /** Todos los grupos dinámicos del espacio de trabajo. */
    public function all(Workspace $workspace): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $ids = app(CurrentWorkspace::class)->run($workspace, fn () => Segment::query()->where('kind', Segment::KIND_DYNAMIC)
            ->whereNotNull('definition')->pluck('id')->map(fn ($id) => (string) $id)->all());

        return $this->forSegments($workspace->id, array_values($ids));
    }
}
