<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Portable\OwnData;
use App\Domain\Agency\Portable\OwnValues;
use Closure;

/**
 * Pone un resultado del paquete ({@see PieceBundle}) en la pieza de verdad de un cliente (0.94.0). Va comparando tres cosas en el mismo lugar: lo
 * que queda (`$new`), lo que tiene de verdad (`$real`) y cómo se veía eso en el paquete (`$seen`):
 *
 * - Lo que no cambió queda tal cual lo tiene, con lo que el paquete nunca lleva: su cupón, sus páginas, su equipo, sus acciones propias.
 * - En lo que cambió, las marcas se llenan con lo que él tenía ahí: su teléfono, su enlace, su precio ({@see OwnData::fill}).
 * - Lo que no se sabe se cuenta en `missing`: queda con su marca y no se publica.
 */
final class Graft
{
    /** @var array<string, int> marca => cuántas quedaron sin llenar */
    public array $missing = [];

    /** @param  Closure(string, string): ?string  $ref  a qué apunta una referencia del paquete en este negocio, y en qué forma */
    public function __construct(private readonly OwnData $own, private readonly Closure $ref) {}

    public function onto(mixed $new, mixed $real, mixed $seen, string $key = ''): mixed
    {
        if ($new === $seen) {
            return $real;
        }
        if (! is_array($new)) {
            return is_string($new) ? $this->text($new, $real, $key) : $new;
        }
        if (isset($new['$ref'], $new['key'])) {
            return ($this->ref)((string) $new['key'], (string) ($new['form'] ?? 'public'));
        }
        if (! is_array($real) || ! is_array($seen)) {
            return $this->arrive($new, $key);
        }
        $list = array_is_list($new) && array_is_list($seen) && array_is_list($real);

        return $list ? $this->rows($new, $real, $seen, $key) : $this->map($new, $real, $seen, $key);
    }

    /** Un valor que ese cliente no tenía. */
    public function arrive(mixed $new, string $key = ''): mixed
    {
        if (! is_array($new)) {
            return is_string($new) ? $this->text($new, null, $key) : $new;
        }
        if (isset($new['$ref'], $new['key'])) {
            return ($this->ref)((string) $new['key'], (string) ($new['form'] ?? 'public'));
        }
        $list = array_is_list($new);
        $out = [];
        foreach ($new as $k => $v) {
            $value = $this->arrive($v, is_string($k) ? $k : $key);
            if ($list && $value === null && $v !== null) {
                continue; // un grupo que ese negocio no tiene
            }
            $out[$k] = $value;
        }

        return $list ? array_values($out) : $out;
    }

    /**
     * @param  array<array-key, mixed>  $new
     * @param  array<array-key, mixed>  $real
     * @param  array<array-key, mixed>  $seen
     * @return array<array-key, mixed>
     */
    private function map(array $new, array $real, array $seen, string $key): array
    {
        $out = [];
        foreach ($real as $k => $v) {
            if (! array_key_exists($k, $seen)) {
                $out[$k] = $v; // lo que el paquete no lleva sigue como estaba
            } elseif (array_key_exists($k, $new)) {
                $out[$k] = $this->onto($new[$k], $v, $seen[$k], is_string($k) ? $k : $key);
            }
        }
        foreach ($new as $k => $v) {
            if (! array_key_exists($k, $out) && ! array_key_exists($k, $real)) {
                $out[$k] = $this->arrive($v, is_string($k) ? $k : $key);
            }
        }
        // Un 10 % no puede volverse $10: si cambió la clase de descuento, el valor se pide otra vez.
        if (array_key_exists('amount', $out) && isset($new['kind'], $seen['kind']) && $new['kind'] !== $seen['kind']) {
            $out['amount'] = null;
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $new
     * @param  list<mixed>  $real
     * @param  list<mixed>  $seen
     * @return list<mixed>
     */
    private function rows(array $new, array $real, array $seen, string $key): array
    {
        $id = fn (mixed $row): ?string => is_array($row) && is_scalar($row['key'] ?? $row['id'] ?? null) ? (string) ($row['key'] ?? $row['id']) : null;
        $named = $new !== [] && array_filter($new, fn (mixed $row): bool => $id($row) === null) === [];
        if ($named) {
            $at = fn (array $list): array => array_filter(array_combine(array_map(fn (mixed $row): string => $id($row) ?? '', $list), $list) ?: [], fn (int|string $k): bool => $k !== '', ARRAY_FILTER_USE_KEY);
            [$mine, $was] = [$at($real), $at($seen)];

            return array_map(fn (mixed $row): mixed => isset($mine[$id($row)], $was[$id($row)]) ? $this->onto($row, $mine[$id($row)], $was[$id($row)], $key) : $this->arrive($row, $key), $new);
        }
        $same = count($real) === count($seen);
        $out = [];
        foreach ($new as $i => $value) {
            $j = $same ? array_search($value, $seen, true) : false;
            $done = match (true) {
                $j !== false => $real[$j],
                $same && count($new) === count($seen) => $this->onto($value, $real[$i], $seen[$i], $key),
                default => $this->arrive($value, $key),
            };
            if ($done !== null || $value === null) {
                $out[] = $done;
            }
        }
        // Lo suyo que el paquete quitó de la lista al salir (una acción propia, alguien de su equipo) sigue ahí.
        foreach ($same ? [] : $real as $value) {
            if (is_scalar($value) && ! in_array($value, $seen, true) && ! in_array($value, $out, true)) {
                $out[] = $value;
            }
        }

        return $out;
    }

    private function text(string $new, mixed $real, string $key): string
    {
        if (! str_contains($new, '[')) {
            return $new;
        }
        $was = $real === null ? new OwnValues : $this->own->values($real)->expect($new);
        $out = $this->own->fill($new, $was, $key);
        foreach ($was->missing as $mark => $count) {
            $this->missing[$mark] = ($this->missing[$mark] ?? 0) + $count;
        }

        return is_string($out) ? $out : $new;
    }
}
