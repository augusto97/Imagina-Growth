<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use Illuminate\Http\UploadedFile;

/**
 * El archivo de una importación de contactos como texto CSV (0.33.0, revisión de módulos K15): un CSV tal cual, la
 * primera hoja de un Excel (.xlsx) o los contactos del celular (.vcf). La vista previa, el mapeo y el job
 * (`ImportContacts`, con `CsvReader`) no cambian: lo que se guarda cifrado es siempre un CSV.
 */
final class ContactFile
{
    /**
     * @return array{kind: 'csv'|'xlsx'|'vcf', csv: string, dropped: int, truncated: bool}
     *
     * @throws UnreadableContactFile
     */
    public static function read(UploadedFile $file): array
    {
        $path = (string) $file->getRealPath();
        $head = (string) file_get_contents($path, false, null, 0, 4096);

        try {
            if (VcardReader::looksLikeVcard($head)) {
                $cards = VcardReader::read((string) file_get_contents($path));

                return ['kind' => 'vcf', 'csv' => self::csv(VcardReader::HEADERS, $cards['rows']), 'dropped' => $cards['dropped'], 'truncated' => $cards['truncated']];
            }
            if (str_starts_with($head, "PK\x03\x04")) {
                if (! XlsxReader::isXlsx($path)) {
                    throw new UnreadableContactFile('type');
                }

                return ['kind' => 'xlsx', ...self::fromSheet(XlsxReader::rows($path))];
            }
        } catch (UnreadableContactFile $e) {
            throw $e;
        } catch (\Throwable) {
            // XML roto o un zip a medias: se dice en palabras, sin el detalle técnico.
            throw new UnreadableContactFile('xml');
        }
        if (! in_array($file->guessExtension(), ['csv', 'txt'], true)) {
            throw new UnreadableContactFile('type');
        }

        return ['kind' => 'csv', 'csv' => (string) file_get_contents($path), 'dropped' => 0, 'truncated' => false];
    }

    /**
     * La primera fila con datos son los encabezados: una celda vacía se llama «Columna B» y una repetida suma «(2)».
     *
     * @param  list<array<int, string>>  $rows
     * @return array{csv: string, dropped: int, truncated: bool}
     *
     * @throws UnreadableContactFile con más de `XlsxReader::MAX_CELLS` celdas
     */
    public static function fromSheet(array $rows): array
    {
        $first = array_shift($rows) ?? [];
        $width = $first === [] ? 0 : max(array_keys($first)) + 1;
        foreach ($rows as $row) {
            $width = max($width, $row === [] ? 0 : max(array_keys($row)) + 1);
        }
        $headers = [];
        $seen = [];
        for ($i = 0; $i < $width; $i++) {
            $name = trim($first[$i] ?? '');
            $name = $name !== '' ? $name : __('Columna :c', ['c' => XlsxReader::letters($i)]);
            $key = mb_strtolower($name);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $headers[] = $seen[$key] > 1 ? "{$name} ({$seen[$key]})" : $name;
        }
        $truncated = count($rows) > XlsxReader::MAX_ROWS;
        $rows = array_slice($rows, 0, XlsxReader::MAX_ROWS);
        // Una sola celda en la columna 200 vuelve cada fila de 200 columnas: el CSV relleno también tiene tope.
        if ((count($rows) + 1) * $width > XlsxReader::MAX_CELLS) {
            throw new UnreadableContactFile('too_large');
        }
        $lines = array_map(function (array $row) use ($width): array {
            $line = [];
            for ($i = 0; $i < $width; $i++) {
                $line[] = $row[$i] ?? '';
            }

            return $line;
        }, $rows);

        return ['csv' => self::csv($headers, $lines), 'dropped' => 0, 'truncated' => $truncated];
    }

    /**
     * CSV con coma. Los encabezados no llevan «;» ni tabulador: `CsvReader` elige el separador contándolos en la
     * primera línea.
     *
     * @param  list<string>  $headers
     * @param  iterable<list<string>>  $rows
     */
    public static function csv(array $headers, iterable $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new UnreadableContactFile('csv');
        }
        fputcsv($handle, array_map(fn (string $h) => str_replace([';', "\t"], ' ', $h), $headers), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
