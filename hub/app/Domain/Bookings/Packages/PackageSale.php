<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Payments\Models\PaymentLink;

/** Un paquete que espera el pago (0.83.0): la compra y su enlace. `created` es false si ya lo tenía. La da `SellPackage::link`. */
final readonly class PackageSale
{
    public function __construct(public PackagePurchase $purchase, public PaymentLink $link, public bool $created) {}
}
