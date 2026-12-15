<?php

declare(strict_types=1);

namespace App\Domain\Payments\Data;

/** De quién son las llaves que pegó el negocio (0.51.0): lo que devuelve la pasarela al revisarlas. */
final readonly class VerifiedAccount
{
    public function __construct(
        public string $externalId,
        public ?string $name,
        public string $currency,
        public ?string $country,
        public string $mode,
    ) {}
}
