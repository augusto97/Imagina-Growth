<?php

declare(strict_types=1);

namespace App\Analytics\Semantic;

use App\Analytics\Ch;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Commerce\Support\CurrencyChange;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Cache\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Ejecuta una MetricQuery (hub/CLAUDE.md §10):
 * - métricas de ventas desde MariaDB por **fecha de pago** (0.76.0): los pedidos pagados y, en «Ventas», también los
 *   cobros y los clientes que el equipo marcó como ganados, con las consultas de `MoneyGenerated` (la misma cifra del
 *   dinero generado y sus porcentajes);
 * - tráfico desde `kpi_daily` cuando alcanza (fecha, canal, dispositivo) y si no desde `sessions`;
 * - chats, leads y citas con `ActivityMetrics` (solo por fecha; las cifras del Inicio y los informes);
 * - siempre filtrado por el espacio de trabajo; caché de 5 minutos que se
 *   invalida sola cuando llega un evento nuevo (la clave lleva el último evento recibido).
 */
final class MetricQueryRunner
{
    public const CACHE_SECONDS = 300;

    /** Lo calculado a meses (rememberHourly): una hora y un poco más, para que la versión de la hora siguiente lo releve. */
    public const HOURLY_CACHE_SECONDS = 3900;

    /** Las que miran el pedido el día en que se hizo: todavía no se pagó o ya se devolvió, así que no tiene fecha de pago. */
    private const BY_ORDER_DATE = ['cod_pending_orders', 'cod_pending_revenue', 'refunded'];

    /**
     * @return array{rows: list<array<string, mixed>>, totals: array<string, float|int>, compare_totals: array<string, float|int>|null}
     */
    public function run(Workspace $workspace, MetricQuery $query): array
    {
        return self::remember($workspace, 'mq:'.$query->cacheKey(), function () use ($workspace, $query): array {
            $rows = $this->rows($workspace, $query, $query->period);
            $totals = $query->dimensions === [] ? ($rows[0] ?? []) : $this->rows($workspace, new MetricQuery($query->metrics, [], $query->period, $query->filters), $query->period)[0] ?? [];
            $compare = $query->period->compare === null ? null
                : ($this->rows($workspace, new MetricQuery($query->metrics, [], $query->period->compare, $query->filters), $query->period->compare)[0] ?? []);

            return [
                'rows' => $query->dimensions === [] ? [] : $rows,
                'totals' => $this->onlyMetrics($totals, $query->metrics),
                'compare_totals' => $compare === null ? null : $this->onlyMetrics($compare, $query->metrics),
            ];
        });
    }

    /**
     * Caché por espacio de trabajo con invalidación por ingesta.
     *
     * @template T
     *
     * @param  callable(): T  $compute
     * @return T
     */
    public static function remember(Workspace $workspace, string $key, callable $compute): mixed
    {
        if (! config('igr.analytics.cache', true)) {
            return $compute();
        }
        // La versión es el último evento redondeado al minuto: con tráfico, `last_event_at` cambia cada segundo y
        // la caché nunca acertaba (docs/auditoria-2026-11.md R9). Un tablero puede ir hasta un minuto atrás.
        $last = self::lastEventAt($workspace);
        $version = $last === null ? '0' : (string) intdiv((int) strtotime((string) $last), 60);

        return Cache::remember('ws:'.$workspace->id.':analytics:'.$key.':'.$version.CurrencyChange::stamp($workspace), self::CACHE_SECONDS, fn () => $compute());
    }

    /**
     * Lo que no depende del periodo ni de los filtros del tablero y mira meses hacia atrás (cohortes de 12 meses, valor a
     * 90 y 365 días, productos de entrada, comprados juntos): se calcula a lo más una vez por hora y no con cada cambio
     * de periodo, filtro o minuto de tráfico (docs/rendimiento.md §2). Con tráfico la versión es la hora del último
     * evento; sin eventos nuevos sigue la misma.
     *
     * @template T
     *
     * @param  callable(): T  $compute
     * @return T
     */
    public static function rememberHourly(Workspace $workspace, string $key, callable $compute): mixed
    {
        if (! config('igr.analytics.cache', true)) {
            return $compute();
        }
        $last = self::lastEventAt($workspace);
        $version = $last === null ? '0' : (string) intdiv((int) strtotime((string) $last), 3600);

        return Cache::remember('ws:'.$workspace->id.':analytics:hourly:'.$key.':'.$version.CurrencyChange::stamp($workspace), self::HOURLY_CACHE_SECONDS, fn () => $compute());
    }

    /**
     * El último evento de los sitios del espacio de trabajo (la versión de la caché). Un Inicio o un tablero arma decenas
     * de cifras con `remember`: se lee una vez por petición de lectura (`RequestMemo`), no una por cifra.
     */
    private static function lastEventAt(Workspace $workspace): mixed
    {
        return RequestMemo::current()->remember('analytics.last_event', (string) $workspace->id,
            fn () => Site::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->max('last_event_at'), 4);
    }

    /** @return list<array<string, mixed>> */
    private function rows(Workspace $workspace, MetricQuery $q, Period $period): array
    {
        $orderMetrics = array_values(array_filter($q->metrics, fn ($m) => Catalog::source($m) === 'orders'));
        $trafficMetrics = array_values(array_filter($q->metrics, fn ($m) => Catalog::source($m) === 'traffic'));
        $needsRevenue = in_array('revenue_per_visitor', $q->metrics, true);
        if ($needsRevenue) {
            // Solo los pedidos: un cobro por enlace del chat no lo hizo un visitante de la web.
            $orderMetrics[] = 'orders_revenue';
            $trafficMetrics[] = 'users';
        }

        $byKey = [];
        if ($orderMetrics !== []) {
            $orderMetrics = array_values(array_unique($orderMetrics));
            $fromOrders = array_values(array_intersect($orderMetrics, array_keys(self::orderSql())));
            foreach ([true, false] as $paid) {
                $some = array_values($paid ? array_diff($fromOrders, self::BY_ORDER_DATE) : array_intersect($fromOrders, self::BY_ORDER_DATE));
                foreach ($some === [] ? [] : $this->orderRows($workspace, $q, $period, $some, $paid) as $row) {
                    $k = $this->rowKey($row, $q->dimensions);
                    $byKey[$k] = ($byKey[$k] ?? []) + $row;
                }
            }
            foreach ($this->otherSales($workspace, $q, $period, $orderMetrics) as $row) {
                $k = $this->rowKey($row, $q->dimensions);
                if (in_array('revenue', $orderMetrics, true)) {
                    $row['revenue'] = round((float) ($byKey[$k]['revenue'] ?? 0) + (float) ($row['links_revenue'] ?? 0) + (float) ($row['won_revenue'] ?? 0), 2);
                }
                $byKey[$k] = $row + ($byKey[$k] ?? []);
            }
        }
        if ($trafficMetrics !== []) {
            foreach ($this->trafficRows($workspace, $q, $period, array_values(array_unique($trafficMetrics))) as $row) {
                $k = $this->rowKey($row, $q->dimensions);
                $byKey[$k] = ($byKey[$k] ?? []) + $row;
            }
        }
        // Chats, leads y citas (0.29.0, R8): solo por fecha, ya validado en MetricQuery.
        $activity = array_values(array_filter($q->metrics, fn ($m) => Catalog::byDateOnly($m)));
        if ($activity !== []) {
            foreach ((new ActivityMetrics)->rows($workspace, $q, $period, $activity) as $row) {
                $k = $this->rowKey($row, $q->dimensions);
                $byKey[$k] = ($byKey[$k] ?? []) + $row;
            }
        }
        $rows = array_values($byKey);
        foreach ($rows as &$row) {
            foreach ($q->metrics as $m) {
                $row[$m] ??= 0;
            }
            if ($needsRevenue) {
                $row['revenue_per_visitor'] = ($row['users'] ?? 0) > 0 ? round((float) ($row['orders_revenue'] ?? 0) / (float) $row['users'], 2) : 0;
            }
        }
        unset($row);

        if ($q->dimensions === ['date']) {
            $index = [];
            foreach ($rows as $row) {
                $index[(string) $row['date']] = $row;
            }
            $rows = [];
            foreach ($period->buckets() as $bucket) {
                $rows[] = $index[$bucket] ?? array_merge(['date' => $bucket], array_fill_keys($q->metrics, 0));
            }
        } elseif ($q->dimensions === []) {
            $rows = [$rows[0] ?? array_fill_keys($q->metrics, 0)];
        } else {
            usort($rows, fn ($a, $b) => ($b[$q->metrics[0]] ?? 0) <=> ($a[$q->metrics[0]] ?? 0));
            $rows = array_slice($rows, 0, $q->limit);
        }

        return $rows;
    }

    /**
     * Las métricas de pedidos: de los pagados por su fecha de pago (`$paid`), o las que miran el pedido el día en que se
     * hizo (`BY_ORDER_DATE`).
     *
     * @param  list<string>  $metrics
     * @return list<array<string, mixed>>
     */
    private function orderRows(Workspace $workspace, MetricQuery $q, Period $period, array $metrics, bool $paid): array
    {
        $select = [];
        $group = [];
        // Se recorre el catálogo (no la consulta) para que los alias salgan de nombres fijos.
        foreach (Catalog::DIMENSIONS as $dim => $definition) {
            if (! in_array($dim, $q->dimensions, true)) {
                continue;
            }
            $expr = $dim === 'date' ? self::bucketSql($paid ? 'paid_at' : 'created_at', $period) : $definition['orders'];
            $select[] = "{$expr} AS `{$dim}`";
            $group[] = "`{$dim}`";
        }
        foreach (self::orderSql() as $m => $expr) {
            if (in_array($m, $metrics, true)) {
                $select[] = $expr." AS `{$m}`";
            }
        }
        $query = $paid ? MoneyGenerated::paidOrders($workspace->id, $period->from, $period->to)
            : DB::table('orders')->where('workspace_id', $workspace->id)->where('status', '<>', 'trash')->where('created_at', '>=', $period->fromUtc())->where('created_at', '<', $period->toUtc());
        $q->filters->applyToOrders($query, $workspace);
        $selectSql = implode(', ', $select);
        $query->selectRaw($selectSql, array_fill(0, substr_count($selectSql, '?'), $period->offsetSeconds()));
        if ($group !== []) {
            $query->groupByRaw(implode(', ', $group));
        }

        return array_values($query->get()->map(function ($r) use ($metrics): array {
            $row = (array) $r;
            foreach ($metrics as $m) {
                $row[$m] = in_array(Catalog::METRICS[$m]['unit'], ['money'], true) ? round((float) $row[$m], 2) : (int) $row[$m];
            }
            if (isset($row['site'])) {
                $row['site'] = (string) $row['site'];
            }

            return $row;
        })->all());
    }

    /**
     * El agregado de cada métrica de pedidos; las que no son de `BY_ORDER_DATE` ya vienen solo con los pagados.
     *
     * @return array<literal-string, literal-string>
     */
    private static function orderSql(): array
    {
        $codPending = "is_cod = 1 AND is_paid = 0 AND status NOT IN ('cancelled','failed','refunded','trash')";

        return [
            'revenue' => 'COALESCE(SUM(total_ws), 0)',
            'orders_revenue' => 'COALESCE(SUM(total_ws), 0)',
            'orders' => 'COUNT(*)',
            'aov' => 'COALESCE(SUM(total_ws) / NULLIF(COUNT(*), 0), 0)',
            'new_customers' => 'COUNT(DISTINCT CASE WHEN is_first_order = 1 THEN contact_id END)',
            'returning_customers' => 'COUNT(DISTINCT CASE WHEN order_index > 1 THEN contact_id END)',
            'cod_pending_orders' => "COALESCE(SUM({$codPending}), 0)",
            'cod_pending_revenue' => "COALESCE(SUM(CASE WHEN {$codPending} THEN total_ws END), 0)",
            'refunded' => 'COALESCE(SUM('.OrderMoney::sql('orders.refunded').'), 0)',
            'discount' => 'COALESCE(SUM('.OrderMoney::sql('orders.discount').'), 0)',
            'net_revenue' => 'COALESCE(SUM(net_ws), 0)',
        ];
    }

    /**
     * Lo que se vendió sin un pedido (0.76.0): los cobros por enlace y los clientes ganados, que también son «Ventas». No
     * tienen canal, ciudad, método de pago ni sitio: al partir por uno de esos van en la fila sin dato (así las filas suman
     * el total) y con un filtro no cuentan.
     *
     * @param  list<string>  $metrics
     * @return list<array<string, mixed>>
     */
    private function otherSales(Workspace $workspace, MetricQuery $q, Period $period, array $metrics): array
    {
        $wanted = in_array('revenue', $metrics, true) ? ['links_revenue', 'won_revenue'] : array_values(array_intersect(['links_revenue', 'won_revenue'], $metrics));
        if (! $q->filters->isEmpty()) {
            return [];
        }
        /** @var array<string, array<string, mixed>> $out */
        $out = [];
        foreach ($wanted as $metric) {
            $query = $metric === 'links_revenue' ? MoneyGenerated::linkCharges($workspace->id, $period->from, $period->to)
                : MoneyGenerated::wonLeads($workspace->id, $period->from, $period->to);
            $sum = $metric === 'links_revenue' ? 'COALESCE(SUM(COALESCE(paid_amount, amount)), 0)' : 'COALESCE(SUM(value_ws), 0)';
            if (in_array('date', $q->dimensions, true)) {
                $bucket = self::bucketSql($metric === 'links_revenue' ? 'paid_at' : 'won_at', $period);
                $rows = $query->selectRaw("{$bucket} AS d, {$sum} AS v", array_fill(0, substr_count($bucket, '?'), $period->offsetSeconds()))->groupByRaw('d')->get();
            } else {
                $rows = $query->selectRaw("'' AS d, {$sum} AS v")->get();
            }
            foreach ($rows as $r) {
                $value = round((float) $r->v, 2);
                if ($value === 0.0) {
                    continue;
                }
                $row = $out[(string) $r->d] ?? [];
                foreach ($q->dimensions as $dim) {
                    $row[$dim] = $dim === 'date' ? (string) $r->d : ($dim === 'channel' ? 'unknown' : '');
                }
                $row[$metric] = $value;
                $out[(string) $r->d] = $row;
            }
        }

        return array_values($out);
    }

    /**
     * El inicio del día, la semana (lunes) o el mes de una columna de fecha en la zona del negocio. El desfase de la zona
     * va como parámetro: cada «?» es ese desfase en segundos.
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    private static function bucketSql(string $column, Period $period): string
    {
        $local = "DATE_ADD({$column}, INTERVAL ? SECOND)";

        return match ($period->granularity) {
            'week' => "DATE(DATE_SUB({$local}, INTERVAL WEEKDAY({$local}) DAY))",
            'month' => "DATE_FORMAT({$local}, '%Y-%m-01')",
            default => "DATE({$local})",
        };
    }

    /**
     * @param  list<string>  $metrics
     * @return list<array<string, mixed>>
     */
    private function trafficRows(Workspace $workspace, MetricQuery $q, Period $period, array $metrics): array
    {
        $kpiDims = array_diff($q->dimensions, ['date', 'channel', 'device']) === [];
        // `kpi_daily` va por días enteros: el tramo con el que se compara puede cortar en una hora (0.76.0).
        $cut = $period->to->startOfDay();
        $wholeDays = $period->to->equalTo($cut);
        $kpiOk = $kpiDims && $q->filters->site === null && $q->filters->city === null && ! in_array('users', $metrics, true);
        if ($kpiOk && ! $wholeDays && $q->dimensions === [] && $cut->greaterThan($period->from)) {
            return $this->trafficToTheHour($workspace, $q, $period, $cut, $metrics);
        }
        $useKpi = $kpiOk && $wholeDays;
        $tz = $period->timezone;
        $select = [];
        $group = [];
        foreach ($q->dimensions as $dim) {
            $expr = Catalog::DIMENSIONS[$dim]['traffic'] ?? "''";
            if ($dim === 'date') {
                $base = $useKpi ? 'date' : "toDate(started_at, '{$tz}')";
                $expr = match ($period->granularity) {
                    'week' => "toString(toMonday({$base}))",
                    'month' => "toString(toStartOfMonth({$base}))",
                    default => "toString({$base})",
                };
            } elseif ($dim === 'site') {
                $expr = 'toString(site_id)';
            }
            // Alias propio: en ClickHouse un alias igual a una columna la tapa en el WHERE.
            $select[] = "{$expr} AS dim_{$dim}";
            $group[] = "dim_{$dim}";
        }
        $sum = fn (string $col) => $useKpi ? "sum({$col})" : 'sum('.$col.')';
        $exprs = $useKpi ? [
            'sessions' => 'sum(sessions)', 'product_views' => 'sum(product_views)', 'add_to_carts' => 'sum(add_to_carts)',
            'checkouts' => 'sum(checkouts)', 'purchase_sessions' => 'sum(orders)', 'conversion_rate' => 'if(sum(sessions) = 0, 0, sum(orders) / sum(sessions))',
        ] : [
            'sessions' => 'count()', 'users' => 'uniqExact(anonymous_id)', 'product_views' => $sum('viewed_product'),
            'add_to_carts' => $sum('added_to_cart'), 'checkouts' => $sum('started_checkout'), 'purchase_sessions' => $sum('purchased'),
            'conversion_rate' => 'if(count() = 0, 0, sum(purchased) / count())',
        ];
        // Con prefijo, por lo mismo: `sum(sessions) AS sessions` choca con el `sum(sessions)` de la conversión.
        foreach ($metrics as $m) {
            $select[] = $exprs[$m]." AS m_{$m}";
        }
        [$filterSql, $params] = $q->filters->sessionsSql();
        if ($useKpi) {
            $sql = 'SELECT '.implode(', ', $select).' FROM kpi_daily WHERE workspace_id = {workspace_id:UInt32}'
                .' AND date >= {from_d:Date} AND date < {to_d:Date}'.$filterSql;
            $params += ['from_d' => $period->from->toDateString(), 'to_d' => $period->to->toDateString()];
        } else {
            $sql = 'SELECT '.implode(', ', $select).' FROM sessions FINAL WHERE workspace_id = {workspace_id:UInt32}'
                .' AND started_at >= {from:DateTime64(3)} AND started_at < {to:DateTime64(3)}'.$filterSql;
            $params += ['from' => $period->fromUtc(), 'to' => $period->toUtc()];
        }
        if ($group !== []) {
            $sql .= ' GROUP BY '.implode(', ', $group);
        }
        $rows = array_map(function (array $row) use ($q): array {
            foreach ($q->dimensions as $dim) {
                $row[$dim] = $row['dim_'.$dim];
                unset($row['dim_'.$dim]);
            }

            return $row;
        }, Ch::forWorkspace($workspace)->select($sql, $params));
        foreach ($rows as &$row) {
            foreach ($metrics as $m) {
                $row[$m] = $m === 'conversion_rate' ? round((float) $row['m_'.$m], 5) : (int) $row['m_'.$m];
                unset($row['m_'.$m]);
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * Los totales de un tramo que corta en una hora (0.84.0): los días enteros salen de `kpi_daily` y solo el último, a
     * medias, de las sesiones. Con «12 meses», leer todo de las sesiones sería leer un año para comparar una mañana.
     *
     * @param  list<string>  $metrics
     * @return list<array<string, mixed>>
     */
    private function trafficToTheHour(Workspace $workspace, MetricQuery $q, Period $period, CarbonImmutable $cut, array $metrics): array
    {
        $parts = array_values(array_unique([...array_diff($metrics, ['conversion_rate']), ...(in_array('conversion_rate', $metrics, true) ? ['sessions', 'purchase_sessions'] : [])]));
        $sum = array_fill_keys($parts, 0);
        foreach ([[$period->from, $cut], [$cut, $period->to]] as [$from, $to]) {
            $row = $this->trafficRows($workspace, $q, new Period($from, $to, $period->timezone, $period->granularity), $parts)[0] ?? [];
            foreach ($parts as $m) {
                $sum[$m] += (int) ($row[$m] ?? 0);
            }
        }
        $sessions = $sum['sessions'] ?? 0;

        return [[...array_intersect_key($sum, array_flip($metrics)),
            ...(in_array('conversion_rate', $metrics, true) ? ['conversion_rate' => $sessions > 0 ? round(($sum['purchase_sessions'] ?? 0) / $sessions, 5) : 0.0] : [])]];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $dims
     */
    private function rowKey(array $row, array $dims): string
    {
        return implode('|', array_map(fn ($d) => (string) ($row[$d] ?? ''), $dims));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $metrics
     * @return array<string, float|int>
     */
    private function onlyMetrics(array $row, array $metrics): array
    {
        $out = [];
        foreach ($metrics as $m) {
            $v = $row[$m] ?? 0;
            $out[$m] = is_int($v) ? $v : (float) $v;
        }

        return $out;
    }
}
