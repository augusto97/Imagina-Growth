<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

/**
 * Dónde está cada columna en la hoja, por su título: la persona puede moverlas, agregar las suyas y poner filas arriba de los títulos
 * (hasta la décima). Un título que falta o que está dos veces es un problema que alguien tiene que resolver: aquí no se adivina, porque
 * equivocarse es escribir encima de lo que la persona puso.
 */
final class SheetLayout
{
    /** Entre cuántas filas se buscan los títulos. */
    public const HEAD = 10;

    /**
     * @param  int  $row  la fila de los títulos
     * @param  array<string, int>  $at  clave de la columna => su número
     * @param  list<string>  $missing  las claves que no se encontraron
     * @param  string|null  $twice  la primera cuyo título está dos veces
     */
    private function __construct(public readonly int $row, public readonly array $at, public readonly array $missing, public readonly ?string $twice) {}

    /**
     * @param  list<list<string>>  $head
     * @param  array<string, string>  $titles  clave => el título que lleva en la hoja
     */
    public static function read(array $head, array $titles): self
    {
        $wanted = array_flip(array_map(self::plain(...), $titles));
        [$best, $row] = [0, 0];
        foreach (array_slice($head, 0, self::HEAD) as $i => $cells) {
            $found = count(array_intersect_key($wanted, array_flip(array_map(self::plain(...), $cells))));
            if ($found > $best) {
                [$best, $row] = [$found, $i];
            }
        }
        $places = [];
        foreach ($head[$row] ?? [] as $column => $title) {
            $places[self::plain($title)][] = $column;
        }
        [$at, $missing, $twice] = [[], [], null];
        foreach ($titles as $key => $title) {
            $columns = $places[self::plain($title)] ?? [];
            if ($columns === []) {
                $missing[] = $key;
            } elseif (count($columns) > 1) {
                $twice ??= $key;
            } else {
                $at[$key] = $columns[0];
            }
        }

        return new self($row, $at, $missing, $twice);
    }

    public function complete(): bool
    {
        return $this->missing === [] && $this->twice === null;
    }

    /** ¿Están las columnas donde mismo? */
    public function same(self $other): bool
    {
        return $this->row === $other->row && $this->at == $other->at;
    }

    /** Un título igual a otro para quien lo lee: sin mayúsculas ni espacios de más. */
    public static function plain(string $title): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $title)));
    }
}
