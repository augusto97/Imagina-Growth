<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Detectors;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Intelligence\Insights\Detector;
use App\Domain\Intelligence\Insights\InsightCandidate;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Intelligence\Insights\Support\Impact;
use App\Domain\Intelligence\Insights\Support\Term;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * #25 Los chats que esperaron compran menos (0.29.0, R7): de los chats de los últimos 30 días (cerrados con tiempo para
 * comprar: hasta la ventana de clic antes de hoy), cuántos compraron de los atendidos en 5 minutos y de los que esperaron
 * más de una hora (o nunca recibieron respuesta). Dinero en juego = chats que esperaron × la diferencia de compra × la
 * venta promedio del chat (redonda). Solo con datos suficientes de los dos lados.
 */
final class ChatsWaitedDetector implements Detector
{
    public const FAST_SECONDS = 300;

    public const SLOW_SECONDS = 3600;

    private const MIN_FAST = 15;

    private const MIN_SLOW = 15;

    private const MIN_FAST_BUYERS = 3;

    private const MIN_GAP = 0.03;

    private const MIN_RATIO = 1.5;

    public function __construct(private readonly ChatSignals $chats) {}

    public function key(): string
    {
        return 'chats_waited';
    }

    public function detect(Workspace $workspace, CarbonImmutable $now): array
    {
        $days = MoneyGenerated::clickDays($workspace);
        $to = $now->subDays($days);
        $from = $to->subDays(30);
        $sales = $this->chats->salesByContact($workspace, $from, $now);
        $groups = ['fast' => ['chats' => 0, 'buyers' => 0], 'slow' => ['chats' => 0, 'buyers' => 0]];
        $amounts = [];
        foreach ($this->chats->firstReplies($workspace, $from, $to) as $chat) {
            $wait = $chat['replied_at'] === null ? null : $chat['asked_at']->diffInSeconds($chat['replied_at'], true);
            $group = match (true) {
                $wait !== null && $wait <= self::FAST_SECONDS => 'fast',
                $wait === null || $wait > self::SLOW_SECONDS => 'slow',
                default => null,
            };
            if ($group === null) {
                continue;
            }
            $bought = ChatSignals::boughtAfter($sales, $chat['contact_id'], $chat['asked_at'], $days);
            $groups[$group]['chats']++;
            if ($bought !== null) {
                $groups[$group]['buyers']++;
                $amounts[] = $bought;
            }
        }
        ['fast' => $fast, 'slow' => $slow] = $groups;
        if ($fast['chats'] < self::MIN_FAST || $slow['chats'] < self::MIN_SLOW || $fast['buyers'] < self::MIN_FAST_BUYERS) {
            return [];
        }
        $fastRate = $fast['buyers'] / $fast['chats'];
        $slowRate = $slow['buyers'] / $slow['chats'];
        $gap = $fastRate - $slowRate;
        if ($gap < self::MIN_GAP || $fastRate < $slowRate * self::MIN_RATIO) {
            return [];
        }
        $average = ChatSignals::round(array_sum($amounts) / max(1, count($amounts)));
        $formula = Impact::of(
            new Term(__('chats que esperaron más de una hora'), $slow['chats'], 'count'),
            new Term(__('menos de compra que los atendidos en 5 minutos'), round($gap, 4), 'rate'),
            new Term(__('de venta promedio en el chat (redondo)'), $average, 'money'),
        );

        return [new InsightCandidate(
            fingerprint: 'month',
            severity: $slowRate === 0.0 || $fastRate >= $slowRate * 2 ? 'warning' : 'opportunity',
            title: __('Los chats que esperaron más de una hora compraron :slow; los atendidos en 5 minutos, :fast', ['slow' => Money::percent($slowRate, 0), 'fast' => Money::percent($fastRate, 0)]),
            facts: ['fast_chats' => $fast['chats'], 'fast_buyers' => $fast['buyers'], 'fast_rate' => round($fastRate, 4),
                'slow_chats' => $slow['chats'], 'slow_buyers' => $slow['buyers'], 'slow_rate' => round($slowRate, 4),
                'avg_chat_sale' => $average, 'window_days' => 30, 'buy_window_days' => $days],
            assumptions: [__('Estimación: :formula. Compara tus propios chats; no es una promesa.', ['formula' => $formula->text($workspace->currency)])],
            action: $this->chats->waitingAction($workspace, __('Ver los que esperan')),
            periodStart: $from->toDateString(),
            periodEnd: $to->toDateString(),
            formula: $formula,
            magnitude: (float) $slow['chats'],
        )];
    }
}
