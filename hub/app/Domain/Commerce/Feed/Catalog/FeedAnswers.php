<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Catalog;

/** Lo que el dueño contestó una vez sobre su archivo (0.95.0): en qué moneda están los precios que no la dicen y con qué signo separa los centavos. */
final class FeedAnswers
{
    public function __construct(public readonly ?string $currency = null, public readonly ?string $decimal = null) {}

    /** @param  array<string, mixed>|null  $saved */
    public static function from(?array $saved): self
    {
        $currency = $saved['currency'] ?? null;
        $decimal = $saved['decimal'] ?? null;

        return new self(is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null, in_array($decimal, ['.', ','], true) ? $decimal : null);
    }
}
