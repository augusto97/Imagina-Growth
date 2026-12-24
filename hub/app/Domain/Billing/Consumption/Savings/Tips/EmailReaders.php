<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings\Tips;

use App\Domain\Billing\Consumption\Savings\SavingGroups;
use App\Domain\Billing\Consumption\Savings\SavingsPeriod;
use App\Domain\Billing\Consumption\Savings\SavingTip;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Las campañas de WhatsApp que le llegaron a quien ya había leído una campaña por correo en los tres días anteriores (0.94.0) y que en 90 días
 * no tocó ni respondió ninguna de WhatsApp: con el correo bastaba. Las aperturas que hace solo el programa de correo no cuentan
 * (`messages.opened_at`). A quien nunca lee WhatsApp ya lo cuenta el otro consejo (`NeverRead`).
 */
final class EmailReaders implements SavingTip
{
    public function find(SavingsPeriod $period): ?array
    {
        $never = $period->people(SavingGroups::NEVER_READ, SavingGroups::definition(SavingGroups::NEVER_READ));
        $days = SavingGroups::SAME_DAYS;
        $quiet = $period->now->subDays(SavingGroups::QUIET_DAYS)->utc();
        $about = fn (Builder $q, string $as): Builder => $q->selectRaw('1')->from('messages as '.$as)->whereColumn($as.'.workspace_id', 'm.workspace_id')
            ->whereColumn($as.'.contact_id', 'm.contact_id')->where($as.'.direction', 'out');

        return NeverRead::campaigns($period, fn (Builder $q) => $q->whereNotIn('m.contact_id', DB::table($never)->select('contact_id'))
            ->whereExists(fn (Builder $e) => $about($e, 'e')->where('e.channel', 'email')->whereNotNull('e.campaign_id')
                ->where('e.created_at', '>=', $quiet)->where(fn (Builder $seen) => $seen
                ->whereRaw("e.opened_at BETWEEN COALESCE(m.sent_at, m.created_at) - INTERVAL {$days} DAY AND COALESCE(m.sent_at, m.created_at)")
                ->orWhereRaw("e.clicked_at BETWEEN COALESCE(m.sent_at, m.created_at) - INTERVAL {$days} DAY AND COALESCE(m.sent_at, m.created_at)")))
            ->whereNotExists(fn (Builder $w) => $about($w, 'w')->where('w.channel', 'whatsapp')->where('w.created_at', '>=', $quiet)
                ->where(fn (Builder $did) => $did->whereNotNull('w.clicked_at')->orWhereNotNull('w.replied_at'))));
    }
}
