<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Support;

use App\Domain\Commerce\Support\DiscountText;
use App\Domain\Loyalty\Models\LoyaltyReward;

/**
 * Lo que da una recompensa, en palabras, y su compra mínima (0.56.0, canje de puntos en el checkout): `label` y
 * `min_order` de cada recompensa en `GET /p/{clave}/me`. Montos en la moneda del espacio de trabajo, como las reglas
 * del programa (ProgramExplainer).
 */
final class RewardLabel
{
    /** «$ 10.000 de descuento», «10 % de descuento», «Envío gratis», «Camiseta gratis» o «$ 10.000 de saldo a favor». */
    public static function for(LoyaltyReward $reward, string $currency, string $locale = 'es-CO', ?string $productName = null): string
    {
        return match ($reward->kind) {
            'coupon_percent' => DiscountText::describe('percent', (string) $reward->value, $currency, $locale),
            'free_shipping' => DiscountText::describe('free_shipping', '0', $currency, $locale),
            'free_product' => $productName !== null && trim($productName) !== ''
                ? __(':product gratis', ['product' => mb_substr(trim($productName), 0, 80)])
                : __('Un producto gratis'),
            'wallet' => __(':amount de saldo a favor', ['amount' => MoneyText::format((string) $reward->value, $currency, $locale)]),
            default => DiscountText::describe('fixed_cart', (string) $reward->value, $currency, $locale),
        };
    }

    /** «$ 50.000» si el cupón pide una compra mínima; null si no. */
    public static function minOrder(LoyaltyReward $reward, string $currency, string $locale = 'es-CO'): ?string
    {
        $min = ((array) ($reward->config ?? []))['min_order'] ?? null;

        return is_numeric($min) && (float) $min > 0 ? MoneyText::format((string) $min, $currency, $locale) : null;
    }
}
