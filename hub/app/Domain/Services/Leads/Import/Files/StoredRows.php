<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import\Files;

use App\Domain\Services\Leads\Models\LeadImport;
use Generator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

/**
 * Las filas de un archivo de otro programa, guardadas mientras se decide qué hacer con ellas (0.92.0): por partes, comprimidas y
 * cifradas. Así una de cien mil filas no se carga entera en memoria y, si se corta a la mitad, sigue desde donde iba sin releer lo de
 * antes. Se borran al terminar o a los siete días.
 */
final class StoredRows
{
    private const PART = 1000;

    /**
     * @param  iterable<int, array<int, string>>  $rows  número de fila → celdas con dato
     * @return list<int> la última fila de cada parte
     */
    public static function write(LeadImport $import, string $kind, iterable $rows): array
    {
        $parts = [];
        $part = [];
        foreach ($rows as $line => $cells) {
            $part[] = [$line, $cells];
            if (count($part) === self::PART) {
                $parts[] = self::store($import, $kind, count($parts), $part);
                $part = [];
            }
        }
        if ($part !== []) {
            $parts[] = self::store($import, $kind, count($parts), $part);
        }

        return $parts;
    }

    /**
     * @param  list<int>  $parts  la última fila de cada parte
     * @return Generator<int, array<int, string>> las filas que siguen después de `$after`
     */
    public static function read(LeadImport $import, string $kind, array $parts, int $after = 0): Generator
    {
        foreach ($parts as $i => $last) {
            if ($last <= $after) {
                continue;
            }
            $part = json_decode((string) gzdecode(Crypt::decryptString((string) self::disk()->get(self::path($import, $kind, $i)))), true);
            foreach (is_array($part) ? $part : [] as [$line, $cells]) {
                if ($line > $after) {
                    yield $line => $cells;
                }
            }
        }
    }

    /** Borra las filas; las que hay que revisar (`IssueFile`) se quedan, salvo que se pida borrar todo. */
    public static function forget(LeadImport $import, bool $everything = false): void
    {
        if ($everything) {
            self::disk()->deleteDirectory($import->folder());

            return;
        }
        self::disk()->delete(array_values(array_filter(self::disk()->files($import->folder()), fn (string $path) => preg_match('/\/(deals|people)-\d+\.enc$/', $path) === 1)));
    }

    /** @param  list<array{int, array<int, string>}>  $part */
    private static function store(LeadImport $import, string $kind, int $number, array $part): int
    {
        self::disk()->put(self::path($import, $kind, $number), Crypt::encryptString((string) gzencode((string) json_encode($part, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE), 5)));

        return $part[count($part) - 1][0];
    }

    private static function path(LeadImport $import, string $kind, int $number): string
    {
        return $import->folder()."/{$kind}-{$number}.enc";
    }

    private static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
