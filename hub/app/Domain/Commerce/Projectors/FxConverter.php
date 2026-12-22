<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Projectors;

use App\Support\Money\ExchangeRates;
use Carbon\CarbonInterface;

/**
 * Tasa para convertir un pedido, un carrito o el saldo de una moneda a otra. Se guardan solo tasas desde el dólar: la
 * inversa y el cruce de dos monedas salen de ellas (`ExchangeRates::rate`, 0.75.0), con la del día o la última anterior.
 * Si a esa fecha no había tasa, devuelve null y el monto *_ws queda vacío hasta que exista (`igr:fx:fill-missing`).
 */
final class FxConverter
{
    public function __construct(private readonly ExchangeRates $rates) {}

    public function rate(string $from, string $to, CarbonInterface $date): ?string
    {
        if (strtoupper($from) === strtoupper($to)) {
            return '1';
        }
        $rate = $this->rates->rate($from, $to, $date);

        return $rate === null ? null : sprintf('%.12F', $rate);
    }
}
