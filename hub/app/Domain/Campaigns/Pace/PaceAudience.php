<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Pace;

use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Support\SendSchedule;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A quiénes les falta la campaña, por grupos (0.93.0): el país y la zona, desde cuándo les toca y cuántos son. Es lo que recorre
 * `PaceForecast` para decir cuándo termina.
 *
 * - Mientras no ha empezado, los de la última revisión (a quienes de verdad les llega, `ReviewCampaign`) o, si todavía no hay una, los que
 *   aceptaron recibir promociones por ese canal, sin el grupo de control.
 * - Cuando ya sale, los que siguen en su lista, y nunca más de los que la revisión dijo que la reciben: la misma cuenta de «Van 200 de 5.000».
 *   Quienes esperan a que Meta apruebe el mensaje sin cupón no se cuentan: nadie sabe cuándo será (`WithoutCoupon\PlainGroup`).
 *
 * @phpstan-type Group array{country: string, timezone: string|null, at: CarbonImmutable, people: int, held: bool, plain: bool}
 */
final class PaceAudience
{
    public function __construct(private readonly AudienceQuery $audience) {}

    /**
     * `held`: los que esperan la versión ganadora de la prueba A/B. `plain`: los del mensaje sin cupón, que no entran en esa prueba.
     *
     * @return array{groups: list<Group>, people: int, estimated: bool}
     */
    public function left(Workspace $workspace, Campaign $campaign, CarbonImmutable $now): array
    {
        if ($campaign->started_at !== null) {
            return self::packed($this->onList($campaign, $now), false);
        }
        if (is_array($campaign->compliance_check['waves'] ?? null)) {
            return self::reviewed($workspace, $campaign, $campaign->compliance_check, $now);
        }

        return self::packed(self::sampled($campaign, $this->accepted($workspace, $campaign, $now)), true);
    }

    /**
     * Los de una revisión: `waves` es cuántas personas hay por país, zona y desde cuándo les puede llegar (`moment`).
     *
     * @param  array<string, mixed>  $compliance
     * @return array{groups: list<Group>, people: int, estimated: bool}
     */
    public static function reviewed(Workspace $workspace, Campaign $campaign, array $compliance, CarbonImmutable $now): array
    {
        $groups = [];
        foreach ((array) ($compliance['waves'] ?? []) as $wave => $people) {
            [$country, $timezone, $at] = explode('|', (string) $wave) + ['', '', ''];
            $groups[] = self::group($workspace, $campaign, $country, $timezone, null, (int) $people, $now, $at === '' ? null : CarbonImmutable::createFromTimestampUTC((int) $at));
        }

        return self::packed(self::sampled($campaign, $groups, $compliance['coupon_split'] ?? null), (bool) ($compliance['estimated'] ?? false));
    }

    /** Desde cuándo le puede llegar a alguien, para juntarlo con los demás: vacío si ya, su minuto o, si es una hora cualquiera, la siguiente en punto. */
    public static function moment(CarbonImmutable $at, CarbonImmutable $now): string
    {
        $t = $at->getTimestamp();

        return $t <= $now->getTimestamp() ? '' : (string) ($t % 60 === 0 ? $t : intdiv($t + 3599, 3600) * 3600);
    }

    /** @return list<Group> los que aceptaron promociones por el canal, sin el grupo de control */
    private function accepted(Workspace $workspace, Campaign $campaign, CarbonImmutable $now): array
    {
        if (! AudienceQuery::isDefined($campaign->audience ?? [])) {
            return [];
        }
        $best = $campaign->send_mode === 'best_time';
        $rows = $this->audience->query($workspace, $campaign->audience ?? [])
            ->whereExists(fn ($s) => $s->from('contact_consents as cr')->whereColumn('cr.contact_id', 'c.id')->where('cr.workspace_id', $workspace->id)
                ->where('cr.channel', $campaign->channel)->where('cr.purpose', 'marketing')->where('cr.status', 'granted'))
            ->selectRaw('c.country AS country, c.timezone AS timezone, '.($best ? 'c.preferred_hour' : 'NULL').' AS hour, COUNT(*) AS n')
            ->groupBy('country', 'timezone', 'hour')->get();
        $counts = [];
        foreach ($rows as $i => $row) {
            $counts[$i] = (int) $row->n;
        }
        // El grupo de control no recibe: se quita de cada parte sin que la suma se corra.
        $receives = self::share($counts, (int) round(array_sum($counts) * (100 - $campaign->holdout_pct) / 100));
        $groups = [];
        foreach ($rows as $i => $row) {
            $groups[] = self::group($workspace, $campaign, $row->country !== null ? (string) $row->country : null, $row->timezone !== null ? (string) $row->timezone : null,
                $row->hour !== null ? (int) $row->hour : null, $receives[$i] ?? 0, $now);
        }

        return $groups;
    }

    /** @return Group */
    private static function group(Workspace $workspace, Campaign $campaign, ?string $country, ?string $timezone, ?int $hour, int $people, CarbonImmutable $now, ?CarbonImmutable $at = null): array
    {
        return [
            'country' => strtoupper($country ?: ($workspace->country ?: 'CO')),
            'timezone' => $timezone !== null && $timezone !== '' ? $timezone : null,
            'at' => $at !== null && $at->greaterThan($now) ? $at : SendSchedule::forContact($campaign, $workspace, $country, $timezone, $hour, $now),
            'people' => $people,
            'held' => false,
            'plain' => false,
        ];
    }

    /**
     * Con prueba A/B, la parte de cada grupo que va en la muestra, la que espera a la versión ganadora y la que recibe el mensaje sin cupón
     * (según la revisión, `$split`): esa no entra en la prueba.
     *
     * @param  list<Group>  $groups
     * @param  array<string, mixed>|null  $split
     * @return list<Group>
     */
    private static function sampled(Campaign $campaign, array $groups, ?array $split = null): array
    {
        if (! $campaign->hasAbTest()) {
            return $groups;
        }
        $counts = array_column($groups, 'people');
        $share = CouponNeed::enabled($campaign) && ($split['people'] ?? 0) > 0 ? $split['plain'] / $split['people'] : 0;
        $plain = self::share($counts, (int) round(array_sum($counts) * $share));
        $tested = array_map(fn (int $all, int $out): int => $all - $out, $counts, $plain);
        $sample = self::share($tested, (int) round(array_sum($tested) * max(1, min(100, (int) ($campaign->ab_config['sample_pct'] ?? 20))) / 100));
        $out = [];
        foreach ($groups as $i => $g) {
            $out[] = ['people' => $sample[$i]] + $g;
            $out[] = ['people' => $plain[$i], 'plain' => true] + $g;
            $out[] = ['people' => $tested[$i] - $sample[$i], 'held' => true] + $g;
        }

        return $out;
    }

    /** @return list<Group> los que siguen en la lista de una campaña que ya empezó */
    private function onList(Campaign $campaign, CarbonImmutable $now): array
    {
        $rows = DB::table('campaign_recipients as r')->leftJoin('contacts as c', 'c.id', '=', 'r.contact_id')
            ->where('r.workspace_id', $campaign->workspace_id)->where('r.campaign_id', $campaign->id)->where('r.is_holdout', false)
            ->whereIn('r.status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED, CampaignRecipient::HELD])
            ->selectRaw("c.country AS country, c.timezone AS timezone, r.status = 'held' AS held, COALESCE(r.coupon_group, '') = ? AS plain, CASE WHEN r.scheduled_for > ? THEN r.scheduled_for END AS at, COUNT(*) AS n", [CouponNeed::PLAIN, $now->utc()])
            ->groupBy('country', 'timezone', 'held', 'plain', 'at')->get();
        $groups = [];
        $waiting = 0; // esperan a que Meta apruebe el mensaje sin cupón
        foreach ($rows as $row) {
            if ($row->held && $row->plain) {
                $waiting += (int) $row->n;

                continue;
            }
            $groups[] = [
                'country' => strtoupper((string) ($row->country ?: 'CO')),
                'timezone' => $row->timezone !== null && $row->timezone !== '' ? (string) $row->timezone : null,
                'at' => $row->at !== null ? CarbonImmutable::parse((string) $row->at, 'UTC') : $now,
                'people' => (int) $row->n,
                'held' => (bool) $row->held,
                'plain' => (bool) $row->plain,
            ];
        }
        // La lista tiene a todos los elegidos; la revisión ya sabe a cuántos sí se les puede escribir.
        $check = $campaign->compliance_check ?? [];
        $will = is_array($check['waves'] ?? null) ? array_sum($check['waves']) : ($check['will_receive'] ?? null);
        $counts = array_column($groups, 'people');
        $left = $will === null ? 0 : (int) $will - $waiting - DB::table('messages')->where('workspace_id', $campaign->workspace_id)->where('campaign_id', $campaign->id)->count();
        $shares = $left > 0 && $left < array_sum($counts) ? self::share($counts, $left) : $counts;

        return array_values(array_map(fn (array $g, int $people): array => ['people' => $people] + $g, $groups, $shares));
    }

    /**
     * Reparte `$total` entre los grupos en proporción, sin que la suma se corra por el redondeo.
     *
     * @param  array<int, int>  $counts
     * @return array<int, int>
     */
    private static function share(array $counts, int $total): array
    {
        $sum = array_sum($counts);
        if ($sum === 0 || $sum === $total) {
            return $counts;
        }
        $out = [];
        $given = $seen = 0;
        foreach ($counts as $i => $n) {
            $seen += $n;
            $upTo = (int) round($seen * $total / $sum);
            $out[$i] = $upTo - $given;
            $given = $upTo;
        }

        return $out;
    }

    /**
     * @param  list<Group>  $groups
     * @return array{groups: list<Group>, people: int, estimated: bool}
     */
    private static function packed(array $groups, bool $estimated): array
    {
        $groups = array_values(array_filter($groups, fn (array $g): bool => $g['people'] > 0));
        usort($groups, fn (array $a, array $b): int => [$a['at']->getTimestamp(), $b['people']] <=> [$b['at']->getTimestamp(), $a['people']]);

        return ['groups' => $groups, 'people' => array_sum(array_column($groups, 'people')), 'estimated' => $estimated];
    }
}
