<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Models\LeadImport;
use Generator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

/**
 * El archivo «filas para revisar» de un embudo traído (0.92.0): cada fila que no entró, o que entró distinta, tal como venía, con su
 * número, si entró y qué pasó. Se corrigen ahí las que no entraron y se sube el mismo archivo: `ReadFile` salta las que dicen que sí. Se
 * guarda por partes cifradas, una por lote, y se borra a los `LeadImport::DAYS` días.
 */
final class IssueFile
{
    /** Los títulos de las columnas que se agregan: con ellos se reconoce uno de estos archivos cuando vuelve. */
    public const ROW = 'Fila';

    public const ENTERED = '¿Entró?';

    public const REASON = 'Qué pasó';

    /** @return array{array<int, string>, string, string, string} cómo venía la fila, su número, si entró y qué pasó */
    public static function row(Step $step, SheetFacts $sheet, string $message): array
    {
        return [$step->row->cells, $sheet->place($step->row->line), $step->enters() ? 'Sí' : 'No', $message];
    }

    /**
     * Guarda las de un lote. El número de la parte queda en la importación, sin guardarla: va con lo demás del lote.
     *
     * @param  list<array{array<int, string>, string, string, string}>  $rows
     */
    public static function add(LeadImport $import, array $rows): void
    {
        if ($rows !== []) {
            self::disk()->put(self::path($import, ++$import->issue_parts), Crypt::encryptString((string) json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE)));
        }
    }

    public static function available(LeadImport $import): bool
    {
        return $import->issue_parts > 0 && ($import->finished_at ?? $import->updated_at)?->gt(now()->subDays(LeadImport::DAYS)) === true && self::disk()->exists(self::path($import, 1));
    }

    /**
     * @param  list<string>  $headers
     * @return Generator<int, list<string>> las filas del archivo, empezando por los títulos
     */
    public static function rows(LeadImport $import, array $headers): Generator
    {
        // Las columnas que ya se habían agregado (es uno de estos, corregido) no se repiten.
        $keep = array_keys(array_diff($headers, [self::ROW, self::ENTERED, self::REASON]));
        yield [...array_values(array_map(fn (int $i) => $headers[$i], $keep)), self::ROW, self::ENTERED, self::REASON];
        for ($part = 1; $part <= $import->issue_parts; $part++) {
            $content = self::disk()->get(self::path($import, $part));
            $rows = $content !== null ? json_decode(Crypt::decryptString($content), true) : null;
            foreach (is_array($rows) ? $rows : [] as [$cells, $line, $entered, $reason]) {
                yield [...array_map(fn (int $i) => (string) ($cells[$i] ?? ''), $keep), (string) $line, (string) $entered, (string) $reason];
            }
        }
    }

    /**
     * Quita unas filas del archivo: las de una persona que pidió borrar sus datos.
     *
     * @param  list<int>  $lines
     */
    public static function without(LeadImport $import, array $lines): void
    {
        $sheet = SheetFacts::from($import->facts['deals'] ?? null);
        $places = $sheet === null ? [] : array_map($sheet->place(...), $lines);
        for ($part = 1; $part <= $import->issue_parts; $part++) {
            $content = self::disk()->get(self::path($import, $part));
            $rows = $content !== null ? json_decode(Crypt::decryptString($content), true) : null;
            $rest = array_values(array_filter(is_array($rows) ? $rows : [], fn (array $row) => ! in_array($row[1], $places, true)));
            if (is_array($rows) && count($rest) < count($rows)) {
                self::disk()->put(self::path($import, $part), Crypt::encryptString((string) json_encode($rest, JSON_INVALID_UTF8_SUBSTITUTE)));
            }
        }
    }

    public static function forget(LeadImport $import): void
    {
        for ($part = 1; $part <= $import->issue_parts; $part++) {
            self::disk()->delete(self::path($import, $part));
        }
        $import->issue_parts = 0;
    }

    private static function path(LeadImport $import, int $part): string
    {
        return $import->folder()."/revisar-{$part}.enc";
    }

    private static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
