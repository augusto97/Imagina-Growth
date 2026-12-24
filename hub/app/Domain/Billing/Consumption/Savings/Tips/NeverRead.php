<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings\Tips;

use App\Domain\Billing\Consumption\Savings\SavingGroups;
use App\Domain\Billing\Consumption\Savings\SavingsPeriod;
use App\Domain\Billing\Consumption\Savings\SavingTip;
use App\Domain\Billing\Consumption\Savings\Tally;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Las campañas de WhatsApp que les llegaron a quienes nunca las leen (0.94.0, `SavingGroups::NEVER_READ`). */
final class NeverRead implements SavingTip
{
    public function find(SavingsPeriod $period): ?array
    {
        $people = $period->people(SavingGroups::NEVER_READ, SavingGroups::definition(SavingGroups::NEVER_READ));

        return self::campaigns($period, fn ($q) => $q->whereIn('m.contact_id', DB::table($people)->select('contact_id')));
    }

    /**
     * Lo que costaron las campañas de WhatsApp de unas personas; sin mandárselas, se ahorra todo.
     *
     * @param  callable(Builder): mixed  $only
     * @return array{messages: int, cost: array{usd: float, local: float|null}, share: float, rates: list<array{country: string, messages: int, from: float, to: float, since: string|null}>, facts: array<string, mixed>}|null
     */
    public static function campaigns(SavingsPeriod $period, callable $only): ?array
    {
        $messages = $period->billed()->whereNotNull('m.campaign_id')->where('m.kind', 'marketing');
        $only($messages);
        $tally = new Tally($period->rates);
        foreach ($period->totals($messages, "''") as $row) {
            $tally->add($row, 'marketing', null);
        }

        return $tally->found(['people' => (clone $messages)->distinct()->count('m.contact_id')]);
    }
}
