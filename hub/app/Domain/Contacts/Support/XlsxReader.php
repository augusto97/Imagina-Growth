<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use XMLReader;
use ZipArchive;

/**
 * Primera hoja de un libro de Excel (.xlsx) como filas de texto, sin dependencias (0.33.0, revisión de módulos K15).
 *
 * Lee el XML del zip en flujo (`zip://`), así un archivo grande no se carga entero. Las fechas (celdas con formato de
 * fecha) salen como `Y-m-d`, los números enteros sin notación científica (un teléfono guardado como número no pierde
 * dígitos) y las filas vacías se saltan. Topes: `MAX_ROWS` filas, `MAX_COLUMNS` columnas y `MAX_CELL` caracteres.
 *
 * Un .xlsx de pocos KB puede inflarse a gigas (un texto compartido largo repetido en millones de celdas): lo que se va
 * guardando en memoria se cuenta (el texto más `CELL_COST` por celda) y, pasado `MAX_OUTPUT_BYTES`, el archivo es
 * «demasiado grande» (`too_large`), igual que un libro que declara partes enormes.
 */
final class XlsxReader
{
    public const MAX_ROWS = 100_000;

    public const MAX_COLUMNS = 200;

    public const MAX_CELL = 1000;

    /** Tamaño máximo declarado de una parte del libro sin comprimir (protege de un zip que se infla). */
    private const MAX_PART_BYTES = 256 * 1024 * 1024;

    private const MAX_STRINGS_BYTES = 64 * 1024 * 1024;

    /** Tope de lo que la hoja deja en memoria: el texto de las celdas más `CELL_COST` por cada una. */
    public const MAX_OUTPUT_BYTES = 64 * 1024 * 1024;

    /** Celdas que puede tener el CSV que sale de la hoja (filas por el ancho): las vacías también ocupan memoria. */
    public const MAX_CELLS = 2_000_000;

    /** Lo que PHP gasta por cada texto guardado además de sus letras (cadena y posición en el arreglo), redondeado. */
    private const CELL_COST = 48;

    /** Lo más que se junta de una celda o un texto compartido antes de recortarlo a `MAX_CELL` caracteres. */
    private const MAX_RAW_CELL = self::MAX_CELL * 4;

    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** Formatos de número de Excel que son fechas (ECMA-376, 18.8.30). */
    private const DATE_FORMATS = [14, 15, 16, 17, 18, 19, 20, 21, 22, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 45, 46, 47, 50, 51, 52, 53, 54, 55, 56, 57, 58];

    public static function isXlsx(string $path): bool
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }
        $ok = $zip->locateName('xl/workbook.xml') !== false;
        $zip->close();

        return $ok;
    }

    /**
     * @param  int  $maxBytes  tope de memoria de la hoja (`MAX_OUTPUT_BYTES`; las pruebas lo bajan)
     * @return list<array<int, string>> filas con su columna (0 = A), sin las vacías; hasta `MAX_ROWS` + 2
     *
     * @throws UnreadableContactFile
     */
    public static function rows(string $path, int $maxBytes = self::MAX_OUTPUT_BYTES): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new UnreadableContactFile('zip');
        }
        try {
            [$sheet, $date1904] = self::workbook($zip, $path);
            foreach ([$sheet, 'xl/sharedStrings.xml', 'xl/styles.xml'] as $part) {
                $stat = $zip->statName($part);
                if ($stat !== false && $stat['size'] > self::MAX_PART_BYTES) {
                    throw new UnreadableContactFile('too_large');
                }
            }
            $strings = self::sharedStrings($zip, $path, min($maxBytes, self::MAX_STRINGS_BYTES));
            $dateStyles = self::dateStyles($zip, $path);
        } finally {
            $zip->close();
        }

        return self::sheet($path, $sheet, $strings, $dateStyles, $date1904, $maxBytes);
    }

    /** Índice de columna (0 = A) de una referencia como «AB12»; null si no trae letras. */
    public static function column(string $ref): ?int
    {
        if (preg_match('/^([A-Z]{1,3})/i', $ref, $m) !== 1) {
            return null;
        }
        $n = 0;
        foreach (str_split(strtoupper($m[1])) as $letter) {
            $n = $n * 26 + (ord($letter) - 64);
        }

        return $n - 1;
    }

    /** Letras de una columna (0 = A). */
    public static function letters(int $index): string
    {
        $out = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $out = chr(65 + ($n - 1) % 26).$out;
        }

        return $out;
    }

    /** Un número de Excel como texto: entero sin notación científica; si no, tal cual. */
    public static function number(string $raw): string
    {
        if (! is_numeric($raw)) {
            return $raw;
        }
        $value = (float) $raw;
        if (floor($value) === $value && abs($value) < 1e15) {
            return sprintf('%.0f', $value);
        }

        return $raw;
    }

    /** Número de serie de una fecha de Excel → `Y-m-d`. */
    public static function date(float $serial, bool $date1904 = false): string
    {
        $base = $date1904 ? '1904-01-01' : '1899-12-30';

        return (new \DateTimeImmutable($base))->modify('+'.(int) floor($serial).' days')->format('Y-m-d');
    }

    /** @return array{string, bool} la primera hoja y si el libro usa el sistema de fechas de 1904 */
    private static function workbook(ZipArchive $zip, string $path): array
    {
        $reader = self::open($path, 'xl/workbook.xml');
        $rid = null;
        $date1904 = false;
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($reader->localName === 'workbookPr') {
                $date1904 = in_array(strtolower((string) $reader->getAttribute('date1904')), ['1', 'true'], true);
            } elseif ($reader->localName === 'sheet') {
                $rid = $reader->getAttributeNs('id', self::NS_REL);
                break;
            }
        }
        $reader->close();

        $sheet = 'xl/worksheets/sheet1.xml';
        if ($rid !== null && $zip->locateName('xl/_rels/workbook.xml.rels') !== false) {
            $rels = self::open($path, 'xl/_rels/workbook.xml.rels');
            while ($rels->read()) {
                if ($rels->nodeType === XMLReader::ELEMENT && $rels->localName === 'Relationship' && $rels->getAttribute('Id') === $rid) {
                    $target = (string) $rels->getAttribute('Target');
                    $sheet = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                    break;
                }
            }
            $rels->close();
        }
        if (str_contains($sheet, '..') || $zip->locateName($sheet) === false) {
            throw new UnreadableContactFile('no_sheet');
        }

        return [$sheet, $date1904];
    }

    /** @return list<string> */
    private static function sharedStrings(ZipArchive $zip, string $path, int $maxBytes): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }
        $reader = self::open($path, 'xl/sharedStrings.xml');
        $strings = [];
        $current = null;
        $phonetic = 0;
        $bytes = 0;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->localName === 'si') {
                    $current = '';
                    if ($reader->isEmptyElement) {
                        $strings[] = '';
                        $current = null;
                    }
                } elseif ($reader->localName === 'rPh' && ! $reader->isEmptyElement) {
                    $phonetic++;
                } elseif ($reader->localName === 't' && $current !== null && $phonetic === 0 && strlen($current) < self::MAX_RAW_CELL) {
                    $current .= $reader->readString();
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->localName === 'si' && $current !== null) {
                    $bytes += strlen($current) + self::CELL_COST;
                    if ($bytes > $maxBytes) {
                        $reader->close();
                        throw new UnreadableContactFile('too_large');
                    }
                    $strings[] = mb_substr($current, 0, self::MAX_CELL);
                    $current = null;
                } elseif ($reader->localName === 'rPh') {
                    $phonetic = max(0, $phonetic - 1);
                }
            }
        }
        $reader->close();

        return $strings;
    }

    /** @return array<int, true> los estilos de celda (posición en `cellXfs`) con formato de fecha */
    private static function dateStyles(ZipArchive $zip, string $path): array
    {
        if ($zip->locateName('xl/styles.xml') === false) {
            return [];
        }
        $reader = self::open($path, 'xl/styles.xml');
        $custom = [];
        $styles = [];
        $inXfs = false;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->localName === 'numFmt') {
                    $custom[(int) $reader->getAttribute('numFmtId')] = (string) $reader->getAttribute('formatCode');
                } elseif ($reader->localName === 'cellXfs') {
                    $inXfs = ! $reader->isEmptyElement;
                } elseif ($reader->localName === 'xf' && $inXfs) {
                    $styles[] = (int) $reader->getAttribute('numFmtId');
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'cellXfs') {
                $inXfs = false;
            }
        }
        $reader->close();

        $dates = [];
        foreach ($styles as $index => $format) {
            if (in_array($format, self::DATE_FORMATS, true) || (isset($custom[$format]) && self::isDateFormat($custom[$format]))) {
                $dates[$index] = true;
            }
        }

        return $dates;
    }

    /** Un formato propio es de fecha si, sin lo que va entre comillas ni entre corchetes, trae día o año. */
    private static function isDateFormat(string $code): bool
    {
        $clean = (string) preg_replace(['/"[^"]*"/', '/\[[^\]]*\]/', '/\\\\./'], '', $code);

        return preg_match('/[dy]/i', $clean) === 1;
    }

    /**
     * @param  list<string>  $strings
     * @param  array<int, true>  $dateStyles
     * @return list<array<int, string>>
     */
    private static function sheet(string $path, string $sheet, array $strings, array $dateStyles, bool $date1904, int $maxBytes): array
    {
        $reader = self::open($path, $sheet);
        $rows = [];
        $used = 0;
        $row = [];
        $col = -1;
        $type = 'n';
        $style = 0;
        $value = '';
        $inCell = false;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 'row':
                        $row = [];
                        $col = -1;
                        break;
                    case 'c':
                        $ref = $reader->getAttribute('r');
                        $col = ($ref !== null ? self::column($ref) : null) ?? $col + 1;
                        $type = (string) ($reader->getAttribute('t') ?? 'n');
                        $style = (int) $reader->getAttribute('s');
                        $value = '';
                        $inCell = ! $reader->isEmptyElement;
                        break;
                    case 'v':
                        if ($inCell) {
                            $value = $reader->readString();
                        }
                        break;
                    case 't':
                        if ($inCell && $type === 'inlineStr' && strlen($value) < self::MAX_RAW_CELL) {
                            $value .= $reader->readString();
                        }
                        break;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->localName === 'c' && $inCell) {
                    $inCell = false;
                    if ($col >= 0 && $col < self::MAX_COLUMNS) {
                        $text = self::cell($value, $type, isset($dateStyles[$style]), $strings, $date1904);
                        if ($text !== '') {
                            $used += strlen($text) + self::CELL_COST;
                            if ($used > $maxBytes) {
                                $reader->close();
                                throw new UnreadableContactFile('too_large');
                            }
                            $row[$col] = $text;
                        }
                    }
                } elseif ($reader->localName === 'row') {
                    if ($row !== []) {
                        $rows[] = $row;
                        // El encabezado, MAX_ROWS filas y una más para saber que el archivo sigue.
                        if (count($rows) > self::MAX_ROWS + 1) {
                            break;
                        }
                    }
                } elseif ($reader->localName === 'sheetData') {
                    break;
                }
            }
        }
        $reader->close();

        return $rows;
    }

    /** @param  list<string>  $strings */
    private static function cell(string $value, string $type, bool $isDate, array $strings, bool $date1904): string
    {
        $text = match ($type) {
            's' => $strings[(int) $value] ?? '',
            'inlineStr', 'str' => $value,
            'b' => $value === '1' ? 'TRUE' : 'FALSE',
            'e' => '',
            'd' => substr($value, 0, 10),
            default => $isDate && is_numeric($value) ? self::date((float) $value, $date1904) : self::number($value),
        };

        return mb_substr(trim($text), 0, self::MAX_CELL);
    }

    private static function open(string $path, string $part): XMLReader
    {
        $reader = XMLReader::open('zip://'.$path.'#'.$part, null, LIBXML_NONET | LIBXML_COMPACT);
        if (! $reader instanceof XMLReader) {
            throw new UnreadableContactFile('xml');
        }

        return $reader;
    }
}
