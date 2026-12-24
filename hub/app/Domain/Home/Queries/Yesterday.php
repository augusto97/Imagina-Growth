<?php

declare(strict_types=1);

namespace App\Domain\Home\Queries;

use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentPerformance;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Cómo fue ayer (0.89.0): los chats que atendió la IA, los que resolvió sola y las ventas desde los chats, del día completo en la zona del
 * negocio. Lo dicen el Inicio cuando no hay nada por arreglar, el resumen de la mañana y «Pregúntale a la IA», con las mismas cifras y las mismas
 * palabras (`inWords`). Quien recibe el resumen solo en días hábiles ve el tramo desde el último (`$from`).
 *
 * @phpstan-type Facts array{date: string, attended: int, resolved_alone: int, sales: array{total: string, orders: int}}
 */
final class Yesterday
{
    public function __construct(private readonly AgentPerformance $performance, private readonly MoneyGenerated $money) {}

    /**
     * @param  CarbonImmutable|null  $from  el primer día que cuenta; sin él, ayer
     * @return Facts
     */
    public function of(Workspace $workspace, CarbonImmutable $now, ?CarbonImmutable $from = null): array
    {
        $today = $now->startOfDay();
        $from = $from?->startOfDay() ?? $today->subDay();

        /** @var Facts */
        return MetricQueryRunner::remember($workspace, 'home:yesterday:'.$from->toDateString().':'.$today->toDateString(), function () use ($workspace, $from, $today): array {
            $ai = $this->performance->counts($from, $today);
            $sales = $this->money->fromConversations($workspace, $from, $today);

            return ['date' => $from->toDateString(), 'attended' => $ai['attended'], 'resolved_alone' => $ai['alone'], 'sales' => ['total' => (string) $sales['total'], 'orders' => (int) $sales['orders']]];
        });
    }

    /**
     * «Ayer la IA atendió 12 chats y resolvió sola 9. Vendiste $450.000 por tus chats, en 3 ventas.»; vacío si no hubo nada que contar.
     *
     * @param  Facts  $facts
     * @param  string  $since  desde cuándo, dicho («ayer», «desde el viernes»)
     */
    public static function inWords(Workspace $workspace, array $facts, string $since): string
    {
        [$n, $alone, $orders] = [$facts['attended'], $facts['resolved_alone'], $facts['sales']['orders']];
        $attended = match (true) {
            $n === 0 => '',
            $alone >= $n => trans_choice('home.daily.attended_all', $n, ['since' => $since, 'n' => Money::number($n)]),
            $alone > 0 => __('home.daily.attended_some', ['since' => $since, 'n' => Money::number($n), 'alone' => Money::number($alone)]),
            default => trans_choice('home.daily.attended', $n, ['since' => $since, 'n' => Money::number($n)]),
        };
        $sales = $orders === 0 ? '' : trans_choice('home.daily.'.($attended === '' ? 'sales_since' : 'sales'), $orders,
            ['since' => $since, 'n' => Money::number($orders), 'amount' => Money::format((float) $facts['sales']['total'], (string) ($workspace->currency ?: 'COP'))]);

        return trim($attended.' '.$sales);
    }
}
