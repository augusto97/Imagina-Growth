<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Queries;

use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Lo que vendió cada recomendación atendida (0.33.0, revisión de módulos R11): las ventas de los flujos y las campañas
 * que creó o prendió su acción (`recommended_action.done.refs`, que deja RunInsightAction), desde que se atendió. El
 * dinero sale **solo** de `MoneyGenerated::forSources` (la regla de las ventas de campañas y automatizaciones de M6:
 * pagadas, sin canceladas ni devueltas, sin afiliado ni referido). Una acción que no deja flujos ni campañas (un enlace,
 * un grupo, el límite de mensajes) no se mide en ventas: no sale en la lista y la SPA lo dice.
 */
final class ActionedSales
{
    public function __construct(private readonly MoneyGenerated $money) {}

    /**
     * @param  iterable<Insight>  $insights
     * @return array<string, array{revenue: string, orders: int, since: string}> por ID público del hallazgo
     */
    public function forInsights(Workspace $workspace, iterable $insights): array
    {
        $measured = [];
        foreach ($insights as $insight) {
            $done = self::done($insight);
            if ($done !== null) {
                $measured[$insight->publicId()] = $done;
            }
        }
        if ($measured === []) {
            return [];
        }
        $key = 'insights:actioned:'.md5((string) json_encode(array_map(fn (array $d) => [$d['since']->toIso8601String(), $d['refs']], $measured)));

        return MetricQueryRunner::remember($workspace, $key, function () use ($workspace, $measured): array {
            $out = [];
            foreach ($measured as $id => $done) {
                $sum = ['revenue' => '0.00', 'orders' => 0];
                foreach (['flows', 'campaigns'] as $module) {
                    foreach ($this->money->forSources($workspace, $module, $done['refs'][$module], $done['since']) as $row) {
                        $sum = ['revenue' => Decimal::add($sum['revenue'], $row['revenue']), 'orders' => $sum['orders'] + $row['orders']];
                    }
                }
                $out[$id] = $sum + ['since' => $done['since']->toIso8601String()];
            }

            return $out;
        });
    }

    /**
     * El total de varias atendidas sin contar dos veces un flujo o una campaña (dos recomendaciones que prendieron la
     * misma estrategia): cada fuente desde la primera vez que una recomendación la dejó funcionando.
     *
     * @param  iterable<Insight>  $insights
     * @return array{revenue: string, orders: int, measured: int}
     */
    public function total(Workspace $workspace, iterable $insights): array
    {
        $first = ['flows' => [], 'campaigns' => []];
        $count = 0;
        foreach ($insights as $insight) {
            $done = self::done($insight);
            if ($done === null) {
                continue;
            }
            $count++;
            foreach (['flows', 'campaigns'] as $module) {
                foreach ($done['refs'][$module] as $id) {
                    $current = $first[$module][$id] ?? null;
                    $first[$module][$id] = $current === null || $done['since']->lessThan($current) ? $done['since'] : $current;
                }
            }
        }
        if ($count === 0) {
            return ['revenue' => '0.00', 'orders' => 0, 'measured' => 0];
        }
        $key = 'insights:actioned-total:'.md5((string) json_encode(array_map(fn (array $ids) => array_map(fn (CarbonImmutable $d) => $d->toIso8601String(), $ids), $first)));
        $sum = MetricQueryRunner::remember($workspace, $key, function () use ($workspace, $first): array {
            $sum = ['revenue' => '0.00', 'orders' => 0];
            foreach ($first as $module => $sources) {
                foreach ($sources as $id => $since) {
                    foreach ($this->money->forSources($workspace, $module, [(string) $id], $since) as $row) {
                        $sum = ['revenue' => Decimal::add($sum['revenue'], $row['revenue']), 'orders' => $sum['orders'] + $row['orders']];
                    }
                }
            }

            return $sum;
        });

        return $sum + ['measured' => $count];
    }

    /**
     * Cuándo se atendió y qué flujos y campañas dejó; null si no dejó ninguno.
     *
     * @return array{since: CarbonImmutable, refs: array{flows: list<string>, campaigns: list<string>}}|null
     */
    public static function done(Insight $insight): ?array
    {
        $done = (array) (((array) ($insight->recommended_action ?? []))['done'] ?? []);
        $refs = (array) ($done['refs'] ?? []);
        $flows = array_values(array_filter(array_map('strval', (array) ($refs['flows'] ?? [])), fn (string $id) => $id !== ''));
        $campaigns = array_values(array_filter(array_map('strval', (array) ($refs['campaigns'] ?? [])), fn (string $id) => $id !== ''));
        if ($insight->status !== 'actioned' || ($flows === [] && $campaigns === [])) {
            return null;
        }
        try {
            $since = is_string($done['at'] ?? null) ? CarbonImmutable::parse($done['at']) : CarbonImmutable::instance($insight->dismissed_at ?? $insight->updated_at ?? now());
        } catch (Throwable) {
            return null;
        }

        return ['since' => $since, 'refs' => ['flows' => $flows, 'campaigns' => $campaigns]];
    }
}
