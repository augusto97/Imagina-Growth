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

    public function for(string $provider): PaymentGateway
    {
        return match ($provider) {
            PaymentAccount::MERCADO_PAGO => $this->container->make(MercadoPagoGateway::class),
            PaymentAccount::WOMPI => $this->container->make(WompiGateway::class),
            default => throw new InvalidArgumentException('unknown payment provider'),
        };
    }
}
