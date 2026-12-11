<?php

declare(strict_types=1);

namespace App\Domain\Recommendations\Queries;

use App\Analytics\Ch;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Commerce\Contracts\RecommendationService;
use App\Domain\Recommendations\Models\OnsiteBanner;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Lo que vendieron las recomendaciones y los banners de la tienda (0.30.0, revisión de módulos W5; modulos.md M16):
 * vistas (de verdad: la mitad a la vista), clics, lo agregado al carrito después del clic y las ventas, por tipo de
 * recomendación, por banner y por día.
 *
 * - **Vistas y clics:** los eventos v9 del navegador (`recommendation.viewed|clicked`, `banner.viewed|clicked`).
 * - **Agregado al carrito:** los clics a los que les siguió un `cart.item_added` del mismo visitante dentro de la ventana
 *   de atribución por clic (en una recomendación, del mismo producto; en un banner, cualquiera).
 * - **Ventas:** las de MoneyGenerated (`onsiteCommerce`), con la regla de siempre: cada pedido una vez y solo si ningún
 *   módulo anterior lo explica. Por eso las ventas de aquí suman lo mismo que el módulo en «Dinero generado».
 *
 * En la caché de los tableros (`MetricQueryRunner::remember`, al minuto de la ingesta).
 */
final class OnsiteCommerceStats
{
    public const RANGES = [7, 30, 90];

    public function __construct(private readonly MoneyGenerated $money) {}

    /**
     * @return array{currency: string, days: int, window_days: int, totals: array<string, int|string|float|null>,
     *     kinds: list<array<string, int|string|float|null>>, daily: list<array{date: string, views: int, clicks: int, orders: int, revenue: string}>,
     *     plugin: array{version: string, old_sites: list<array{id: string, name: string, plugin_version: string|null}>}}
     */
    public function recommendations(Workspace $workspace, int $days): array
    {
        [$from, $to] = self::range($workspace, $days);

        return MetricQueryRunner::remember($workspace, 'onsite-commerce:reco:'.$days.':'.$from->toDateString(), function () use ($workspace, $from, $to, $days): array {
            $window = MoneyGenerated::clickDays($workspace);
            $money = $this->money->onsiteCommerce($workspace, $from, $to);
            $events = $this->events($workspace, $from, $to, 'recommendation', 'toString(properties.kind)');
            $added = $this->added($workspace, $from, $to, $window, true);
            $rows = [];
            foreach (RecommendationService::KINDS as $kind) {
                $rows[] = self::row(['kind' => $kind], $events['by'][$kind] ?? null, $added[$kind] ?? 0, $money['recommendations'][$kind] ?? null);
            }

            return [
                'currency' => (string) ($workspace->currency ?: 'COP'),
                'days' => $days,
                'window_days' => $window,
                'totals' => self::totals($rows),
                'kinds' => $rows,
                'daily' => self::daily($workspace, $from, $to, $events['days'], $money['days'], 'recommendations'),
                'plugin' => self::plugin(),
            ];
        });
    }

    /**
     * @return array{currency: string, days: int, window_days: int, totals: array<string, int|string|float|null>,
     *     banners: list<array<string, int|string|float|null>>, daily: list<array{date: string, views: int, clicks: int, orders: int, revenue: string}>,
     *     plugin: array{version: string, old_sites: list<array{id: string, name: string, plugin_version: string|null}>}}
     */
    public function banners(Workspace $workspace, int $days): array
    {
        [$from, $to] = self::range($workspace, $days);

        return MetricQueryRunner::remember($workspace, 'onsite-commerce:banners:'.$days.':'.$from->toDateString(), function () use ($workspace, $from, $to, $days): array {
            $window = MoneyGenerated::clickDays($workspace);
            $money = $this->money->onsiteCommerce($workspace, $from, $to);
            $events = $this->events($workspace, $from, $to, 'banner', 'toString(properties.banner_id)');
            $added = $this->added($workspace, $from, $to, $window, false);
            $prefix = OnsiteBanner::ID_PREFIX.'_';
            $rows = [];
            foreach (OnsiteBanner::query()->orderBy('placement')->orderBy('priority')->orderBy('created_at')->get() as $banner) {
                $public = $prefix.$banner->id;
                $rows[] = self::row(
                    ['id' => $public, 'name' => (string) $banner->name, 'placement' => (string) $banner->placement, 'status' => (string) $banner->status],
                    $events['by'][$public] ?? null,
                    $added[$public] ?? 0,
                    $money['banners'][(string) $banner->id] ?? null,
                );
            }

            return [
                'currency' => (string) ($workspace->currency ?: 'COP'),
                'days' => $days,
                'window_days' => $window,
                'totals' => self::totals($rows),
                'banners' => $rows,
                'daily' => self::daily($workspace, $from, $to, $events['days'], $money['days'], 'banners'),
                'plugin' => self::plugin(),
            ];
        });
    }

    /**
     * Vistas y clics por fuente (tipo o banner) y por día.
     *
     * @return array{by: array<string, array{views: int, clicks: int}>, days: array<string, array{views: int, clicks: int}>}
     */
    private function events(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, string $family, string $source): array
    {
        $out = ['by' => [], 'days' => []];
        try {
            $rows = Ch::forWorkspace($workspace)->select(
                "SELECT {$source} AS source, toString(toDate(occurred_at, {tz:String})) AS day,
                        countIf(event = {viewed:String}) AS views, countIf(event = {clicked:String}) AS clicks
                 FROM events
                 WHERE workspace_id = {workspace_id:UInt32} AND event IN ({viewed:String}, {clicked:String})
                   AND occurred_at >= {from:DateTime64(3)} AND occurred_at < {to:DateTime64(3)}
                 GROUP BY source, day",
                ['tz' => self::tz($workspace), 'viewed' => $family.'.viewed', 'clicked' => $family.'.clicked',
                    'from' => self::ch($from), 'to' => self::ch($to)],
            );
        } catch (Throwable $e) {
            report($e);

            return $out;
        }
        foreach ($rows as $r) {
            $key = (string) $r['source'];
            $day = (string) $r['day'];
            foreach (['by' => $key, 'days' => $day] as $bucket => $k) {
                $out[$bucket][$k] ??= ['views' => 0, 'clicks' => 0];
                $out[$bucket][$k]['views'] += (int) $r['views'];
                $out[$bucket][$k]['clicks'] += (int) $r['clicks'];
            }
        }

        return $out;
    }

    /**
     * Clics a los que les siguió un `cart.item_added` del mismo visitante dentro de la ventana (`$sameProduct`: del mismo
     * producto, en las recomendaciones). Cada clic cuenta una vez aunque agregue varias cosas.
     *
     * @return array<string, int>
     */
    private function added(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, int $window, bool $sameProduct): array
    {
        $event = $sameProduct ? 'recommendation.clicked' : 'banner.clicked';
        $source = $sameProduct ? 'toString(properties.kind)' : 'toString(properties.banner_id)';
        $on = $sameProduct ? 'a.anonymous_id = c.anonymous_id AND a.product_id = c.product_id' : 'a.anonymous_id = c.anonymous_id';
        try {
            $rows = Ch::forWorkspace($workspace)->select(
                "SELECT c.source AS source, uniqExact(c.anonymous_id, c.product_id, c.clicked) AS added
                 FROM (
                    SELECT anonymous_id, product_id, {$source} AS source, occurred_at AS clicked
                    FROM events
                    WHERE workspace_id = {workspace_id:UInt32} AND event = {event:String} AND anonymous_id != ''
                      AND occurred_at >= {from:DateTime64(3)} AND occurred_at < {to:DateTime64(3)}
                 ) AS c
                 INNER JOIN (
                    SELECT anonymous_id, product_id, occurred_at AS added_at
                    FROM events
                    WHERE workspace_id = {workspace_id:UInt32} AND event = 'cart.item_added' AND anonymous_id != ''
                      AND occurred_at >= {from:DateTime64(3)} AND occurred_at < {until:DateTime64(3)}
                      AND anonymous_id IN (
                          SELECT anonymous_id FROM events
                          WHERE workspace_id = {workspace_id:UInt32} AND event = {event:String}
                            AND occurred_at >= {from:DateTime64(3)} AND occurred_at < {to:DateTime64(3)}
                      )
                 ) AS a ON {$on}
                 WHERE a.added_at >= c.clicked AND a.added_at <= c.clicked + toIntervalDay({window:UInt32})
                 GROUP BY source",
                ['event' => $event, 'from' => self::ch($from), 'to' => self::ch($to), 'until' => self::ch($to->addDays($window)), 'window' => $window],
            );
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['source']] = (int) $r['added'];
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $base
     * @param  array{views: int, clicks: int}|null  $events
     * @param  array{revenue: string, orders: int}|null  $money
     * @return array<string, int|string|float|null>
     */
    private static function row(array $base, ?array $events, int $added, ?array $money): array
    {
        $views = $events['views'] ?? 0;
        $clicks = $events['clicks'] ?? 0;

        return $base + [
            'views' => $views,
            'clicks' => $clicks,
            'added' => $added,
            'orders' => $money['orders'] ?? 0,
            'revenue' => $money['revenue'] ?? '0.00',
            'ctr' => $views > 0 ? round($clicks / $views * 100, 1) : null,
        ];
    }

    /**
     * @param  list<array<string, int|string|float|null>>  $rows
     * @return array<string, int|string|float|null>
     */
    private static function totals(array $rows): array
    {
        $t = ['views' => 0, 'clicks' => 0, 'added' => 0, 'orders' => 0, 'revenue' => '0.00'];
        foreach ($rows as $r) {
            foreach (['views', 'clicks', 'added', 'orders'] as $k) {
                $t[$k] += (int) $r[$k];
            }
            $t['revenue'] = Decimal::add($t['revenue'], (string) $r['revenue']);
        }
        $t['ctr'] = $t['views'] > 0 ? round($t['clicks'] / $t['views'] * 100, 1) : null;

        return $t;
    }

    /**
     * Un punto por día del periodo, en la zona del espacio de trabajo.
     *
     * @param  array<string, array{views: int, clicks: int}>  $events
     * @param  array<string, array{recommendations: array{revenue: string, orders: int}, banners: array{revenue: string, orders: int}}>  $money
     * @return list<array{date: string, views: int, clicks: int, orders: int, revenue: string}>
     */
    private static function daily(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, array $events, array $money, string $module): array
    {
        $out = [];
        for ($d = $from->setTimezone(self::tz($workspace))->startOfDay(); $d->lessThan($to); $d = $d->addDay()) {
            $key = $d->toDateString();
            $out[] = [
                'date' => $key,
                'views' => $events[$key]['views'] ?? 0,
                'clicks' => $events[$key]['clicks'] ?? 0,
                'orders' => $money[$key][$module]['orders'] ?? 0,
                'revenue' => $money[$key][$module]['revenue'] ?? '0.00',
            ];
        }

        return $out;
    }

    /**
     * Los sitios conectados con un plugin anterior a `$min` (por defecto el que mide, PluginRelease::STORE_WIDGETS_V2: los
     * anteriores no envían vistas ni clics; con STORE_WIDGETS_V3, los que no pintan las recomendaciones solas).
     *
     * @return array{version: string, old_sites: list<array{id: string, name: string, plugin_version: string|null}>}
     */
    public static function plugin(string $min = PluginRelease::STORE_WIDGETS_V2): array
    {
        $old = [];
        foreach (Site::query()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('created_at')->get() as $site) {
            $version = $site->getAttribute('plugin_version');
            $version = is_string($version) && $version !== '' ? $version : null;
            if (PluginRelease::older($version, $min)) {
                $old[] = ['id' => $site->publicId(), 'name' => (string) ($site->getAttribute('name') ?: $site->getAttribute('host')), 'plugin_version' => $version];
            }
        }

        return ['version' => $min, 'old_sites' => $old];
    }

    /**
     * Los últimos `$days` días cerrados más hoy, en la zona del espacio de trabajo (`to` excluido).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function range(Workspace $workspace, int $days): array
    {
        $today = CarbonImmutable::now(self::tz($workspace))->startOfDay();

        return [$today->subDays($days - 1), $today->addDay()];
    }

    private static function tz(Workspace $workspace): string
    {
        return (string) ($workspace->timezone ?: 'America/Bogota');
    }

    private static function ch(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s.v');
    }
}
