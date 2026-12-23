<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Rules;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Cuánto se paga para reservar un servicio que se paga antes (0.82.0, docs/diseno/anticipos-citas.md §5.1): todo, un
 * porcentaje del precio o un valor fijo. Va hacia arriba a la unidad de la moneda y nunca pasa del precio. Ante la duda (un
 * valor que quedó por encima del precio, un porcentaje fuera de rango) cobra todo.
 */
final class DepositAmount
{
    /** Monedas que se cobran sin decimales. */
    private const WHOLE = ['COP', 'CLP'];

    /** «24000.00»; null si el servicio no tiene precio. */
    public static function for(BookingService $service, Workspace $ws): ?string
    {
        if ((float) $service->price <= 0) {
            return null;
        }
        $price = BigDecimal::of((string) $service->price);
        $value = BigDecimal::of((string) ($service->deposit_value ?? '0'));
        [$min, $max] = BookingService::DEPOSIT_PERCENT;
        $part = match (true) {
            $service->deposit_type === 'percent' && $value->isGreaterThanOrEqualTo($min) && $value->isLessThanOrEqualTo($max) => $price->multipliedBy($value)->dividedBy(100, 6, RoundingMode::Up),
            $service->deposit_type === 'fixed' && $value->isPositive() => $value,
            default => $price,
        };
        $part = $part->toScale(in_array(strtoupper((string) ($ws->currency ?: 'COP')), self::WHOLE, true) ? 0 : 2, RoundingMode::Up);

        return Decimal::of((string) ($part->isLessThan($price) ? $part : $price));
    }

    /** Un valor fijo que ya no es menor que el precio (lo bajaron después): cobra todo y la tarjeta del servicio lo avisa. */
    public static function abovePrice(BookingService $service): bool
    {
        return $service->deposit_type === 'fixed' && (float) $service->price > 0 && (float) $service->deposit_value >= (float) $service->price;
    }

    /**
     * El anticipo de un servicio para el panel: lo que se eligió, lo que se paga al reservar y lo que queda. Sin precio, sin cifras.
     *
     * @return array{type: string, value: string|null, amount: string|null, balance: string|null, above_price: bool}
     */
    public static function present(BookingService $service, Workspace $ws): array
    {
        $amount = self::for($service, $ws);

        return [
            'type' => $service->deposit_type,
            'value' => match (true) {
                $service->deposit_type === 'full' || $service->deposit_value === null => null,
                $service->deposit_type === 'percent' => (string) (int) $service->deposit_value,
                default => Decimal::of($service->deposit_value),
            },
            'amount' => $amount, 'balance' => $amount !== null ? Decimal::sub(Decimal::of($service->price), $amount) : null,
            'above_price' => self::abovePrice($service),
        ];
    }
}
