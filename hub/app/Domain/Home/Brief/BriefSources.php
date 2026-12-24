<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief;

use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Junta los puntos de todas las fuentes registradas (`BriefSource::TAG`): solo los que esa persona puede atender y una vez cada
 * clave. Si una fuente falla, se reporta y las demás siguen: el Inicio nunca se cae por un punto.
 */
final class BriefSources
{
    public function __construct(private readonly Container $app) {}

    /** @return list<BriefPoint> */
    public function points(Workspace $workspace, BriefContext $context): array
    {
        $out = [];
        /** @var iterable<BriefSource> $sources */
        $sources = $this->app->tagged(BriefSource::TAG);
        foreach ($sources as $source) {
            try {
                foreach ($source->points($workspace, $context) as $point) {
                    if ($point->ability === null || $context->role->can($point->ability)) {
                        $out[$point->key] ??= $point;
                    }
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return array_values($out);
    }
}
