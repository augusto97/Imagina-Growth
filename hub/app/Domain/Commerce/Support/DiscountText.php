<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Loyalty\Support\MoneyText;

/**
 * Lo que da un cupón, en palabras de la tienda (0.56.0): «10 % de descuento», «$ 10.000 de descuento» o «Envío gratis».
 * Lo usan las recompensas de «Mis recompensas» (`label` de `GET /p/{clave}/me`) y el código único de un afiliado
 * (`POST /p/{clave}/affiliate/code`), para que el navegador no arme textos de dinero.
 */
final class DiscountText
{
    /** @param string $kind percent | fixed_cart | fixed_product | free_shipping */
    public static function describe(string $kind, string $amount, string $currency, string $locale = 'es-CO'): string
    {
        return match ($kind) {
            'percent' => __(':n % de descuento', ['n' => self::percent($amount, $locale)]),
            'free_shipping' => __('Envío gratis'),
            default => __(':amount de descuento', ['amount' => MoneyText::format($amount, $currency, $locale)]),
        };
    }

    /** «10», «12,5» («12.5» en México, 0.84.0): el porcentaje sin ceros de más. */
    public static function percent(string $amount, string $locale = 'es-CO'): string
    {
        $point = str_replace('_', '-', $locale) === 'es-MX' ? '.' : ',';

        return rtrim(rtrim(number_format((float) $amount, 2, $point, ''), '0'), $point);
    }
}
