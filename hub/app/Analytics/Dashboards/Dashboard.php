<?php

declare(strict_types=1);

namespace App\Analytics\Dashboards;

use App\Analytics\Semantic\Filters;
use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Un tablero de M05. Cada uno arma su respuesta con consultas propias o con
 * MetricQueryRunner; todos filtran por el espacio de trabajo.
 */
abstract class Dashboard
{
    /** @return array<string, mixed> */
    abstract public function handle(Workspace $workspace, Period $period, Filters $filters): array;

    /** Pedidos pagados en el periodo, por fecha de pago (inteligencia.md §1): los mismos de «Ventas» y del dinero generado (0.76.0). */
    protected function paidOrders(Workspace $workspace, Period $period, Filters $filters, string $alias = 'orders'): Builder
    {
        return $filters->applyToOrders(MoneyGenerated::paidOrders($workspace->id, $period->from, $period->to, $alias), $workspace, $alias);
    }

    /** Pedidos hechos en el periodo, pagados o no (cuántos terminan pagándose, a cuántos se les mostró la encuesta). */
    protected function orders(Workspace $workspace, Period $period, Filters $filters, string $alias = 'orders'): Builder
    {
        $q = DB::table("orders as {$alias}")->where("{$alias}.workspace_id", $workspace->id)
            ->where("{$alias}.created_at", '>=', $period->fromUtc())->where("{$alias}.created_at", '<', $period->toUtc());

        return $filters->applyToOrders($q, $workspace, $alias);
    }

    /**
     * La tienda de cada producto, para distinguirlas cuando el negocio tiene varias (0.76.0); vacío si solo hay una.
     *
     * @return array<string, string> sitio => dirección
     */
    protected function stores(Workspace $workspace): array
    {
        $sites = DB::table('sites')->where('workspace_id', $workspace->id)->pluck('host', 'id')->all();

        return count($sites) > 1 ? array_map(strval(...), $sites) : [];
    }

    protected static function ratio(float|int $num, float|int $den, int $digits = 4): float
    {
        return $den == 0 ? 0.0 : round($num / $den, $digits);
    }

    /**
     * Parámetros de fecha para ClickHouse.
     *
     * @return array{from: string, to: string}
     */
    protected static function chRange(Period $period): array
    {
        return ['from' => $period->fromUtc(), 'to' => $period->toUtc()];
    }
}
