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

    /**
     * El punto con esa clave, aunque la persona lo haya quitado de su lista, salga repetido o ya no esté entre los primeros de su fuente:
     * un aviso o un enlace siempre abre el suyo. Null si ya se arregló o si esa persona no puede atenderlo.
     */
    public function find(Workspace $workspace, BriefContext $context, string $key): ?BriefPoint
    {
        foreach ($this->points($workspace, $context) as $point) {
            if ($point->key === $key) {
                return $point;
            }
        }

        return $this->ask($workspace, $context, $key);
    }

    /**
     * De esas claves, las que ya no tienen punto: lo que decían se arregló.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public function gone(Workspace $workspace, BriefContext $context, array $keys): array
    {
        $here = $keys === [] ? [] : array_map(fn (BriefPoint $p) => $p->key, $this->points($workspace, $context));

        return array_values(array_filter(array_diff($keys, $here), fn (string $key) => $this->ask($workspace, $context, $key) === null));
    }

    /** Lo que solo sabe la fuente, porque ya no está entre sus primeros (`FindsBriefPoint`). */
    private function ask(Workspace $workspace, BriefContext $context, string $key): ?BriefPoint
    {
        foreach ($this->app->tagged(BriefSource::TAG) as $source) {
            $point = $source instanceof FindsBriefPoint ? $source->find($workspace, $context, $key) : null;
            if ($point !== null && ($point->ability === null || $context->role->can($point->ability))) {
                return $point;
            }
        }

        return null;
    }
}
