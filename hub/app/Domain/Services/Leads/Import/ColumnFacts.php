<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Support\Phone\Phone;

/** Lo que trae una columna: cuántas filas la llenan, unos ejemplos y de qué parece ser. Se junta fila por fila al leer el archivo. */
final class ColumnFacts
{
    /** Con estas filas alcanza para saber de qué es. */
    private const TESTED = 200;

    private const EXAMPLES = 3;

    /** Más valores distintos que estos y ya no es una lista corta, como la de las etapas. */
    public const FEW = 60;

    public int $filled = 0;

    /** De las que se miran, cuántas traen algún número. */
    public int $numbers = 0;

    /** @var list<string> */
    private array $examples = [];

    /** @var array<string, true> */
    private array $distinct = [];

    /** @var array{email: int, date: int, amount: int, phone: int, words: int} */
    private array $votes = ['email' => 0, 'date' => 0, 'amount' => 0, 'phone' => 0, 'words' => 0];

    public function __construct(private readonly string $country) {}

    public function see(string $cell): void
    {
        $this->filled++;
        if (count($this->distinct) <= self::FEW) {
            $this->distinct[mb_substr($cell, 0, 120)] = true;
        }
        if (count($this->examples) < self::EXAMPLES && ! in_array($example = mb_substr((string) preg_replace('/\s+/u', ' ', $cell), 0, 80), $this->examples, true)) {
            $this->examples[] = $example;
        }
        if ($this->filled > self::TESTED) {
            return;
        }
        $digits = preg_match_all('/\d/', $cell);
        $this->numbers += $digits > 0 ? 1 : 0;
        $this->votes['words'] += preg_match('/\p{L}{2}/u', $cell) === 1 ? 1 : 0;
        $this->votes['email'] += preg_match('/[^\s@]+@[^\s@]+\.[a-z]{2,}/i', $cell);
        $this->votes['date'] += $digits > 0 && (preg_match('/^\d{1,8}([.,]\d+)?$/', $cell) !== 1) && Moments::parse($cell, Moments::DAY_FIRST, 'UTC') !== null ? 1 : 0;
        $this->votes['amount'] += $digits > 0 && Amounts::parse($cell) !== null ? 1 : 0;
        $this->votes['phone'] += $digits >= 7 && $digits <= 40 && ($this->filled <= 40 ? Phone::toE164(explode(',', $cell)[0], $this->country) !== null : preg_match('/^[+\d\s().\-\/;,]+$/', $cell) === 1) ? 1 : 0;
    }

    /** ¿Al menos esa parte de lo que trae es un correo, una fecha, un valor, un teléfono o palabras? */
    public function is(string $kind, float $share = 0.6): bool
    {
        return $this->filled > 0 && ($this->votes[$kind] ?? 0) >= $share * min($this->filled, self::TESTED);
    }

    /** ¿Trae fechas? «Sin cerrar» en las que siguen abiertas no le quita que lo sea. */
    public function dated(): bool
    {
        return $this->votes['date'] > 0 && $this->votes['date'] >= 0.6 * $this->numbers;
    }

    public function few(): bool
    {
        return count($this->distinct) <= self::FEW;
    }

    /** @return list<string> los valores distintos, si son pocos */
    public function values(): array
    {
        return $this->few() ? array_map(strval(...), array_keys($this->distinct)) : [];
    }

    /** @return array{name: string, filled: int, examples: list<string>} lo que se muestra de ella */
    public function present(string $name): array
    {
        return ['name' => $name, 'filled' => $this->filled, 'examples' => $this->examples];
    }
}
