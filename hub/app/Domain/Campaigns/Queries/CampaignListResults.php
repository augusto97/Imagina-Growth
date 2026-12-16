<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Queries;

use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Messaging\Queries\ReplySales;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * El dinero y las respuestas de cada campaña para la lista (0.28.0, revisión de módulos M6; modulos.md M10): lo que
 * vendió cada una en toda su vida con la regla de MoneyGenerated (`forSources`: la misma de Resultados, cada venta una
 * sola vez), cuántos respondieron y lo que se vendió después en el chat (ReplySales). Arriba, el total del mes: el
 * dinero del módulo de campañas de MoneyGenerated (el mismo número de Resultados para el mes) y las respuestas y ventas
 * en el chat de los mensajes que salieron en el mes. Pocas consultas en total, sin importar cuántas campañas haya.
 */
final class CampaignListResults
{
    public function __construct(private readonly MoneyGenerated $money, private readonly ReplySales $replies, private readonly CampaignListDetails $details) {}

    /**
     * @param  list<string>  $started  IDs internos de las campañas que ya empezaron
     * @param  list<string>  $all  IDs internos de todas las campañas del espacio de trabajo (para el mes)
     * @return array{campaigns: array<string, array{revenue: string, orders: int, replied: int, chat_sales: array{revenue: string, orders: int}}>,
     *     month: array{from: string, to: string, revenue: string, orders: int, replied: int, chat_sales: array{revenue: string, orders: int}},
     *     window_days: int,
     *     previous: array{from: string, to: string, revenue: string, orders: int, replied: int, chat_sales: array{revenue: string, orders: int}},
     *     sent: array{month: int, previous: int}}
     */
    public function handle(Workspace $workspace, array $started, array $all, ?CarbonImmutable $now = null): array
    {
        [$from, $to] = MoneyGenerated::month($workspace, $now ?? CarbonImmutable::now());
        // El mismo tramo del mes anterior (0.61.0): para comparar sin dar rojo a mitad de mes.
        [$prevFrom, $prevTo] = MoneyGenerated::sameStretchLastMonth($workspace, $now);
        $money = $this->money->forSources($workspace, 'campaigns', $started);
        $replies = $this->replies->handle($workspace, 'campaign', $started);
        $out = [];
        foreach ($started as $id) {
            $out[$id] = ($money[$id] ?? ['revenue' => '0.00', 'orders' => 0]) + ($replies['sources'][$id] ?? ['replied' => 0, 'chat_sales' => ['revenue' => '0.00', 'orders' => 0]]);
        }
        /** @var array{revenue: string, orders: int} $module */
        $module = MetricQueryRunner::remember($workspace, 'campaigns:money:'.$from->toDateString(),
            fn () => $this->money->bySource($workspace, $from, $to)['modules']['campaigns'] ?? ['revenue' => '0.00', 'orders' => 0]);
        $month = $this->replies->handle($workspace, 'campaign', $all, $from, $to)['total'];
        /** @var array{revenue: string, orders: int} $prevModule */
        $prevModule = MetricQueryRunner::remember($workspace, 'campaigns:money:'.MoneyGenerated::stretchKey($prevFrom, $prevTo),
            fn () => $this->money->bySource($workspace, $prevFrom, $prevTo)['modules']['campaigns'] ?? ['revenue' => '0.00', 'orders' => 0]);
        $prevReplies = $this->replies->handle($workspace, 'campaign', $all, $prevFrom, $prevTo)['total'];

        return [
            'campaigns' => $out,
            'month' => ['from' => $from->toDateString(), 'to' => $to->subDay()->toDateString(), 'revenue' => $module['revenue'], 'orders' => $module['orders']] + $month,
            'window_days' => $replies['window_days'],
            'previous' => ['from' => $prevFrom->toDateString(), 'to' => $prevTo->toDateString(), 'revenue' => $prevModule['revenue'], 'orders' => $prevModule['orders']] + $prevReplies,
            'sent' => ['month' => $this->details->sentBetween($workspace, $from, $to), 'previous' => $this->details->sentBetween($workspace, $prevFrom, $prevTo)],
        ];
    }
}
