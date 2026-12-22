<?php

declare(strict_types=1);

namespace App\Domain\Payments\Support;

use App\Domain\Payments\Contracts\PaymentGateway;
use App\Domain\Payments\Gateways\MercadoPagoGateway;
use App\Domain\Payments\Gateways\WompiGateway;
use App\Domain\Payments\Models\PaymentAccount;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/** La pasarela de cada proveedor (0.51.0). */
final class Gateways
{
    public function __construct(private readonly Container $container) {}

    /**
     * Las pasarelas que cobran en esa moneda (0.81.0): solo se ofrecen las que sirven. Vacía cuando ninguna sirve (dólares,
     * bolívares, euros).
     *
     * @return list<string>
     */
    public static function forCurrency(string $currency): array
    {
        $currency = strtoupper($currency);

        return array_values(array_filter([
            in_array($currency, array_column(MercadoPagoGateway::SITES, 1), true) ? PaymentAccount::MERCADO_PAGO : null,
            $currency === 'COP' ? PaymentAccount::WOMPI : null,
        ]));
    }

    public function for(string $provider): PaymentGateway
    {
        return match ($provider) {
            PaymentAccount::MERCADO_PAGO => $this->container->make(MercadoPagoGateway::class),
            PaymentAccount::WOMPI => $this->container->make(WompiGateway::class),
            default => throw new InvalidArgumentException('unknown payment provider'),
        };
    }
}
