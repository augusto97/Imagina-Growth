<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Coupons;

/** Cómo compra una persona hasta un momento (0.94.0, `BuyingHabits`). Quien no ha comprado nada no tiene uno. */
final readonly class BuyingHabit
{
    /**
     * @param  int  $known  compras de las que se sabe si llevaron descuento
     * @param  int  $full  de esas, las que pagó completas
     * @param  int  $days  días desde la última, también las que no dicen si hubo descuento
     * @param  float|null  $ticket  lo que suele valer una compra que paga completa, en la moneda del negocio y sin el envío
     * @param  float|null  $shipping  lo que suele pagar de envío en esas compras
     */
    public function __construct(public int $known, public int $full, public int $days, public ?float $ticket = null, public ?float $shipping = null) {}
}
