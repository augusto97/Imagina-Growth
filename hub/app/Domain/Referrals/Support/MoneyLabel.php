<?php

declare(strict_types=1);

namespace App\Domain\Referrals\Support;

use App\Domain\Loyalty\Support\MoneyText;

/** «$20.000» en la moneda y el idioma del espacio de trabajo, para los textos de recompensas: el formato de MoneyText. */
final class MoneyLabel
{
    public static function format(string $amount, string $currency, string $locale = 'es-CO'): string
    {
        return MoneyText::format($amount, $currency, $locale);
    }
}
