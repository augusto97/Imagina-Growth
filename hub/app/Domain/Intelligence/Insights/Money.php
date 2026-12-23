<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights;

use App\Support\Money\NumberStyle;

/** Montos para textos en español (COP sin decimales, como la SPA), con los miles y decimales del país (`NumberStyle`, 0.78.0). */
final class Money
{
    private const ZERO_DECIMAL = ['COP', 'CLP', 'PYG', 'JPY', 'VES'];

    public static function format(float|int|string|null $amount, string $currency): string
    {
        $value = (float) ($amount ?? 0);
        $decimals = in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? 0 : 2;

        return '$'.NumberStyle::format($value, $decimals);
    }

    /**
     * Un estimado con dos cifras significativas, para que no parezca exacto («$7.400.000» en lugar de «$7.441.200»); va con «unos»
     * (docs/modulos.md, 0.33.0). En la app lo hace `formatEstimate`.
     */
    public static function estimate(float|int|string|null $amount, string $currency): string
    {
        $value = (float) ($amount ?? 0);
        $step = $value == 0.0 ? 1 : 10 ** (floor(log10(abs($value))) - 1);

        return self::format(round($value / $step) * $step, $currency);
    }

    public static function percent(float $ratio, int $decimals = 1): string
    {
        return NumberStyle::format($ratio * 100, $decimals).' %';
    }

    /** El cambio de una tasa (inteligencia.md §1, 0.84.0): «0,3 puntos», «3 puntos», «1 punto»; el signo lo pone quien lo escribe. */
    public static function points(float $points): string
    {
        $n = round(abs($points), 1);

        return $n === 1.0 ? __('1 punto') : __(':n puntos', ['n' => NumberStyle::format($n, $n === floor($n) ? 0 : 1)]);
    }

    public static function number(float|int $value): string
    {
        return NumberStyle::format((float) $value);
    }
}
