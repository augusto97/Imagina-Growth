<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Update;

/** Lo que cambia entre el catálogo en uso y el que llegó (0.95.0), ya preparado para guardarlo de una vez. Se cuenta por producto: sus tallas son él. */
final class FeedChanges
{
    /**
     * @param  string  $path  las filas que hay que escribir, una por renglón, en un archivo temporal que se borra con esto
     * @param  list<string>  $gone  `products.id` de los que ya no vienen
     * @param  array{prices: int, new: int, back: int, sold_out: int, in_stock: int, other: int, removed: int}  $counts
     * @param  array{compared: int, jumped: int, examples: list<array<string, string>>}  $prices  los que se pueden comparar y los que cambiaron de golpe
     * @param  array<string, array{name: string, parent: string|null}>  $categories
     */
    public function __construct(
        public readonly string $path,
        public readonly array $gone,
        public readonly array $counts,
        public readonly array $prices,
        public readonly array $categories,
        public readonly int $before,
        public readonly int $after,
    ) {}

    public function any(): bool
    {
        return array_sum($this->counts) > 0 || $this->gone !== [];
    }

    /** ¿Vienen menos de la mitad? */
    public function fewer(): bool
    {
        return $this->after * 2 < $this->before;
    }

    /** ¿Más de la mitad cambió de golpe? Suele ser la moneda, o los puntos y las comas. */
    public function jumped(): bool
    {
        return $this->prices['compared'] < $this->prices['jumped'] * 2;
    }

    public function __destruct()
    {
        @unlink($this->path);
    }
}
