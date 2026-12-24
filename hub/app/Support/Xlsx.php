<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Onsite\Support\ReadableColor;
use DateTimeInterface;
use RuntimeException;
use XMLWriter;
use ZipArchive;

/**
 * Una tabla en una hoja de Excel (.xlsx), sin dependencias (0.91.0): el título arriba, el encabezado fijo con su filtro y las fechas como
 * fechas, para ordenarlas. La abren Excel, Google Sheets y LibreOffice.
 *
 * **Un texto es siempre un texto:** va escrito como tal (`inlineStr`) y con formato de texto, así uno que empieza por `=`, `+`, `-` o `@` no se
 * vuelve una fórmula ni al editarlo. Se escribe en el disco por partes: miles de filas no se juntan en memoria.
 */
final class Xlsx
{
    /** Lo más que Excel admite en una celda es 32.767. */
    private const MAX_CELL = 32000;

    private const TITLE = 1;

    private const INTRO = 2;

    private const HEAD = 3;

    private const STYLES = ['text' => 4, 'number' => 5, 'date' => 6, 'datetime' => 7];

    /**
     * @param  string  $path  dónde queda el archivo
     * @param  string  $sheet  el nombre de la hoja
     * @param  list<array{label: string, width?: int, type?: 'text'|'number'|'date'|'datetime'}>  $columns
     * @param  iterable<list<string|int|float|bool|DateTimeInterface|null>>  $rows  una fecha va en la hora en que se quiere leer
     * @param  list<string>  $above  lo que va encima de la tabla: el título y una o dos líneas
     * @param  string  $color  el del encabezado (`#RRGGBB`)
     * @return int cuántas filas
     */
    public static function write(string $path, string $sheet, array $columns, iterable $rows, array $above = [], string $color = '#1F2937'): int
    {
        $part = (string) tempnam(sys_get_temp_dir(), 'hoja');
        try {
            [$count, $head] = self::sheet($part, $columns, $rows, $above);
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('xlsx');
            }
            $name = mb_substr(trim((string) preg_replace('/[\[\]:*?\/\\\\\']/u', ' ', $sheet)), 0, 31) ?: 'Hoja1';
            $range = "'".htmlspecialchars($name, ENT_XML1)."'!\$A\$".$head.':$'.self::letters(count($columns) - 1).'$'.($head + $count);
            $main = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
            $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            foreach ([
                '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                    .'<Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="'.$main.'.sheet.main+xml"/>'
                    .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="'.$main.'.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="'.$main.'.styles+xml"/></Types>',
                '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="'.$rel.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
                'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="'.$rel.'"><sheets><sheet name="'.htmlspecialchars($name, ENT_XML1).'" sheetId="1" r:id="rId1"/></sheets>'
                    .'<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">'.$range.'</definedName></definedNames></workbook>',
                'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="'.$rel.'/worksheet" Target="worksheets/sheet1.xml"/>'
                    .'<Relationship Id="rId2" Type="'.$rel.'/styles" Target="styles.xml"/></Relationships>',
                'xl/styles.xml' => self::styles($color),
            ] as $file => $xml) {
                $zip->addFromString($file, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.$xml);
            }
            $zip->addFile($part, 'xl/worksheets/sheet1.xml');
            if (! $zip->close()) {
                throw new RuntimeException('xlsx');
            }

            return $count;
        } finally {
            @unlink($part);
        }
    }

    /**
     * @param  list<array{label: string, width?: int, type?: string}>  $columns
     * @param  iterable<list<string|int|float|bool|DateTimeInterface|null>>  $rows
     * @param  list<string>  $above
     * @return array{0: int, 1: int} cuántas filas y en cuál quedó el encabezado
     */
    private static function sheet(string $file, array $columns, iterable $rows, array $above): array
    {
        $xml = new XMLWriter;
        $xml->openUri($file);
        $xml->startDocument('1.0', 'UTF-8', 'yes');
        $xml->startElement('worksheet');
        $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $xml->writeRaw('<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>');
        $head = $above === [] ? 1 : count($above) + 2; // con un renglón de aire
        $xml->writeRaw('<sheetViews><sheetView showGridLines="0" workbookViewId="0"><pane ySplit="'.$head.'" topLeftCell="A'.($head + 1).'" activePane="bottomLeft" state="frozen"/>'
            .'<selection pane="bottomLeft" activeCell="A'.($head + 1).'" sqref="A'.($head + 1).'"/></sheetView></sheetViews><cols>');
        foreach ($columns as $i => $column) {
            $xml->writeRaw('<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.($column['width'] ?? 18).'" customWidth="1"/>');
        }
        $xml->writeRaw('</cols>');
        $xml->startElement('sheetData');
        foreach ($above as $i => $line) {
            self::row($xml, $i + 1, [$line], [$i === 0 ? self::TITLE : self::INTRO], $i === 0 ? 26 : null);
        }
        self::row($xml, $head, array_column($columns, 'label'), array_fill(0, count($columns), self::HEAD), 22);
        $types = array_map(fn (array $c): int => self::STYLES[$c['type'] ?? 'text'] ?? self::STYLES['text'], $columns);
        $count = 0;
        foreach ($rows as $row) {
            self::row($xml, $head + ++$count, $row, $types);
            if ($count % 200 === 0) {
                $xml->flush();
            }
        }
        $xml->endElement();
        $xml->writeRaw('<autoFilter ref="A'.$head.':'.self::letters(count($columns) - 1).($head + $count).'"/><pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
            .'<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>');
        $xml->endElement();
        $xml->endDocument();
        $xml->flush();

        return [$count, $head];
    }

    /**
     * @param  list<string|int|float|bool|DateTimeInterface|null>  $cells
     * @param  list<int>  $styles
     */
    private static function row(XMLWriter $xml, int $number, array $cells, array $styles, ?int $height = null): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $number);
        if ($height !== null) {
            $xml->writeAttribute('ht', (string) $height);
            $xml->writeAttribute('customHeight', '1');
        }
        foreach ($cells as $i => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $xml->startElement('c');
            $xml->writeAttribute('r', self::letters($i).$number);
            $xml->writeAttribute('s', (string) ($styles[$i] ?? self::STYLES['text']));
            if (is_int($value) || is_float($value) || $value instanceof DateTimeInterface) {
                $xml->writeElement('v', self::number($value));
            } else {
                $xml->writeAttribute('t', 'inlineStr');
                $xml->startElement('is');
                $xml->startElement('t');
                $xml->writeAttribute('xml:space', 'preserve');
                $xml->text(self::text(is_bool($value) ? ($value ? __('Sí') : __('No')) : $value));
                $xml->endElement();
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endElement();
    }

    /** Una fecha es el número de días desde el origen de Excel. Con todos sus decimales: con seis, las cuatro de la tarde salen como las 3:59. */
    private static function number(int|float|DateTimeInterface $value): string
    {
        return $value instanceof DateTimeInterface ? rtrim(rtrim(sprintf('%.10F', ($value->getTimestamp() + $value->getOffset()) / 86400 + 25569), '0'), '.') : (string) $value;
    }

    /** Lo que no cabe en un XML se va, y `_x0041_` escrito por alguien no se lee como una letra. */
    private static function text(string $value): string
    {
        $clean = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($value, 'UTF-8'));

        return mb_substr((string) preg_replace('/_(?=x[0-9A-Fa-f]{4}_)/', '_x005F_', $clean), 0, self::MAX_CELL);
    }

    private static function styles(string $color): string
    {
        $color = preg_match('/^#[0-9A-Fa-f]{6}$/', $color) === 1 ? strtoupper($color) : '#1F2937';
        [$fill, $on] = ['FF'.substr($color, 1), 'FF'.substr(ReadableColor::on($color, '#FFFFFF'), 1)];
        $xf = fn (int $num, int $font, int $fill, int $border, string $align = ''): string => '<xf numFmtId="'.$num.'" fontId="'.$font.'" fillId="'.$fill.'" borderId="'.$border.'" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"'
            .($align === '' ? '/>' : ' applyAlignment="1"><alignment '.$align.'/></xf>');

        return '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="2"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/><numFmt numFmtId="165" formatCode="dd/mm/yyyy\ hh:mm"/></numFmts>'
            .'<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="16"/><name val="Calibri"/></font><font><sz val="10"/><color rgb="FF6B7280"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="'.$on.'"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="'.$fill.'"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color rgb="FFE5E7EB"/></bottom><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="8">'.$xf(0, 0, 0, 0).$xf(49, 1, 0, 0).$xf(49, 2, 0, 0).$xf(49, 3, 2, 0, 'vertical="center"').$xf(49, 0, 0, 1, 'vertical="top"').$xf(0, 0, 0, 1, 'vertical="top" horizontal="left"')
            .$xf(164, 0, 0, 1, 'vertical="top" horizontal="left"').$xf(165, 0, 0, 1, 'vertical="top" horizontal="left"').'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    /** La columna 0 es la A. */
    private static function letters(int $index): string
    {
        $out = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $out = chr(65 + ($n - 1) % 26).$out;
        }

        return $out;
    }
}
