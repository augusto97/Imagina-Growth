<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Support;

use NumberFormatter;

/**
 * Montos para los textos del programa y de las recompensas («$20.000», «$1,234.50», «US$20.000,00»): **el mismo
 * formato de la SPA** (`formatMoney` de `resources/js/lib/format.ts`). Sin decimales en COP, CLP, PYG, JPY y VES, el
 * símbolo pegado a la cifra (`tight`, como `tightCurrency`) y los medios redondeados hacia arriba, como el navegador
 * (ICU redondea al par por defecto: $1.234,5 daba «$ 1.234» y la pantalla «$1.235»). Los dos leen
 * `tests/fixtures/money/cases.json` (0.59.0).
 */
final class MoneyText
{
    public const ZERO_DECIMALS = ['COP', 'CLP', 'PYG', 'JPY', 'VES'];

    public static function format(string|float|int|null $amount, string $currency, string $locale = 'es-CO'): string
    {
        $currency = strtoupper($currency);
        $value = (float) ($amount ?? 0);
        $digits = in_array($currency, self::ZERO_DECIMALS, true) ? 0 : 2;
        $formatter = new NumberFormatter(str_replace('-', '_', $locale), NumberFormatter::CURRENCY);
        $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, $digits);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $digits);
        $formatter->setAttribute(NumberFormatter::ROUNDING_MODE, NumberFormatter::ROUND_HALFUP);
        $text = $formatter->formatCurrency(is_finite($value) ? $value : 0.0, $currency);

        return $text === false ? $currency.' '.number_format($value, $digits, ',', '.') : self::tight(self::spaces($text));
    }

    /** «$ 954.273» → «$954.273» (también «-$ 5.000» y «US$ 0,15»); un código («MXN 5.000,00») queda igual. */
    public static function tight(string $text): string
    {
        return preg_replace('/\$[\s\x{00A0}\x{202F}]+(?=[\d-])/u', '$', $text, 1) ?? $text;
    }

    public static function points(int $points, string $locale = 'es-CO'): string
    {
        $formatter = new NumberFormatter(str_replace('-', '_', $locale), NumberFormatter::DECIMAL);
        $text = $formatter->format($points);

        return $text === false ? (string) $points : self::spaces($text);
    }

    /** Los espacios duros de ICU como espacios normales (los textos van a mensajes, correos y JSON). */
    private static function spaces(string $text): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);
    }
}
