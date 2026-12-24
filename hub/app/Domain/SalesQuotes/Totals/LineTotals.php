<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Totals;

/** Las cuentas de un renglón. Todo null si no tiene precio. */
final readonly class LineTotals
{
    /**
     * @param  string|null  $gross  cantidad por precio, antes del descuento
     * @param  string|null  $discount  lo que se descontó, en dinero
     * @param  string|null  $net  lo que vale el renglón: es lo que se suma en el subtotal
     * @param  string|null  $change  solo en los opcionales: lo que cambia el total al ponerlo o quitarlo, con su impuesto si se suma aparte
     */
    public function __construct(public ?string $gross, public ?string $discount, public ?string $net, public bool $counts, public ?string $change = null) {}
}
