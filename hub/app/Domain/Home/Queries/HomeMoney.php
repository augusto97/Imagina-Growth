<?php

declare(strict_types=1);

namespace App\Domain\Home\Queries;

use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyPotential;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El dinero generado del mes, si es bajo y lo que más podría traer (0.89.0): lo comparten la tarjeta del dinero y «Para hoy», que así
 * sugieren la misma estrategia. Los estados se leen una vez por petición (la memoria del `StrategyContext`) y el dinero va en caché.
 */
final class HomeMoney
{
    /** Por debajo de esta parte de las ventas, el dinero generado se considera bajo y se muestra el potencial. */
    public const LOW_SHARE_PCT = 2.0;

    public function __construct(private readonly MoneyGenerated $money, private readonly StrategyCatalog $catalog, private readonly StrategyPotential $potential) {}

    /** @return array<string, mixed> `MoneyGenerated::forWorkspace` del mes en curso */
    public function month(Workspace $workspace): array
    {
        [$from, $to] = MoneyGenerated::month($workspace);

        return MetricQueryRunner::remember($workspace, 'home:money:'.$from->toDateString(), fn () => $this->money->forWorkspace($workspace, $from, $to));
    }

    public function low(Workspace $workspace, StrategyContext $ctx): bool
    {
        return $ctx->remember('home.money.low', function () use ($workspace): bool {
            $month = $this->month($workspace);

            return (float) $month['total'] <= 0 || $month['share_pct'] < self::LOW_SHARE_PCT;
        });
    }

    /**
     * La estrategia sin prender con más en juego (por el dinero que recuperaría, lo que hay en juego y los casos).
     *
     * @return array<string, mixed>|null
     */
    public function topPotential(Workspace $workspace, StrategyContext $ctx): ?array
    {
        return $ctx->remember('home.potential.top', function () use ($workspace, $ctx): ?array {
            $potentials = $this->potential->forWorkspace($workspace);
            $best = null;
            $bestScore = null;
            foreach (StrategyRegistry::all() as $definition) {
                $p = $definition->potential !== null ? ($potentials[$definition->potential] ?? null) : null;
                if ($p === null || ! $ctx->serves($definition)) {
                    continue;
                }
                $status = $this->catalog->evaluate($definition, $ctx)['status'];
                if (! in_array($status, ['available', 'needs_setup', 'paused'], true)) {
                    continue;
                }
                $score = [(float) ($p['estimated'] ?? 0), (float) ($p['value'] ?? 0), (int) $p['count']];
                if ($bestScore === null || $score > $bestScore) {
                    $bestScore = $score;
                    $best = ['strategy' => $definition->key, 'name' => $this->catalog->texts($definition->key, $ctx)['name'], 'status' => $status] + $p;
                }
            }

            return $best;
        });
    }
}
