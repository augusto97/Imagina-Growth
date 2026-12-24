<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Support;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Intelligence\Ai\Copilot\Support\Fmt;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla del cupón único por persona de una campaña (0.34.0, revisión de módulos M13, modulos.md M10).
 *
 * `campaigns.coupon` guarda las reglas (`{kind, amount, expires_in_days, minimum_amount, prefix}`; null = sin cupón) y
 * cada destinatario recibe un cupón propio al enviarse (`IssueCampaignCoupon`), que la plantilla muestra con
 * `{{ cupon.codigo }}`, `{{ cupon.descuento }}` y `{{ cupon.vence | fecha }}`, igual que el paso «Cupón» de un flujo.
 */
final class CampaignCoupon
{
    public const KINDS = ['percent', 'fixed_cart', 'free_shipping'];

    public const DEFAULT_DAYS = 7;

    public const MAX_DAYS = 90;

    public const DEFAULT_PREFIX = 'CMP';

    public const PREFIX_MAX = 12;

    /**
     * Las reglas limpias o null (sin cupón). Lo que no sirve se corrige al valor más cercano que sí: el controlador ya
     * validó lo que llega de la SPA; esto cubre lo que llega del copiloto.
     *
     * @param  array<string, mixed>|null  $raw
     * @return array{kind: string, amount: string, expires_in_days: int, minimum_amount: string|null, prefix: string}|null
     */
    public static function normalize(?array $raw): ?array
    {
        if ($raw === null || $raw === [] || ($raw['enabled'] ?? true) === false) {
            return null;
        }
        $kind = in_array($raw['kind'] ?? null, self::KINDS, true) ? (string) $raw['kind'] : 'percent';
        $amount = is_numeric($raw['amount'] ?? null) ? (float) $raw['amount'] : 0.0;
        $amount = match ($kind) {
            'percent' => min(100.0, max(1.0, $amount)),
            'free_shipping' => 0.0,
            default => max(0.0, $amount),
        };
        $minimum = is_numeric($raw['minimum_amount'] ?? null) && (float) $raw['minimum_amount'] > 0 ? number_format((float) $raw['minimum_amount'], 2, '.', '') : null;
        $prefix = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($raw['prefix'] ?? '')));

        return [
            'kind' => $kind,
            'amount' => number_format($amount, 2, '.', ''),
            'expires_in_days' => max(1, min(self::MAX_DAYS, (int) ($raw['expires_in_days'] ?? self::DEFAULT_DAYS))),
            'minimum_amount' => $minimum,
            'prefix' => mb_substr($prefix !== '' ? $prefix : self::DEFAULT_PREFIX, 0, self::PREFIX_MAX),
        ];
    }

    /** ¿La campaña da un cupón a cada persona? */
    public static function enabled(Campaign $campaign): bool
    {
        return is_array($campaign->coupon) && $campaign->coupon !== [];
    }

    /**
     * Cuánto se le descontaría a alguien que paga `$amount` por sus productos y `$shipping` de envío (0.94.0): el porcentaje, el valor fijo
     * sin pasar de lo que compra o el envío; 0 si no llega a la compra mínima. null si no se sabe cuánto paga.
     *
     * @param  array<string, mixed>  $coupon
     */
    public static function worth(array $coupon, ?float $amount, ?float $shipping): ?float
    {
        $rules = self::normalize($coupon);
        if ($amount === null || $rules === null) {
            return null;
        }
        if ($rules['minimum_amount'] !== null && $amount < (float) $rules['minimum_amount']) {
            return 0.0;
        }

        return match ($rules['kind']) {
            'percent' => $amount * (float) $rules['amount'] / 100,
            'free_shipping' => $shipping ?? 0.0,
            default => min((float) $rules['amount'], $amount),
        };
    }

    /** «10%», «envío gratis» o «$20.000», como lo dice `{{ cupon.descuento }}`. */
    public static function discount(string $kind, string $amount, string $currency): string
    {
        return match ($kind) {
            'percent' => rtrim(rtrim(number_format((float) $amount, 2, '.', ''), '0'), '.').'%',
            'free_shipping' => __('envío gratis'),
            default => Fmt::money((float) $amount, $currency),
        };
    }

    /**
     * Las variables `cupon` de un cupón ya emitido: lo que dice la plantilla sale del cupón guardado, así un envío
     * repetido muestra el mismo código, descuento y vencimiento.
     *
     * @return array{codigo: string, descuento: string, vence: string}
     */
    public static function context(CouponIssued $coupon, Workspace $workspace): array
    {
        $tz = $workspace->timezone ?: 'America/Bogota';

        return [
            'codigo' => $coupon->code,
            'descuento' => self::discount($coupon->kind, number_format((float) $coupon->amount, 2, '.', ''), (string) ($workspace->currency ?: 'COP')),
            'vence' => $coupon->expires_at !== null ? $coupon->expires_at->copy()->setTimezone($tz)->toDateString() : '',
        ];
    }

    /** ¿Hay una tienda conectada que cree los cupones? Una página de WordPress sin WooCommerce no puede (0.84.0). */
    public static function siteAvailable(string $workspaceId): bool
    {
        return Site::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('platform', 'woocommerce')
            ->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->exists();
    }

    /**
     * Las variantes cuyo mensaje no muestra el código (`cupon.codigo`): el cupón se crearía y la persona no lo vería.
     *
     * @return list<string>
     */
    public static function variantsWithoutCode(Campaign $campaign): array
    {
        $ids = array_values(array_filter(array_column($campaign->variantList(), 'template_id', 'key')));
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('templates')->where('workspace_id', $campaign->workspace_id)->whereIn('id', $ids)
            ->get(['id', 'subject', 'preheader', 'body_mjml', 'body_html', 'body_text', 'wa_compose'])->keyBy('id');
        $missing = [];
        foreach ($campaign->variantList() as $variant) {
            $row = $variant['template_id'] !== null ? $rows->get($variant['template_id']) : null;
            if ($row === null) {
                continue;
            }
            $text = implode("\n", array_map(fn ($v) => (string) $v, [$row->subject, $row->preheader, $row->body_mjml, $row->body_html, $row->body_text, $row->wa_compose]));
            if (! self::mentionsCode($text)) {
                $missing[] = $variant['key'];
            }
        }

        return $missing;
    }

    /** `{{ cupon.codigo }}` con o sin espacios y filtros. */
    public static function mentionsCode(string $text): bool
    {
        return preg_match('/\{\{\s*cupon\.codigo\b/', $text) === 1;
    }
}
