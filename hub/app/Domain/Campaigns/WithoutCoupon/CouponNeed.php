<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\WithoutCoupon;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Commerce\Coupons\NeedRule;
use Carbon\CarbonImmutable;

/**
 * El cupón de una campaña, solo para quien lo necesita (0.94.0, docs/diseno/reglas-y-ritmo.md §6). Lee `campaigns.coupon_need`:
 *
 * - `share`, `min_orders`, `days`: la regla que se eligió (`NeedRule`). Quien compra sin descuento recibe el mensaje sin cupón (`PLAIN`); los
 *   demás, el de siempre con su código (`COUPON`).
 * - `template_id`: ese mensaje sin cupón, propio de la campaña. Es una versión más (`VARIANT`), pero no entra en la prueba A/B: la prueba
 *   compara lo que se le dice a quienes llevan cupón, y ninguna de sus personas pasa a este grupo.
 * - `later`: se aprobó «Enviar ya a los del cupón»; los demás esperan a que Meta apruebe su mensaje. `wait`: en qué va esa espera
 *   (`PlainGroup`). Los dos se olvidan al cambiar el mensaje.
 *
 * null = el cupón va para todas las personas, como siempre.
 */
final class CouponNeed
{
    public const COUPON = 'coupon';

    /** Quienes compran sin descuento: reciben el mensaje sin cupón. También es el nombre de esa versión donde se nombran por su letra. */
    public const PLAIN = 'plain';

    public static function enabled(Campaign $campaign): bool
    {
        return is_array($campaign->coupon_need) && CampaignCoupon::enabled($campaign);
    }

    public static function rule(Campaign $campaign): NeedRule
    {
        return NeedRule::from($campaign->coupon_need, (string) $campaign->workspace_id);
    }

    /** El mensaje de quienes compran sin descuento (ID interno), o null si todavía no hay. */
    public static function templateId(Campaign $campaign): ?string
    {
        $id = $campaign->coupon_need['template_id'] ?? null;

        return self::enabled($campaign) && is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Las versiones de la campaña con la que va sin cupón: es lo que se revisa antes de aprobarla.
     *
     * @return list<array{key: string, template_id: string|null, weight: int}>
     */
    public static function versions(Campaign $campaign): array
    {
        return self::enabled($campaign) ? [...$campaign->variantList(), ['key' => self::PLAIN, 'template_id' => self::templateId($campaign), 'weight' => 1]] : $campaign->variantList();
    }

    /** ¿Se eligió mandarles ya a los del cupón, sin esperar a que Meta apruebe el otro mensaje? */
    public static function later(Campaign $campaign): bool
    {
        return self::enabled($campaign) && ($campaign->coupon_need['later'] ?? false) === true;
    }

    /** Desde qué momento se miran las compras: el de la revisión, para que a cada quien le toque lo que ahí se dijo aunque compre después. */
    public static function asOf(Campaign $campaign, CarbonImmutable $now): CarbonImmutable
    {
        $at = $campaign->compliance_check['coupon_split']['as_of'] ?? null;

        return is_string($at) ? CarbonImmutable::parse($at)->utc() : $now;
    }

    /**
     * `coupon_need` sin la espera de Meta: al cambiar el mensaje o copiar la campaña se empieza de nuevo.
     *
     * @param  array<string, mixed>|null  $need
     * @return array<string, mixed>|null
     */
    public static function fresh(?array $need): ?array
    {
        return $need === null ? null : array_diff_key($need, ['later' => true, 'wait' => true]);
    }
}
