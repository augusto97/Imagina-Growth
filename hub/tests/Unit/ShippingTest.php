<?php

use App\Domain\Commerce\Shipping\ShipmentStatus;

/*
 * Envíos (0.49.0): los estados del envío.
 */
it('un envío solo avanza; las novedades y la devolución pasan siempre', function () {
    expect(ShipmentStatus::accepts('shipped', 'out_for_delivery'))->toBeTrue()
        ->and(ShipmentStatus::accepts('out_for_delivery', 'shipped'))->toBeFalse()
        ->and(ShipmentStatus::accepts('delivered', 'exception'))->toBeFalse()
        ->and(ShipmentStatus::accepts('delivered', 'returned'))->toBeTrue()
        ->and(ShipmentStatus::accepts('exception', 'in_transit'))->toBeTrue()
        ->and(ShipmentStatus::accepts('in_transit', 'exception'))->toBeTrue()
        ->and(ShipmentStatus::accepts('canceled', 'delivered'))->toBeFalse()
        ->and(ShipmentStatus::accepts('shipped', 'enviado'))->toBeFalse()
        ->and(ShipmentStatus::notifyAs('in_transit'))->toBe('shipped')
        ->and(ShipmentStatus::notifyAs('created'))->toBeNull()
        ->and(ShipmentStatus::notifyAs('returned'))->toBeNull()
        ->and(ShipmentStatus::progress('out_for_delivery'))->toBe(3)
        ->and(ShipmentStatus::progress('returned'))->toBeNull();
});
