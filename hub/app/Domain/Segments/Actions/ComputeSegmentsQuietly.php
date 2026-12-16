<?php

declare(strict_types=1);

namespace App\Domain\Segments\Actions;

use App\Domain\Segments\Jobs\RecomputeSegmentJob;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Calcula los grupos sin avisar a las automatizaciones (0.32.0, K8): al instalar la biblioteca (un negocio nuevo) y al
 * terminar una importación (la historia de la tienda o un CSV de personas), así los grupos dicen cuántos son desde ya en
 * lugar de «Calculando…» hasta el recálculo de la noche. Encola `RecomputeSegmentJob` sin `segment.entered` ni
 * `segment.exited` (los que entraron por la importación no disparan flujos de golpe); el trabajo es único por grupo y
 * sale después de la transacción. Se apaga con `igr.segments.compute_after_setup` (en las pruebas, salvo las suyas).
 *
 * 0.61.0: `resume` vuelve a encolar el primer cálculo de los grupos que nunca se calcularon (un trabajo que se perdió o
 * falló, o una cola que no corría cuando se crearon); la lista y el detalle lo llaman al abrirse, así un grupo no se
 * queda en «Calculando…» para siempre. `now` los calcula aquí mismo (la demo, que no tiene quién atienda la cola).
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

    /**
     * Los grupos dinámicos que todavía no tienen su primer cálculo vuelven a la cola (el trabajo es único por grupo: si ya
     * está encolado o corriendo, no se repite). Devuelve cuántos quedaron pendientes.
     *
     * @param  Collection<int, Segment>  $segments  los que se van a mostrar (ya filtrados por el espacio de trabajo)
     */
    public function resume(string $workspaceId, Collection $segments): int
    {
        $pending = array_values($segments->filter(fn (Segment $s) => $s->isDynamic() && $s->definition !== null && $s->last_computed_at === null)
            ->map(fn (Segment $s) => (string) $s->id)->all());
        if ($pending !== []) {
            $this->forSegments($workspaceId, $pending);
        }

        return count($pending);
    }

    /**
     * Calcula aquí mismo, sin cola, todos los grupos dinámicos (sin avisar a las automatizaciones). Para la demo
     * (`igr:seed-demo`), que termina con los datos ya cargados y no tiene un proceso que atienda la cola: sin esto, sus
     * grupos se quedaban en «Calculando…». Un grupo que falla no detiene a los demás.
     *
     * @return array{computed: int, failed: int}
     */
    public function now(Workspace $workspace): array
    {
        $result = ['computed' => 0, 'failed' => 0];
        if (! self::enabled()) {
            return $result;
        }
        app(CurrentWorkspace::class)->run($workspace, function () use (&$result): void {
            $recompute = app(RecomputeSegment::class);
            $segments = Segment::query()->where('kind', Segment::KIND_DYNAMIC)->whereNotNull('definition')->get();
            foreach ($segments as $segment) {
                try {
                    $recompute->handle($segment, false);
                    $result['computed']++;
                } catch (Throwable $e) {
                    $result['failed']++;
                    Log::warning('No se pudo calcular un grupo de la demo.', ['segment' => $segment->publicId(), 'error' => $e->getMessage()]);
                }
            }
        });

        return $result;
    }
}
