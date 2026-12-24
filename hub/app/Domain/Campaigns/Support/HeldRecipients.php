<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Support;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Suelta a quienes esperaban (`held`), por lotes y con una escritura por hora de envío (0.84.0): cada uno queda listo a su hora, dentro de
 * la ventana de su país. Solo toca a los que siguen en espera, así una campaña cancelada en ese instante no revive; y si se corta, la
 * vuelta siguiente sigue con los que faltan. La usan la prueba A/B al elegir la ganadora y, desde la 0.94.0, el mensaje sin cupón cuando
 * Meta lo aprueba.
 */
final class HeldRecipients
{
    private const CHUNK = 1000;

    /**
     * @param  Closure(Builder): mixed  $which  a quiénes (alias `r`)
     * @param  array<string, mixed>  $changes  lo que cambia en ellos además de su hora
     * @return int a cuántas personas soltó
     */
    public static function release(Workspace $workspace, Campaign $campaign, CarbonImmutable $now, Closure $which, array $changes = []): int
    {
        $released = 0;
        DB::table('campaign_recipients as r')->leftJoin('contacts as c', 'c.id', '=', 'r.contact_id')
            ->where('r.workspace_id', $workspace->id)->where('r.campaign_id', $campaign->id)->where('r.status', CampaignRecipient::HELD)->where($which)
            ->select(['r.id', 'c.country', 'c.timezone', 'c.preferred_hour'])
            ->chunkById(self::CHUNK, function ($held) use ($workspace, $campaign, $now, $changes, &$released): void {
                $hours = [];
                $at = [];
                foreach ($held as $r) {
                    $hour = $hours[$r->country.'|'.$r->timezone.'|'.$r->preferred_hour] ??= SendSchedule::forContact($campaign, $workspace, $r->country, $r->timezone,
                        $r->preferred_hour !== null ? (int) $r->preferred_hour : null, $now)->toDateTimeString();
                    $at[$hour][] = $r->id;
                }
                foreach ($at as $hour => $ids) {
                    $released += DB::table('campaign_recipients')->where('workspace_id', $workspace->id)->whereIn('id', $ids)->where('status', CampaignRecipient::HELD)
                        ->update($changes + ['status' => CampaignRecipient::PENDING, 'reason' => null, 'scheduled_for' => $hour, 'updated_at' => now()]);
                }
            }, 'r.id', 'id');

        return $released;
    }
}
