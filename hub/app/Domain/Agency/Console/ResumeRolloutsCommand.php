<?php

declare(strict_types=1);

namespace App\Domain\Agency\Console;

use App\Domain\Agency\Jobs\RolloutClientJob;
use App\Domain\Agency\Models\AgencyRollout;
use App\Domain\Agency\Models\AgencyRolloutClient as Row;
use App\Domain\Agency\Rollout\RolloutEngine;
use App\Domain\Agency\Rollout\RolloutFollow;
use Illuminate\Console\Command;

/**
 * Las mejoras que la agencia llevó a sus clientes, al día (0.94.0): retoma lo que se quedó a la mitad, vuelve a mirar lo que espera a Meta, ve si
 * su equipo ya la publicó o la descartó desde su cuenta y, a los siete días, borra lo que se guardaba para deshacer.
 */
final class ResumeRolloutsCommand extends Command
{
    protected $signature = 'igr:agency:rollouts';

    protected $description = 'Retoma las mejoras de la agencia que se quedaron a la mitad y pone al día las demás';

    public function handle(RolloutEngine $engine, RolloutFollow $follow): int
    {
        $engine->resume();
        $waiting = Row::query()->where('status', Row::WAITING)->whereNull('doing')->where('updated_at', '<', now()->subMinutes(30))->orderBy('updated_at')->limit(100)->get();
        foreach ($waiting as $row) {
            $row->forceFill(['doing' => Row::PUBLISH, 'attempts' => 0])->save();
            RolloutClientJob::dispatch($row->rollout_id, $row->workspace_id);
        }
        $follow->settle(Row::query()->where('status', Row::DRAFT)->whereNull('doing')->where('updated_at', '<', now()->subHour())->orderBy('updated_at')->limit(100)->get(), 20.0, touch: true);
        Row::query()->whereNotNull('before')->where('applied_at', '<', now()->subDays(AgencyRollout::UNDO_DAYS))->whereNull('doing')
            ->whereIn('status', [Row::LIVE, Row::SKIPPED, Row::UNDONE, Row::FAILED])->limit(1000)->toBase()->update(['before' => null]);

        return self::SUCCESS;
    }
}
