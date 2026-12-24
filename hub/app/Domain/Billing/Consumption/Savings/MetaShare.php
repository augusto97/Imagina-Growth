<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaMetaCost;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Queries\MessageCosts;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cuánto cobró Meta de verdad frente a lo que da la cuenta con sus tarifas (0.94.0): un ahorro calculado sobre plata que Meta no cobró no se
 * cumpliría. Compara lo que Meta dice que cobró (`WaMetaCost`, cada noche) con lo estimado en los mismos números y los mismos días: el mes que
 * ya cerró o, si el número es nuevo, el que va corriendo.
 */
final class MetaShare
{
    /** Con menos de esto en dólares, la comparación no dice nada. */
    private const ENOUGH = 1.0;

    public function __construct(private readonly MessageCosts $costs, private readonly ExchangeRates $fx) {}

    /** @return array{month: string, share: float}|null  `share` de 0 a 1; null: todavía no hay con qué comparar */
    public function of(Workspace $workspace, CarbonImmutable $now): ?array
    {
        $month = $now->setTimezone($workspace->timezone ?: 'America/Bogota')->startOfMonth();
        foreach ([$month->subMonthNoOverflow(), $month] as $start) {
            $rows = WaMetaCost::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('month', $start->format('Y-m'))->whereNotNull('cost')->whereNotNull('currency')->get();
            [$charged, $phones, $until] = [0.0, [], $start->addMonthNoOverflow()];
            foreach ($rows as $row) {
                $usd = $this->fx->convert((float) $row->cost, (string) $row->currency, ExchangeRates::BASE, min($start->format('Y-m').'-28', $now->toDateString()));
                if ($usd !== null) {
                    $charged += $usd;
                    $phones[] = $row->phone;
                    $until = $until->min($row->synced_at);
                }
            }
            $estimated = $phones === [] ? 0.0 : $this->estimated($workspace, $phones, $start, $until);
            if ($estimated >= self::ENOUGH) {
                return ['month' => $start->format('Y-m'), 'share' => min(1.0, $charged / $estimated)];
            }
        }

        return null;
    }

    /** @param  non-empty-list<string>  $phones */
    private function estimated(Workspace $workspace, array $phones, CarbonImmutable $from, CarbonImmutable $until): float
    {
        $accounts = ChannelAccount::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('channel', 'whatsapp')->where('provider', 'meta_cloud')->get(['id', 'identity'])
            ->filter(fn (ChannelAccount $a): bool => in_array(ChannelAccount::digits($a->identity), $phones, true))->pluck('id')->all();
        $messages = DB::table('messages as m')->where('m.workspace_id', $workspace->id)->where('m.direction', 'out')->whereIn('m.channel_account_id', $accounts)
            ->whereNotIn('m.source_type', OtherAssistant::ELSEWHERE)->where('m.created_at', '>=', $from->utc())->where('m.created_at', '<', $until->utc());

        return $this->costs->sum($messages, ExchangeRates::BASE)['']['usd'] ?? 0.0;
    }
}
