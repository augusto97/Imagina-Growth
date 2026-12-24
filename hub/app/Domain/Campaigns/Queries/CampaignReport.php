<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Queries;

use App\Analytics\Ch;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Campaigns\WithoutCoupon\CouponNeedReport;
use App\Domain\Messaging\Queries\MessageCosts;
use App\Domain\Messaging\Queries\ReplySales;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reporte de una campaña (modulos.md M10): entrega, interacción, ingresos
 * atribuidos e incremento frente al grupo de control.
 *
 * - Aperturas: solo las reales (`message.opened` con `is_mpp = false` en
 *   ClickHouse); sin ClickHouse, la columna `opened_at`.
 * - Ingresos: pedidos pagados con `attributed_campaign_id` (los atribuye
 *   AttributeOrder por clic en el mensaje), con la regla de MoneyGenerated (`forSources`, 0.28.0): sin cancelados ni
 *   reembolsados y cada pedido una sola vez, así coincide con Resultados.
 * - Respuestas (0.28.0, M6): quiénes respondieron en su chat y lo que se vendió después ahí (ReplySales).
 * - Incremento: conversión (pedido pagado en los N días de la ventana de
 *   atribución desde el inicio) de los destinatarios frente al grupo de control,
 *   con intervalo de confianza del 95% (aproximación normal). Es por intención de
 *   tratar: cuentan todos los asignados, aunque la política no les haya enviado.
 * - Costo (F11, estimado): lo que cobra el proveedor por los mensajes de la campaña en la moneda del espacio de
 *   trabajo (MessageCosts), con el retorno (ingresos ÷ costo) y el costo por venta. Los mensajes de más de 24 meses
 *   se suman desde el archivo agregado (`message_archive_daily`).
 */
final class CampaignReport
{
    public function __construct(private readonly MessageCosts $costs, private readonly MoneyGenerated $money, private readonly ReplySales $replies) {}

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, Campaign $campaign): array
    {
        $recipients = CampaignRecipient::query()->where('campaign_id', $campaign->id)
            ->selectRaw('status, is_holdout, coupon_group, COUNT(*) AS n')->groupBy('status', 'is_holdout', 'coupon_group')->get();
        $byStatus = [];
        $holdout = 0;
        $total = 0;
        foreach ($recipients as $row) {
            $n = (int) $row->getAttribute('n');
            $total += $n;
            $holdout += $row->getAttribute('is_holdout') ? $n : 0;
            $status = (string) $row->getAttribute('status');
            // Quienes esperan que Meta deje salir el mensaje sin cupón no esperan a la ganadora de la prueba A/B (0.94.0).
            $status = $status === CampaignRecipient::HELD && $row->getAttribute('coupon_group') === CouponNeed::PLAIN ? CouponNeed::PLAIN : $status;
            $byStatus[$status] = ($byStatus[$status] ?? 0) + $n;
        }
        // Lo que ya se preparó pero sigue en la fila no cuenta como enviado (0.75.0).
        $waiting = CampaignSender::waiting((string) $campaign->id)->count();
        if ($waiting > 0) {
            $byStatus[CampaignRecipient::SENT] = max(0, ($byStatus[CampaignRecipient::SENT] ?? 0) - $waiting);
            $byStatus['queued'] = $waiting;
        }
        $reasons = CampaignRecipient::query()->where('campaign_id', $campaign->id)
            // Quienes quedaron por fuera también dicen por qué: hora límite (0.78.0), grupo de control, cancelada o unida con otro perfil (0.84.0).
            ->whereIn('status', [CampaignRecipient::DENIED, CampaignRecipient::DEFERRED, CampaignRecipient::FAILED, CampaignRecipient::SKIPPED])->whereNotNull('reason')
            ->selectRaw('status, reason, COUNT(*) AS n')->groupBy('status', 'reason')->get()
            ->map(fn ($r) => ['status' => (string) $r->getAttribute('status'), 'reason' => (string) $r->getAttribute('reason'), 'count' => (int) $r->getAttribute('n')])->values()->all();

        $messages = DB::table('messages')->where('workspace_id', $workspace->id)->where('campaign_id', $campaign->id)
            ->selectRaw("COUNT(*) AS queued,
                SUM(CASE WHEN sent_at IS NOT NULL OR status IN ('sent','delivered','read') THEN 1 ELSE 0 END) AS sent,
                SUM(CASE WHEN delivered_at IS NOT NULL OR status IN ('delivered','read') THEN 1 ELSE 0 END) AS delivered,
                SUM(CASE WHEN read_at IS NOT NULL THEN 1 ELSE 0 END) AS read_count,
                SUM(CASE WHEN opened_at IS NOT NULL THEN 1 ELSE 0 END) AS opened_column,
                SUM(CASE WHEN clicked_at IS NOT NULL THEN 1 ELSE 0 END) AS clicked,
                SUM(CASE WHEN status IN ('failed','bounced') THEN 1 ELSE 0 END) AS failed")
            ->first();
        // Lo que ya pasó al archivo agregado (R14).
        $archived = DB::table('message_archive_daily')->where('workspace_id', $workspace->id)->where('campaign_id', $campaign->id)->where('direction', 'out')
            ->selectRaw('SUM(total) AS queued, SUM(sent) AS sent, SUM(delivered) AS delivered, SUM(read_count) AS read_count, SUM(opened) AS opened_column,
                SUM(clicked) AS clicked, SUM(failed) + SUM(bounced) AS failed')
            ->first();
        $count = fn (string $k) => (int) ($messages->{$k} ?? 0) + (int) ($archived->{$k} ?? 0);
        $events = $this->events($workspace, $campaign);
        // Las ventas con la regla de MoneyGenerated (la de Resultados): cada pedido una sola vez (M6).
        $sold = $this->money->forSources($workspace, 'campaigns', [(string) $campaign->id])[(string) $campaign->id] ?? ['revenue' => '0.00', 'orders' => 0];
        $replies = $this->replies->handle($workspace, 'campaign', [(string) $campaign->id]);
        $replied = $replies['sources'][(string) $campaign->id] ?? ['replied' => 0, 'chat_sales' => ['revenue' => '0.00', 'orders' => 0]];
        $currency = $workspace->currency ?: 'USD';
        $cost = MessageCosts::merge(
            $this->costs->sum(DB::table('messages as m')->where('m.workspace_id', $workspace->id)->where('m.campaign_id', $campaign->id)->where('m.direction', 'out'), $currency),
            $this->costs->sum(DB::table('message_archive_daily as m')->where('m.workspace_id', $workspace->id)->where('m.campaign_id', $campaign->id)->where('m.direction', 'out'), $currency, null, true),
        );
        $revenue = round((float) $sold['revenue'], 2);

        $sent = $count('sent');
        $clicked = $count('clicked');
        $opened = $events['opened'] ?? $count('opened_column');

        return [
            'currency' => $workspace->currency,
            'recipients' => ['total' => $total, 'holdout' => $holdout, 'by_status' => $byStatus, 'reasons' => $reasons],
            'progress' => app(CampaignProgress::class)->handle($workspace, [$campaign])[(string) $campaign->id] ?? null,
            'delivery' => [
                'queued' => $count('queued'),
                'sent' => $sent,
                'delivered' => $count('delivered'),
                'read' => $count('read_count'),
                'opened' => $opened,
                'opened_excludes_mpp' => isset($events['opened']),
                'clicked' => $clicked,
                'unsubscribed' => $events['unsubscribed'] ?? 0,
                'failed' => $count('failed'),
                'click_rate' => $sent > 0 ? round($clicked / $sent, 4) : null,
            ],
            'revenue' => ['orders' => $sold['orders'], 'total' => $revenue],
            // Cupón único por persona (0.34.0): cuántos se crearon y cuántos se usaron en un pedido.
            'coupons' => CampaignCoupon::enabled($campaign) ? self::coupons($workspace, $campaign) : null,
            // El cupón solo para quien lo necesita (0.94.0): cada grupo contra su control, y si convino.
            'coupon_need' => CouponNeedReport::for($workspace, $campaign),
            // Quiénes respondieron en su chat y lo que se vendió después ahí (ReplySales, M6).
            'replies' => ['replied' => $replied['replied'], 'chat_sales' => $replied['chat_sales'], 'window_days' => $replies['window_days']],
            'cost' => MessageCosts::returns($cost[''] ?? null, $revenue, $sold['orders']) + ['meta' => $this->costs->meta($currency)],
            'variants' => VariantScores::for($campaign),
            'winner_variant' => $campaign->winner_variant,
            // Cómo quedó la prueba (0.78.0): `winner`, `tie` (con las que empataron) o `no_data`; null en las de antes.
            'ab_outcome' => $campaign->stats['ab']['outcome'] ?? null,
            'ab_tied' => $campaign->stats['ab']['tied'] ?? [],
            'uplift' => $this->uplift($workspace, $campaign),
        ];
    }

    /**
     * Aperturas reales y bajas desde ClickHouse.
     *
     * @return array{opened?: int, unsubscribed?: int}
     */
    private function events(Workspace $workspace, Campaign $campaign): array
    {
        try {
            $rows = Ch::forWorkspace($workspace)->select(
                "SELECT event, uniqExact(toString(properties.message_id)) AS n FROM events
                 WHERE workspace_id = {workspace_id:UInt32} AND event IN ('message.opened', 'message.unsubscribed')
                   AND toString(properties.campaign_id) = {campaign:String}
                   AND NOT (event = 'message.opened' AND toString(properties.is_mpp) = 'true')
                 GROUP BY event",
                ['campaign' => $campaign->id],
            );
        } catch (Throwable) {
            return [];
        }
        $out = ['opened' => 0, 'unsubscribed' => 0];
        foreach ($rows as $row) {
            $out[$row['event'] === 'message.opened' ? 'opened' : 'unsubscribed'] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * Incremento frente al grupo de control (null si no hay control o no empezó).
     *
     * @return array<string, mixed>|null
     */
    private function uplift(Workspace $workspace, Campaign $campaign): ?array
    {
        if ($campaign->holdout_pct <= 0 || $campaign->started_at === null) {
            return null;
        }
        ['days' => $days, 'from' => $from, 'to' => $to] = self::window($workspace, $campaign);
        $groups = DB::table('campaign_recipients as r')
            ->leftJoin('orders as o', function ($j) use ($workspace, $from, $to) {
                $j->on('o.contact_id', '=', 'r.contact_id')->where('o.workspace_id', $workspace->id)
                    ->where('o.is_paid', true)->where('o.created_at', '>=', $from)->where('o.created_at', '<', $to);
            })
            ->where('r.campaign_id', $campaign->id)
            ->groupBy('r.is_holdout')
            ->selectRaw('r.is_holdout, COUNT(DISTINCT r.contact_id) AS n, COUNT(DISTINCT o.contact_id) AS converted, COALESCE(SUM(o.total_ws), 0) AS revenue')
            ->get()->keyBy(fn ($r) => (int) $r->is_holdout);
        $t = $groups->get(0);
        $c = $groups->get(1);
        if ($t === null || $c === null || (int) $c->n === 0 || (int) $t->n === 0) {
            return null;
        }

        return self::compare((int) $t->n, (int) $t->converted, (float) $t->revenue, (int) $c->n, (int) $c->converted, (float) $c->revenue) + [
            'window_days' => $days,
            'complete' => $to->lessThanOrEqualTo(CarbonImmutable::now()),
        ];
    }

    /**
     * Desde cuándo y hasta cuándo se miran las compras: los días de atribución desde que empezó. Si sale por tandas (0.93.0) cuentan
     * desde que salió la última: a quien le llegó el quinto día también se le dan sus días para comprar.
     *
     * @return array{days: int, from: CarbonImmutable, to: CarbonImmutable}
     */
    public static function window(Workspace $workspace, Campaign $campaign): array
    {
        $days = max(1, (int) $workspace->setting('attribution.click_days', 5));
        $from = CarbonImmutable::instance($campaign->started_at ?? now());
        $last = $campaign->pace === null ? $from : CarbonImmutable::instance($campaign->finished_at ?? now());

        return ['days' => $days, 'from' => $from, 'to' => $last->addDays($days)];
    }

    /**
     * Diferencia de conversión con IC del 95% (normal) e ingreso por destinatario.
     *
     * @return array{treatment: array{recipients: int, converted: int, rate: float, revenue_per_recipient: float}, control: array{recipients: int, converted: int, rate: float, revenue_per_recipient: float},
     *     lift: float, lift_relative: float|null, ci_low: float, ci_high: float, significant: bool, incremental_revenue: float}
     */
    public static function compare(int $nT, int $convT, float $revT, int $nC, int $convC, float $revC): array
    {
        $pT = $convT / $nT;
        $pC = $convC / $nC;
        $diff = $pT - $pC;
        $se = sqrt(($pT * (1 - $pT)) / $nT + ($pC * (1 - $pC)) / $nC);
        $low = $diff - 1.96 * $se;
        $high = $diff + 1.96 * $se;

        return [
            'treatment' => ['recipients' => $nT, 'converted' => $convT, 'rate' => round($pT, 4), 'revenue_per_recipient' => round($revT / $nT, 2)],
            'control' => ['recipients' => $nC, 'converted' => $convC, 'rate' => round($pC, 4), 'revenue_per_recipient' => round($revC / $nC, 2)],
            'lift' => round($diff, 4),
            'lift_relative' => $pC > 0 ? round($diff / $pC, 4) : null,
            'ci_low' => round($low, 4),
            'ci_high' => round($high, 4),
            'significant' => $low > 0 || $high < 0,
            'incremental_revenue' => round(($revT / $nT - $revC / $nC) * $nT, 2),
        ];
    }

    /** @return array{issued: int, redeemed: int} */
    private static function coupons(Workspace $workspace, Campaign $campaign): array
    {
        $row = DB::table('coupons_issued')->where('workspace_id', $workspace->id)->where('source_type', 'campaign')->where('source_id', $campaign->id)
            ->selectRaw("SUM(CASE WHEN status IN ('active', 'redeemed', 'expired') THEN 1 ELSE 0 END) AS issued, SUM(CASE WHEN redeemed_at IS NOT NULL OR status = 'redeemed' THEN 1 ELSE 0 END) AS redeemed")
            ->first();

        return ['issued' => (int) ($row->issued ?? 0), 'redeemed' => (int) ($row->redeemed ?? 0)];
    }
}
