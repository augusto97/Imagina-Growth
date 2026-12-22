<?php

declare(strict_types=1);

namespace App\Domain\Billing\Plans;

use App\Domain\Billing\Models\Plan;
use App\Support\Money\Decimal;

/**
 * **El** precio de un plan para una cuenta (0.72.0, modulos.md M21): lo usan la factura sugerida, el lote del mes, el
 * resumen de la plataforma y «Lo que te devolvió la plataforma». No repitas la cuenta en otro lado.
 *
 * - Un plan normal cobra su precio por cada negocio abierto de la cuenta.
 * - Uno de agencia (`clients_included`) cobra su precio una vez, con esos clientes incluidos además del negocio de la
 *   propia agencia (el primero de la cuenta), y cada cliente más a `extra_client_*`.
 * - En COP si la cuenta es de Colombia y el plan tiene precio en COP; si no, en USD.
 * - Pagando el año completo (`billing_cycle = annual`), el precio del plan lleva el descuento de
 *   `igr-plans.annual_discount_pct`. Los negocios adicionales de una agencia se cobran mes a mes, sin descuento: cambian
 *   durante el año.
 */
final class PlanPricing
{
    public const MONTHLY = 'monthly';

    public const ANNUAL = 'annual';

    public const CYCLES = [self::MONTHLY, self::ANNUAL];

    private function __construct(
        public readonly string $currency,
        /** Precio de lista al mes: por negocio o, en un plan de agencia, el del plan completo. */
        public readonly string $unit,
        public readonly int $quantity,
        /** Precio al mes de cada cliente después de los incluidos (solo planes de agencia). */
        public readonly string $extraUnit,
        public readonly int $extras,
        public readonly string $cycle,
        public readonly int $businesses,
    ) {}

    public static function for(Plan $plan, string $country, int $businesses, string $cycle = self::MONTHLY): self
    {
        $businesses = max(1, $businesses);
        $cop = $country === 'CO' && $plan->price_cop !== null;
        $agency = $plan->clients_included !== null;

        return new self(
            $cop ? 'COP' : 'USD',
            Decimal::of($cop ? (string) $plan->price_cop : (string) $plan->price_usd),
            $agency ? 1 : $businesses,
            Decimal::of($agency ? ($cop ? $plan->extra_client_cop : $plan->extra_client_usd) : null),
            $agency ? max(0, $businesses - 1 - (int) $plan->clients_included) : 0,
            $cycle === self::ANNUAL ? self::ANNUAL : self::MONTHLY,
            $businesses,
        );
    }

    /** El descuento por pagar el año, en % (0: no se ofrece). */
    public static function annualDiscountPct(): int
    {
        return min(90, max(0, (int) config('igr-plans.annual_discount_pct', 0)));
    }

    /** Lo que cuesta un año pagado de una vez, con el descuento. */
    public static function annual(string $monthly): string
    {
        return Decimal::div(Decimal::mul($monthly, (string) (12 * (100 - self::annualDiscountPct()))), 100);
    }

    /** Lo que paga la cuenta al mes (con pago anual, el equivalente mensual). */
    public function monthly(): string
    {
        $plan = Decimal::mul($this->unit, (string) $this->quantity);
        if ($this->cycle === self::ANNUAL) {
            $plan = Decimal::div(self::annual($plan), 12);
        }

        return Decimal::add($plan, Decimal::mul($this->extraUnit, (string) $this->extras));
    }

    /** La parte de un negocio: lo del mes repartido entre los negocios abiertos de la cuenta. */
    public function perBusiness(): string
    {
        return Decimal::div($this->monthly(), $this->businesses);
    }

    public function free(): bool
    {
        return Decimal::equals($this->monthly(), '0');
    }
}
