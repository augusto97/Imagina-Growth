<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

use App\Support\Text\PendingMarks;

/**
 * Lo propio que un cliente ya tenía en un lugar (0.94.0, {@see OwnData}): sus enlaces, teléfonos, precios… en el orden en que salían. Con
 * eso se llena lo que llega de la agencia al mismo lugar; de lo que falta se lleva la cuenta (`missing`).
 */
final class OwnValues
{
    /** @var array<string, int> marca => cuántas quedaron sin llenar */
    public array $missing = [];

    /** @var array<string, int> marca => cuántas llegan */
    private array $expected = [];

    /** @var array<string, int> */
    private array $used = [];

    /** @param  array<string, list<string>>  $found */
    public function __construct(private readonly array $found = []) {}

    /** Cuántas marcas trae lo que llega: con un enlace menos que antes no se sabe cuál de los dos era. */
    public function expect(mixed $value): self
    {
        $this->expected = PendingMarks::in($value);

        return $this;
    }

    public function next(string $mark): ?string
    {
        $found = $this->found[$mark] ?? [];
        if ($found === []) {
            return null;
        }
        if (count(array_unique($found)) === 1) {
            return $found[0];
        }
        $i = $this->used[$mark] ?? 0;
        $this->used[$mark] = $i + 1;

        return count($found) === ($this->expected[$mark] ?? count($found)) ? ($found[$i] ?? null) : null;
    }

    public function miss(string $mark): void
    {
        $this->missing[$mark] = ($this->missing[$mark] ?? 0) + 1;
    }
}
