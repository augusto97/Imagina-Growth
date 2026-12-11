<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Detectors;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Insights\Detector;
use App\Domain\Intelligence\Insights\InsightCandidate;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Intelligence\Insights\Support\Impact;
use App\Domain\Intelligence\Insights\Support\Term;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * #28 Chats que llegaron de anuncios sin respuesta (0.29.0, R7): de los chats que llegaron de un anuncio de Meta en los
 * últimos 7 días (`ad_chat_arrivals`, la misma fuente de «Chats y ventas»), cuántos no recibieron respuesta o la
 * recibieron después de una hora. Se pagó por ese chat. Dinero en juego = esos chats × cuántos de los chats de anuncios
 * atendidos a tiempo compraron en 90 días × la venta promedio de esos chats (redonda); sin esa base, solo el conteo.
 */
final class AdChatsUnansweredDetector implements Detector
{
    private const SLOW_SECONDS = 3600;

    private const MIN_MISSED = 3;

    private const MIN_SHARE = 0.2;

    /** Chats de anuncios atendidos a tiempo que hacen falta para estimar cuántos compran. */
    private const MIN_BASE = 10;

    public function __construct(private readonly ChatSignals $chats) {}

    public function key(): string
    {
        return 'ad_chats_unanswered';
    }

    public function detect(Workspace $workspace, CarbonImmutable $now): array
    {
        $recent = $this->arrivals($workspace, $now->subDays(7), $now->subMinutes(30));
        if (count($recent) < self::MIN_MISSED) {
            return [];
        }
        $unanswered = 0;
        $late = 0;
        foreach ($this->chats->withReplies($workspace, $recent) as $chat) {
            if ($chat['replied_at'] === null) {
                $unanswered++;
            } elseif ($chat['asked_at']->diffInSeconds($chat['replied_at'], true) > self::SLOW_SECONDS) {
                $late++;
            }
        }
        $missed = $unanswered + $late;
        if ($missed < self::MIN_MISSED || $missed / count($recent) < self::MIN_SHARE) {
            return [];
        }

        // La base: los chats de anuncios de los 90 días anteriores atendidos en menos de una hora, y cuántos compraron.
        $days = MoneyGenerated::clickDays($workspace);
        $baseFrom = $now->subDays(97);
        $sales = $this->chats->salesByContact($workspace, $baseFrom, $now);
        $base = ['chats' => 0, 'buyers' => 0, 'amount' => 0.0];
        foreach ($this->chats->withReplies($workspace, $this->arrivals($workspace, $baseFrom, $now->subDays(7))) as $chat) {
            if ($chat['replied_at'] === null || $chat['asked_at']->diffInSeconds($chat['replied_at'], true) > self::SLOW_SECONDS) {
                continue;
            }
            $base['chats']++;
            $bought = ChatSignals::boughtAfter($sales, $chat['contact_id'], $chat['asked_at'], $days);
            if ($bought !== null) {
                $base['buyers']++;
                $base['amount'] += $bought;
            }
        }
        $formula = null;
        if ($base['chats'] >= self::MIN_BASE && $base['buyers'] > 0) {
            $formula = Impact::of(
                new Term(__('chats de anuncios sin respuesta a tiempo'), $missed, 'count'),
                new Term(__('de compra de los chats de anuncios atendidos a tiempo'), round($base['buyers'] / $base['chats'], 4), 'rate'),
                new Term(__('de venta promedio de esos chats (redondo)'), ChatSignals::round($base['amount'] / $base['buyers']), 'money'),
            );
        }

        return [new InsightCandidate(
            fingerprint: 'week',
            severity: $unanswered >= 5 || $missed / count($recent) >= 0.5 ? 'warning' : 'opportunity',
            title: __(':n de :total chats que llegaron de tus anuncios esta semana no tuvieron respuesta en la primera hora', ['n' => Money::number($missed), 'total' => Money::number(count($recent))]),
            facts: ['ad_chats' => count($recent), 'unanswered' => $unanswered, 'answered_late' => $late, 'missed_share' => round($missed / count($recent), 4),
                'base_chats' => $base['chats'], 'base_buyers' => $base['buyers'], 'window_days' => 7],
            assumptions: [$formula !== null
                ? __('Estimación: :formula. Usa cuántos de tus chats de anuncios atendidos a tiempo compraron; no es una promesa.', ['formula' => $formula->text($workspace->currency)])
                : __('Pagaste por cada uno de esos chats: responder en la primera hora es lo que más ayuda a que compren.')],
            action: $this->chats->waitingAction($workspace, __('Ver los chats')),
            periodStart: $now->subDays(7)->toDateString(),
            periodEnd: $now->toDateString(),
            formula: $formula,
            magnitude: (float) $missed,
        )];
    }

    /**
     * La primera llegada desde un anuncio de cada chat en el periodo (solo clientes o posibles clientes).
     *
     * @return list<array{conversation_id: string, contact_id: string, asked_at: CarbonImmutable}>
     */
    private function arrivals(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $query = DB::table('ad_chat_arrivals')->where('workspace_id', $workspace->id)->whereNotNull('conversation_id')
            ->where('arrived_at', '>=', $from->utc())->where('arrived_at', '<', $to->utc());
        ContactRelationship::onlyBusiness($query);

        return array_values(array_map(fn ($r) => ['conversation_id' => (string) $r->conversation_id, 'contact_id' => (string) $r->contact_id,
            'asked_at' => CarbonImmutable::parse((string) $r->asked_at, 'UTC')],
            $query->groupBy('conversation_id', 'contact_id')->selectRaw('conversation_id, contact_id, MIN(arrived_at) AS asked_at')->get()->all()));
    }
}
