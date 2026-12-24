<?php

declare(strict_types=1);

namespace App\Domain\Agency\Earnings;

use App\Domain\Agency\Models\AgencyClientPrice;

/** Un cobro de la agencia a un cliente: el día (AAAA-MM-DD) y el precio que valía (0.94.0). */
final class Charge
{
    public function __construct(public readonly string $on, public readonly AgencyClientPrice $price) {}

    public function month(): string
    {
        return substr($this->on, 0, 7);
    }

    /** ¿Alguien marcó «Ya le cobré»? */
    public function done(): bool
    {
        return $this->price->charged_month !== null && $this->price->charged_month >= $this->month();
    }
}
