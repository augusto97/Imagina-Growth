<?php

declare(strict_types=1);

namespace App\Domain\Referrals\Queries;

use App\Domain\Commerce\Models\Order;
use App\Domain\Referrals\Models\Affiliate;
use App\Domain\Referrals\Models\AffiliateConversion;
use App\Domain\Referrals\Support\MoneyLabel;
use App\Domain\Referrals\Support\Programs;
use App\Domain\Referrals\Support\ProgramSettings;
use App\Domain\Referrals\Support\ReferralCodes;
use App\Domain\Referrals\Support\UniqueCodes;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;

/**
 * Datos del panel del creador: sus ventas y comisiones por estado, sus enlaces,
 * cupones y material, sus campañas y los últimos pedidos (sin datos del comprador).
 * Debe correr dentro del contexto del espacio de trabajo.
 */
final class CreatorPortalData
{
    public function __construct(private readonly Programs $programs) {}

    /** @return array<string, mixed> */
    public function for(Workspace $workspace, Affiliate $affiliate): array
    {
        $money = fn (?string $v) => MoneyLabel::format($v ?? '0', $workspace->currency, $workspace->locale);
        // Los totales suman todas sus ventas (0.81.0); antes solo las últimas 1.000. En la lista van las 50 más recientes.
        $live = fn () => AffiliateConversion::query()->where('affiliate_conversions.affiliate_id', $affiliate->id)->where('affiliate_conversions.status', '!=', 'void');
        $totals = $live()->selectRaw("COUNT(*) AS orders, SUM(amount_ws) AS revenue, SUM(CASE WHEN status = 'pending' THEN commission_ws ELSE 0 END) AS pending,
            SUM(CASE WHEN status = 'approved' THEN commission_ws ELSE 0 END) AS approved, SUM(CASE WHEN status = 'paid' THEN commission_ws ELSE 0 END) AS paid")->toBase()->first();
        $total = fn (string $key) => $money(Decimal::of((string) ($totals->{$key} ?? '0')));
        $conversions = AffiliateConversion::query()->where('affiliate_id', $affiliate->id)->orderByDesc('created_at')->limit(50)->get();
        $orders = Order::query()->whereIn('id', $conversions->pluck('order_id')->all())->get(['id', 'number', 'external_id', 'created_at'])->keyBy('id');

        $statusLabels = ['pending' => __('Por aprobar'), 'approved' => __('Aprobada'), 'paid' => __('Pagada'), 'void' => __('Anulada')];
        $tz = $workspace->timezone ?: 'America/Bogota';
        $rows = [];
        foreach ($conversions as $c) {
            $order = $orders->get($c->order_id);
            $rows[] = [
                'date' => CarbonImmutable::instance($order->created_at ?? $c->created_at ?? now())->setTimezone($tz)->format('d/m/Y'),
                'number' => (string) ($order?->getAttribute('number') ?: $order?->external_id ?: '—'),
                'via' => $c->via === 'coupon' ? __('Cupón') : __('Enlace'),
                'amount' => $money($c->amount_ws),
                'commission' => $money($c->commission_ws),
                'status' => $c->status,
                'status_label' => $statusLabels[$c->status] ?? $c->status,
            ];
        }

        // Por campaña del enlace; una venta sin campaña cuenta por cómo llegó (cupón o enlace).
        $campaign = "NULLIF(NULLIF(JSON_VALUE(o.utm_last, '$.campaign'), ''), 'null')";
        $campaigns = $live()->leftJoin('orders as o', fn ($join) => $join->on('o.id', '=', 'affiliate_conversions.order_id')->on('o.workspace_id', '=', 'affiliate_conversions.workspace_id'))
            ->selectRaw("{$campaign} AS campaign, CASE WHEN {$campaign} IS NULL THEN affiliate_conversions.via ELSE '' END AS how, COUNT(*) AS orders,
                SUM(affiliate_conversions.amount_ws) AS revenue, SUM(affiliate_conversions.commission_ws) AS commission")
            ->groupBy('campaign', 'how')->orderByDesc('revenue')->limit(10)->toBase()->get();

        $sites = Site::query()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('created_at')->get();
        $settings = $this->programs->settings();

        return [
            'brand' => $workspace->name,
            'name' => $affiliate->name,
            'commissionLabel' => self::commissionLabel($affiliate, $workspace),
            'returnDays' => $settings?->returnDays() ?? (int) ProgramSettings::defaultRules()['return_days'],
            'kpis' => [
                'orders' => (int) ($totals->orders ?? 0),
                'revenue' => $total('revenue'),
                'pending' => $total('pending'),
                'approved' => $total('approved'),
                'paid' => $total('paid'),
            ],
            'links' => $sites->map(fn (Site $s) => ReferralCodes::link($s, $affiliate->link_code))->values()->all(),
            'coupons' => array_values(array_map('strtoupper', $affiliate->coupon_codes ?? [])),
            // Códigos únicos por clic (0.56.0): el descuento y cuántos se entregaron y usaron, nunca la lista de códigos.
            'uniqueCodes' => self::uniqueCodes($workspace, $affiliate),
            'material' => array_values(array_filter($affiliate->material ?? [], fn ($m) => is_array($m) && is_string($m['url'] ?? null) && preg_match('#^https?://#i', $m['url']) === 1)),
            'campaigns' => $campaigns->map(fn (object $r) => [
                'label' => $r->campaign ?? ($r->how === 'coupon' ? __('Con tu cupón') : __('Con tu enlace')),
                'orders' => (int) $r->orders, 'revenue' => $money(Decimal::of((string) $r->revenue)), 'commission' => $money(Decimal::of((string) $r->commission)),
            ])->all(),
            'conversions' => $rows,
        ];
    }

    /** @return array{label: string, days: int, enabled: bool, issued: int, used: int}|null null si nunca dio códigos únicos y no los tiene encendidos */
    private static function uniqueCodes(Workspace $workspace, Affiliate $affiliate): ?array
    {
        $settings = UniqueCodes::of($affiliate);
        $counts = UniqueCodes::counts($workspace->id, [$affiliate->id])[$affiliate->id] ?? ['issued' => 0, 'used' => 0];
        if (! $settings['enabled'] && $counts['issued'] === 0) {
            return null;
        }

        return [
            'label' => UniqueCodes::label($settings['kind'], $settings['amount'], $workspace->currency, $workspace->locale ?: 'es-CO'),
            'days' => $settings['expires_in_days'],
            'enabled' => $settings['enabled'],
        ] + $counts;
    }

    /** «Tu comisión: 10% …» en el panel del creador; «Comisión: 10% …» en el panel del equipo. */
    public static function commissionLabel(Affiliate $affiliate, Workspace $workspace, bool $forCreator = true): string
    {
        $rule = $affiliate->commission;
        $value = (string) ($rule['value'] ?? '0');
        if (($rule['type'] ?? 'percent') === 'fixed') {
            $text = __(':amount por pedido completado', ['amount' => MoneyLabel::format($value, $workspace->currency, $workspace->locale)]);
        } else {
            $pct = rtrim(rtrim(Decimal::of($value), '0'), '.').'%';
            $text = ($rule['basis'] ?? 'net') === 'total'
                ? __(':pct del total de cada pedido completado', ['pct' => $pct])
                : __(':pct del valor (sin envío ni impuestos) de cada pedido completado', ['pct' => $pct]);
        }

        return $forCreator ? __('Tu comisión: :text', ['text' => $text]) : __('Comisión: :text', ['text' => $text]);
    }
}
