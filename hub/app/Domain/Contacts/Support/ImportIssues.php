<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use App\Domain\Contacts\Models\ContactImport;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

/**
 * El archivo «filas para corregir» de una importación (0.78.0): cada fila que no entró o entró incompleta, tal como venía,
 * con su número y qué pasó. Se guarda por partes cifradas (una por lote, así el tamaño del archivo no importa) y se borra
 * sola a los `DAYS` días.
 */
final class ImportIssues
{
    public const DAYS = 7;

    /** Las columnas que se agregan; si el archivo ya las trae (es uno de estos, corregido), no se repiten. */
    private const EXTRA = ['Fila', 'Qué pasó'];

    /** @param  list<list<string>>  $rows  las celdas de cada fila más su número y qué pasó */
    public static function store(ContactImport $import, int $part, array $rows): void
    {
        self::disk()->put(self::dir($import)."/{$part}.enc", Crypt::encryptString((string) json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE)));
    }

    public static function available(ContactImport $import): bool
    {
        return $import->finished_at !== null && $import->finished_at->gt(now()->subDays(self::DAYS)) && self::parts($import) !== [];
    }

    /**
     * Las filas del archivo, empezando por los encabezados.
     *
     * @return \Generator<int, list<string>>
     */
    public static function rows(ContactImport $import): \Generator
    {
        $keep = null;
        foreach (self::parts($import) as $path) {
            $rows = json_decode(Crypt::decryptString((string) self::disk()->get($path)), true);
            foreach (is_array($rows) ? $rows : [] as $row) {
                $extra = array_splice($row, -2);
                // La primera fila guardada son los encabezados.
                $keep ??= array_keys(array_filter($row, fn ($header) => ! in_array($header, self::EXTRA, true)));
                yield array_values(array_map(fn ($cell) => (string) $cell, [...array_map(fn (int $i) => $row[$i] ?? '', $keep), ...$extra]));
            }
        }
    }

    /**
     * @param  list<string>  $headers
     * @return list<string>
     */
    public static function headers(array $headers): array
    {
        return [...$headers, ...self::EXTRA];
    }

    /** Borra las que ya cumplieron su plazo. Devuelve cuántas importaciones. */
    public static function purge(bool $dryRun = false): int
    {
        $count = 0;
        $old = ContactImport::query()->withoutGlobalScopes()->where('issue_parts', '>', 0)->where('updated_at', '<', now()->subDays(self::DAYS));
        foreach ($old->lazyById(200) as $import) {
            $count++;
            if (! $dryRun) {
                self::disk()->deleteDirectory(self::dir($import));
                $import->forceFill(['issue_parts' => 0])->save();
            }
        }

        return $count;
    }

    /** @return list<string> */
    private static function parts(ContactImport $import): array
    {
        return array_values(array_filter(array_map(fn (int $n) => self::dir($import)."/{$n}.enc", $import->issue_parts > 0 ? range(1, $import->issue_parts) : []),
            fn (string $path) => self::disk()->exists($path)));
    }

    private static function dir(ContactImport $import): string
    {
        return "imports/{$import->workspace_id}/{$import->id}-corregir";
    }

    private static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
