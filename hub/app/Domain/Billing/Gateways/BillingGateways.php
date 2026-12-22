<?php

declare(strict_types=1);

namespace App\Domain\Billing\Gateways;

use InvalidArgumentException;

/** Las pasarelas de los cobros de la plataforma y cuáles sirven para cada moneda. */
final class BillingGateways
{
    /** @var array<string, BillingGateway> */
    private array $made = [];

    public function get(string $name): BillingGateway
    {
        return $this->made[$name] ??= match ($name) {
            BillingGateway::MERCADOPAGO => new MercadoPagoBilling,
            BillingGateway::PAYPAL => new PayPalBilling,
            default => throw new InvalidArgumentException('gateway'),
        };
    }

    /** @return list<BillingGateway> las que tienen llaves */
    public function configured(): array
    {
        return array_values(array_filter(array_map(fn (string $name) => $this->get($name), BillingGateway::ALL), fn (BillingGateway $g) => $g->configured()));
    }

    /** @return list<BillingGateway> las que cobran en esa moneda */
    public function forCurrency(string $currency): array
    {
        return array_values(array_filter($this->configured(), fn (BillingGateway $g) => $g->charges($currency)));
    }

    public static function label(string $name): string
    {
        return match ($name) {
            BillingGateway::MERCADOPAGO => 'Mercado Pago',
            BillingGateway::PAYPAL => 'PayPal',
            default => $name,
        };
    }
}
