<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\WithoutCoupon;

use App\Analytics\Semantic\OrderMoney;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Queries\CampaignReport;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ¿Convino dar el cupón solo a quien lo necesitaba? (0.94.0, docs/diseno/reglas-y-ritmo.md §6). Lo que compró cada grupo contra **su** grupo
 * de control, por persona, en los mismos días que el incremento de la campaña (`CampaignReport::window`), y una conclusión solo si los casos
 * alcanzan:
 *
 * - `wait` todavía faltan días; `no_control` la campaña no apartó a nadie: están las cifras, pero no se sabe si habrían comprado igual;
 *   `few` son pocas personas o pocas compras para concluir.
 * - `worse`: la campaña movió bastante menos a quienes iban sin cupón, y lo que se vendió de menos (`lost`) pasa de lo que se dejó de
 *   regalar. Se dice igual de claro que cuando conviene.
 * - `paid_off`: no se nota que compraran menos. `same`: tampoco, pero no hubo compras y no se dejó de regalar nada.
 *
 * `saved` es lo que se dejó de regalar **de verdad**: el descuento de la campaña sobre la primera compra de cada persona que recibió el
 * mensaje sin cupón (era de un solo uso). La IA no hace ninguna de estas cuentas.
 *
 * @phpstan-type Half array{recipients: int, converted: int, rate: float, revenue_per_recipient: float}
 * @phpstan-type Group array{key: string, treatment: Half, control: Half|null, lift: float|null, ci_low: float|null, ci_high: float|null, significant: bool, incremental_revenue: float|null}
 */
final class CouponNeedReport
{
    /** Menos personas que estas en un grupo, o en su control, no dicen nada. */
    public const MIN_PEOPLE = 20;

    /** Ni menos personas que compraron entre un grupo y su control. */
    public const MIN_BUYERS = 10;

    /**
     * @return array{groups: list<Group>, saved: float, bought: int, given: float, verdict: string, lost: float|null, window_days: int, until: string, complete: bool}|null
     *                                                                                                                                                                      null si la campaña da el cupón a todos o no ha empezado
     */
    public static function for(Workspace $workspace, Campaign $campaign): ?array
    {
        if (! CouponNeed::enabled($campaign) || $campaign->started_at === null) {
            return null;
        }
        ['days' => $days, 'from' => $from, 'to' => $to] = CampaignReport::window($workspace, $campaign);
        $rows = self::bought($workspace, $campaign, $from, $to)->groupBy('r.coupon_group', 'r.is_holdout')
            ->selectRaw('r.coupon_group, r.is_holdout, COUNT(DISTINCT r.contact_id) AS people, COUNT(DISTINCT o.contact_id) AS bought, COALESCE(SUM(o.total_ws), 0) AS revenue')->get();
        $groups = [];
        foreach ([CouponNeed::PLAIN, CouponNeed::COUPON] as $key) {
            $half = fn (bool $control): array => [(int) (($row = $rows->first(fn ($r): bool => $r->coupon_group === $key && (bool) $r->is_holdout === $control))->people ?? 0), (int) ($row->bought ?? 0), (float) ($row->revenue ?? 0)];
            $groups[$key] = self::group($key, $half(false), $half(true));
        }
        ['saved' => $saved, 'bought' => $bought] = self::saved($workspace, $campaign, $from, $to);
        $complete = $to->lessThanOrEqualTo(CarbonImmutable::now());
        [$verdict, $lost] = self::verdict($groups[CouponNeed::PLAIN], $groups[CouponNeed::COUPON], $saved, $complete);

        return [
            'groups' => array_values($groups),
            'saved' => $saved,
            'bought' => $bought,
            'given' => self::given($workspace, $campaign),
            'verdict' => $verdict,
            'lost' => $lost,
            'window_days' => $days,
            'until' => $to->toIso8601String(),
            'complete' => $complete,
        ];
    }

    /** Cada persona de la lista con lo que compró en esos días: la misma cuenta del incremento de la campaña. */
    private static function bought(Workspace $workspace, Campaign $campaign, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table('campaign_recipients as r')
            ->leftJoin('orders as o', function ($j) use ($workspace, $from, $to) {
                $j->on('o.contact_id', '=', 'r.contact_id')->where('o.workspace_id', $workspace->id)
                    ->where('o.is_paid', true)->where('o.created_at', '>=', $from)->where('o.created_at', '<', $to);
            })
            ->where('r.workspace_id', $workspace->id)->where('r.campaign_id', $campaign->id)->whereNotNull('r.coupon_group');
    }

    /**
     * @param  array{0: int, 1: int, 2: float}  $got  personas, cuántas compraron y cuánto
     * @param  array{0: int, 1: int, 2: float}  $control
     * @return Group
     */
    private static function group(string $key, array $got, array $control): array
    {
        if ($got[0] > 0 && $control[0] > 0) {
            ['treatment' => $treatment, 'control' => $against, 'lift' => $lift, 'ci_low' => $low, 'ci_high' => $high, 'significant' => $significant, 'incremental_revenue' => $revenue]
                = CampaignReport::compare(...$got, nC: $control[0], convC: $control[1], revC: $control[2]);

            return ['key' => $key, 'treatment' => $treatment, 'control' => $against, 'lift' => $lift, 'ci_low' => $low, 'ci_high' => $high, 'significant' => $significant, 'incremental_revenue' => $revenue];
        }

        return [
            'key' => $key,
            'treatment' => ['recipients' => $got[0], 'converted' => $got[1], 'rate' => $got[0] > 0 ? round($got[1] / $got[0], 4) : 0.0, 'revenue_per_recipient' => $got[0] > 0 ? round($got[2] / $got[0], 2) : 0.0],
            'control' => null, 'lift' => null, 'ci_low' => null, 'ci_high' => null, 'significant' => false, 'incremental_revenue' => null,
        ];
    }

    /**
     * @param  Group  $plain
     * @param  Group  $coupon
     * @return array{0: string, 1: float|null} la conclusión y, si les fue peor, lo que se vendió de menos
     */
    private static function verdict(array $plain, array $coupon, float $saved, bool $complete): array
    {
        if (! $complete) {
            return ['wait', null];
        }
        if ($plain['control'] === null || $coupon['control'] === null) {
            return [$plain['control'] === null && $coupon['control'] === null ? 'no_control' : 'few', null];
        }
        foreach ([$plain, $coupon] as $g) {
            if (min($g['treatment']['recipients'], $g['control']['recipients']) < self::MIN_PEOPLE || $g['treatment']['converted'] + $g['control']['converted'] < self::MIN_BUYERS) {
                return ['few', null];
            }
        }
        // Cuánto más movió la campaña a los del cupón que a los otros, y si es más que la casualidad.
        $margin = sqrt((($plain['ci_high'] - $plain['ci_low']) / 2) ** 2 + (($coupon['ci_high'] - $coupon['ci_low']) / 2) ** 2);
        $perPerson = fn (array $g): float => $g['treatment']['revenue_per_recipient'] - $g['control']['revenue_per_recipient'];
        $lost = round(($perPerson($coupon) - $perPerson($plain)) * $plain['treatment']['recipients'], 2);
        if ($margin < $coupon['lift'] - $plain['lift'] && $lost > $saved) {
            return ['worse', $lost];
        }

        return [$saved > 0 ? 'paid_off' : 'same', null];
    }

    /**
     * El descuento que se habría dado en la primera compra de cada persona a la que le llegó el mensaje sin cupón.
     *
     * @return array{saved: float, bought: int}
     */
    private static function saved(Workspace $workspace, Campaign $campaign, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $amount = OrderMoney::sql('CASE WHEN o.subtotal > 0 THEN o.subtotal ELSE GREATEST(o.total - o.shipping - o.tax, 0) END', 'o');
        $orders = self::bought($workspace, $campaign, $from, $to)->where('r.coupon_group', CouponNeed::PLAIN)->where('r.is_holdout', false)->where('r.status', 'sent')->whereNotNull('o.id')
            ->selectRaw("o.contact_id, o.discount, o.coupon_codes, {$amount} AS amount, ".OrderMoney::sql('o.shipping', 'o').' AS shipping, ROW_NUMBER() OVER (PARTITION BY o.contact_id ORDER BY o.created_at, o.id) AS nth');
        $saved = 0.0;
        $bought = 0;
        foreach (DB::query()->fromSub($orders, 'f')->where('f.nth', 1)->get() as $order) {
            $bought++;
            // Si compró con otro descuento, ese ya se le dio.
            $full = (float) $order->discount <= 0 && (json_decode((string) $order->coupon_codes, true) ?: []) === [];
            $saved += $full ? (CampaignCoupon::worth($campaign->coupon ?? [], $order->amount !== null ? (float) $order->amount : null, $order->shipping !== null ? (float) $order->shipping : null) ?? 0.0) : 0.0;
        }

        return ['saved' => round($saved, 2), 'bought' => $bought];
    }

    /** Lo que se descontó en los pedidos que usaron un cupón de la campaña. */
    private static function given(Workspace $workspace, Campaign $campaign): float
    {
        return round((float) DB::table('coupons_issued as c')->join('orders as o', 'o.id', '=', 'c.redeemed_order_id')->where('c.workspace_id', $workspace->id)->where('o.workspace_id', $workspace->id)
            ->where('c.source_type', 'campaign')->where('c.source_id', $campaign->id)->where('o.is_paid', true)->sum(DB::raw(OrderMoney::sql('o.discount', 'o'))), 2);
    }
}
