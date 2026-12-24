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
 *
 * `sheets` y `each` (0.92.0, «Traer mi embudo») leen cualquier hoja fila por fila, sin guardarla en memoria, con el número que
 * cada fila tiene en Excel, la hora de las fechas y las celdas largas (una nota).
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

    /** Lo más que se junta de una celda o un texto compartido antes de recortarlo: bytes por cada carácter que se guarda. */
    private const RAW_BYTES = 4;

    /** Más hojas que estas en un libro no se miran. */
    private const MAX_SHEETS = 40;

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
        [$sheets, $date1904] = self::book($path);
        $rows = [];
        foreach (self::walk($path, $sheets[0]['part'], $date1904, $maxBytes, self::MAX_COLUMNS, self::MAX_CELL, false) as $row) {
            $rows[] = $row;
            // El encabezado, MAX_ROWS filas y una más para saber que el archivo sigue.
            if (count($rows) > self::MAX_ROWS + 1) {
                break;
            }
        }

        return $rows;
    }

    /**
     * Las hojas a la vista del libro, en su orden (si todas están ocultas, todas).
     *
     * @return list<array{name: string, part: string, hidden: bool}>
     *
     * @throws UnreadableContactFile
     */
    public static function sheets(string $path): array
    {
        [$sheets] = self::book($path);

        return array_values(array_filter($sheets, fn (array $sheet) => ! $sheet['hidden'])) ?: $sheets;
    }

    /**
     * Las filas de una hoja, una por una: número de la fila en Excel → celdas con dato (0 = A). Las fechas con hora la conservan y
     * los números con decimales salen con dos.
     *
     * @return \Generator<int, array<int, string>>
     *
     * @throws UnreadableContactFile
     */
    public static function each(string $path, string $part, int $maxColumns = self::MAX_COLUMNS, int $maxCell = self::MAX_CELL, int $maxBytes = self::MAX_OUTPUT_BYTES): \Generator
    {
        yield from self::walk($path, $part, self::book($path)[1], $maxBytes, $maxColumns, $maxCell, true);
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

    /**
     * Las hojas del libro y si usa el sistema de fechas de 1904. Un libro sin hojas a la mano o que apunta fuera del archivo no se lee.
     *
     * @return array{non-empty-list<array{name: string, part: string, hidden: bool}>, bool}
     *
     * @throws UnreadableContactFile
     */
    private static function book(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new UnreadableContactFile('zip');
        }
        try {
            $reader = self::open($path, 'xl/workbook.xml');
            $found = [];
            $date1904 = false;
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->localName === 'workbookPr') {
                    $date1904 = in_array(strtolower((string) $reader->getAttribute('date1904')), ['1', 'true'], true);
                } elseif ($reader->localName === 'sheet' && count($found) < self::MAX_SHEETS) {
                    $found[] = ['name' => (string) $reader->getAttribute('name'), 'id' => $reader->getAttributeNs('id', self::NS_REL), 'hidden' => in_array($reader->getAttribute('state'), ['hidden', 'veryHidden'], true)];
                }
            }
            $reader->close();

            $targets = [];
            if ($zip->locateName('xl/_rels/workbook.xml.rels') !== false) {
                $rels = self::open($path, 'xl/_rels/workbook.xml.rels');
                while ($rels->read()) {
                    if ($rels->nodeType === XMLReader::ELEMENT && $rels->localName === 'Relationship') {
                        $target = (string) $rels->getAttribute('Target');
                        $targets[(string) $rels->getAttribute('Id')] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                    }
                }
                $rels->close();
            }
            $sheets = [];
            foreach ($found === [] ? [['name' => '', 'id' => null, 'hidden' => false]] : $found as $i => $sheet) {
                $part = $targets[(string) $sheet['id']] ?? 'xl/worksheets/sheet1.xml';
                if (str_contains($part, '..') || $zip->locateName($part) === false) {
                    if ($i === 0) {
                        throw new UnreadableContactFile('no_sheet');
                    }

                    continue;
                }
                $sheets[] = ['name' => $sheet['name'], 'part' => $part, 'hidden' => $sheet['hidden']];
            }
            if ($sheets === []) {
                throw new UnreadableContactFile('no_sheet');
            }
        } finally {
            $zip->close();
        }

        return [$sheets, $date1904];
    }

    /** @return list<string> */
    private static function sharedStrings(string $path, int $maxBytes, int $maxCell): array
    {
        if (self::size($path, 'xl/sharedStrings.xml') === null) {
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
                } elseif ($reader->localName === 't' && $current !== null && $phonetic === 0 && strlen($current) < $maxCell * self::RAW_BYTES) {
                    $current .= $reader->readString();
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->localName === 'si' && $current !== null) {
                    $bytes += strlen($current) + self::CELL_COST;
                    if ($bytes > $maxBytes) {
                        $reader->close();
                        throw new UnreadableContactFile('too_large');
                    }
                    $strings[] = mb_substr($current, 0, $maxCell);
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
    private static function dateStyles(string $path): array
    {
        if (self::size($path, 'xl/styles.xml') === null) {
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
     * @param  bool  $fine  con la hora de las fechas y los decimales con dos cifras
     * @return \Generator<int, array<int, string>> las filas con algo escrito
     */
    private static function walk(string $path, string $sheet, bool $date1904, int $maxBytes, int $maxColumns, int $maxCell, bool $fine): \Generator
    {
        foreach ([$sheet, 'xl/sharedStrings.xml', 'xl/styles.xml'] as $part) {
            if ((self::size($path, $part) ?? 0) > self::MAX_PART_BYTES) {
                throw new UnreadableContactFile('too_large');
            }
        }
        $strings = self::sharedStrings($path, min($maxBytes, self::MAX_STRINGS_BYTES), $maxCell);
        $dateStyles = self::dateStyles($path);
        $reader = self::open($path, $sheet);
        $used = 0;
        $row = [];
        $number = 0;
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
                        $number = max($number + 1, (int) $reader->getAttribute('r'));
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
                        if ($inCell && $type === 'inlineStr' && strlen($value) < $maxCell * self::RAW_BYTES) {
                            $value .= $reader->readString();
                        }
                        break;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->localName === 'c' && $inCell) {
                    $inCell = false;
                    if ($col >= 0 && $col < $maxColumns) {
                        $text = self::cell($value, $type, isset($dateStyles[$style]), $strings, $date1904, $maxCell, $fine);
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
                        yield $number => $row;
                    }
                } elseif ($reader->localName === 'sheetData') {
                    break;
                }
            }
        }
        $reader->close();
    }

    /** @param  list<string>  $strings */
    private static function cell(string $value, string $type, bool $isDate, array $strings, bool $date1904, int $maxCell, bool $fine): string
    {
        $text = match ($type) {
            's' => $strings[(int) $value] ?? '',
            'inlineStr', 'str' => $value,
            'b' => $value === '1' ? 'TRUE' : 'FALSE',
            'e' => '',
            'd' => $fine ? str_replace('T', ' ', substr($value, 0, 19)) : substr($value, 0, 10),
            default => $isDate && is_numeric($value) ? self::date((float) $value, $date1904).($fine ? self::clock((float) $value) : '') : ($fine ? self::plain($value) : self::number($value)),
        };

        return mb_substr(trim($text), 0, $maxCell);
    }

    /** La hora de una fecha de Excel (la parte decimal), o nada si es solo el día. */
    private static function clock(float $serial): string
    {
        $seconds = (int) round(($serial - floor($serial)) * 86400);

        return $seconds > 0 && $seconds < 86400 ? ' '.gmdate('H:i:s', $seconds) : '';
    }

    /** Un número como texto sin dudas: los decimales, con punto y dos cifras (1250.125 no se confunde con un separador de miles). */
    private static function plain(string $raw): string
    {
        $text = self::number($raw);

        return is_numeric($text) && preg_match('/^-?\d+$/', $text) !== 1 ? number_format((float) $text, 2, '.', '') : $text;
    }

    /** Lo que dice el zip que pesa una parte ya abierta; null si no la trae. */
    private static function size(string $path, string $part): ?int
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        $stat = $zip->statName($part);
        $zip->close();

        return $stat === false ? null : (int) $stat['size'];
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
