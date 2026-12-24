<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import\Files;

use App\Domain\Contacts\Support\UnreadableContactFile;
use App\Domain\Contacts\Support\XlsxReader;
use Closure;
use Generator;
use ZipArchive;

/**
 * El archivo que se bajó de otro programa, como hojas (0.92.0, docs/diseno/venta-en-el-chat.md §8). Se mira por dentro, no por el
 * nombre: un CSV con coma, punto y coma, tabulador o barra, en UTF-8, UTF-16 o el de Windows; un Excel, con todas sus hojas; una tabla
 * web guardada como «.xls», que es lo que varios programas llaman Excel; o un ZIP con cualquiera de esos adentro.
 *
 * Nada se descomprime en una carpeta: lo de un ZIP se lee en memoria, con tope de cuántos archivos y de cuánto pesan abiertos, y sus
 * nombres solo sirven para mostrarlos.
 */
final class OpenFile
{
    /** Columnas que se leen: hay programas que exportan todas sus propiedades, usadas o no. */
    public const MAX_COLUMNS = 600;

    /** Letras de una celda: alcanza para una nota larga. */
    public const MAX_CELL = 5000;

    private const MAX_ENTRIES = 50;

    /** Lo que puede pesar todo lo de un ZIP ya abierto. */
    private const MAX_OPENED = 60 * 1024 * 1024;

    /** @var list<string> */
    private array $temporary = [];

    /** @var list<string> lo que venía en el ZIP y no es una hoja que se pueda leer */
    public array $unread = [];

    /** @var list<Sheet> */
    private array $sheets = [];

    /**
     * @throws UnreadableFile
     */
    public function __construct(string $path, string $name)
    {
        try {
            $this->sheets = $this->open($path, $name, false);
        } catch (UnreadableContactFile $e) {
            $this->close();
            throw new UnreadableFile(in_array($e->reason, ['too_large'], true) ? 'too_large' : 'type');
        } catch (UnreadableFile $e) {
            $this->close();
            throw $e;
        }
        if ($this->sheets === []) {
            $this->close();
            throw new UnreadableFile('empty');
        }
    }

    /** @return list<Sheet> */
    public function sheets(): array
    {
        return $this->sheets;
    }

    /** Borra lo que se haya sacado de un ZIP. Después ya no se leen sus hojas. */
    public function close(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }
        $this->temporary = [];
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @return list<Sheet> */
    private function open(string $path, string $name, bool $inside): array
    {
        $head = (string) file_get_contents($path, false, null, 0, 4096);
        if ($head === '') {
            return [];
        }
        if (str_starts_with($head, "\xD0\xCF\x11\xE0")) {
            throw new UnreadableFile('old_excel');
        }
        if (str_starts_with($head, 'PK')) {
            if (XlsxReader::isXlsx($path)) {
                return self::workbook($path, $name);
            }
            if ($inside) {
                throw new UnreadableFile('type');
            }

            return $this->zip($path);
        }
        // Un PDF, una foto o un programa: se sabe por las primeras letras, sin leerlo entero.
        if (preg_match('/^(%PDF|\x89PNG|\xFF\xD8\xFF|GIF8|Rar!|7z\xBC\xAF|\x1F\x8B|MZ|\x7FELF|RIFF)/', $head) === 1) {
            throw new UnreadableFile('type');
        }

        return array_values(array_filter([self::text(self::utf8((string) file_get_contents($path)), $name)]));
    }

    /** @return list<Sheet> */
    private static function workbook(string $path, string $name): array
    {
        $sheets = [];
        $found = XlsxReader::sheets($path);
        foreach ($found as $sheet) {
            $sheets[] = Sheet::from(count($found) > 1 && $sheet['name'] !== '' ? $sheet['name'] : $name, fn () => XlsxReader::each($path, $sheet['part'], self::MAX_COLUMNS, self::MAX_CELL));
        }

        return array_values(array_filter($sheets));
    }

    /** @return list<Sheet> */
    private function zip(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new UnreadableFile('type');
        }
        $sheets = [];
        $opened = 0;
        $locked = false;
        try {
            // Los de Numbers y LibreOffice también son un ZIP, pero por dentro no traen una hoja que se pueda leer.
            if ($zip->locateName('content.xml') !== false || $zip->locateName('Index/Document.iwa') !== false || $zip->locateName('Index.zip') !== false) {
                throw new UnreadableFile('sheet');
            }
            if ($zip->numFiles > self::MAX_ENTRIES * 4) {
                throw new UnreadableFile('too_large');
            }
            for ($i = 0, $read = 0; $i < $zip->numFiles && $read < self::MAX_ENTRIES; $i++) {
                $stat = $zip->statIndex($i);
                $entry = $stat === false ? '' : str_replace('\\', '/', (string) $stat['name']);
                $file = basename($entry);
                if ($stat === false || $entry === '' || str_ends_with($entry, '/') || str_starts_with($file, '.') || str_contains($entry, '__MACOSX')) {
                    continue;
                }
                $read++;
                if (preg_match('/\.(csv|txt|tsv|xlsx|xlsm|xls|html?)$/i', $file) !== 1) {
                    $this->unread[] = mb_substr(mb_scrub($file), 0, 120);

                    continue;
                }
                if (($stat['encryption_method'] ?? 0) !== 0) {
                    $locked = true;

                    continue;
                }
                $opened += (int) $stat['size'];
                if ($opened > self::MAX_OPENED) {
                    throw new UnreadableFile('too_large');
                }
                // El tamaño que dice el ZIP puede ser mentira: se lee hasta ahí y nada más.
                $content = $zip->getFromIndex($i, (int) $stat['size']);
                $label = mb_substr(mb_scrub((string) preg_replace('/\.[a-z]+$/i', '', $file)), 0, 120);
                try {
                    $sheets = [...$sheets, ...($content === false || $content === '' ? [] : $this->open($this->keep($content), $label, true))];
                } catch (UnreadableFile|UnreadableContactFile) {
                    $this->unread[] = mb_substr(mb_scrub($file), 0, 120);
                }
                unset($content);
            }
        } finally {
            $zip->close();
        }
        if ($sheets === []) {
            throw new UnreadableFile($locked ? 'zip_locked' : 'zip');
        }

        return $sheets;
    }

    private function keep(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'igr-embudo-');
        if ($path === false || file_put_contents($path, $content) === false) {
            throw new UnreadableFile('too_large');
        }

        return $this->temporary[] = $path;
    }

    private static function text(string $text, string $name): ?Sheet
    {
        if (trim($text) === '') {
            return null;
        }
        $head = substr($text, 0, 8192);
        if (stripos($head, 'urn:schemas-microsoft-com:office:spreadsheet') !== false) {
            throw new UnreadableFile('old_excel');
        }
        if (preg_match('/^\s*</', $head) === 1 && preg_match('/<table\b/i', $text) === 1) {
            return Sheet::from($name, self::table($text));
        }
        // Letras que nunca trae un texto: es otra cosa con el nombre cambiado.
        if (preg_match_all('/[\x00-\x08\x0E-\x1F]/', $head) > strlen($head) / 200) {
            throw new UnreadableFile('type');
        }
        if (preg_match('/^\s*[{\[<]/', $head) === 1) {
            throw new UnreadableFile('type'); // JSON o una página web
        }

        return Sheet::from($name, self::csv($text));
    }

    /** @return Closure(): Generator<int, array<int, string>> */
    private static function csv(string $text): Closure
    {
        if (! str_contains($text, "\n")) {
            $text = str_replace("\r", "\n", $text);
        }
        $handle = fopen('php://temp/maxmemory:33554432', 'r+');
        if ($handle === false) {
            throw new UnreadableFile('too_large');
        }
        fwrite($handle, $text);
        // Excel anota el separador en la primera fila: «sep=;».
        $hint = preg_match('/^"?sep=(.)"?\s*\r?\n/i', substr($text, 0, 20), $m) === 1 ? $m[1] : null;
        unset($text);
        $delimiter = $hint ?? self::delimiter($handle);

        return function () use ($handle, $delimiter, $hint): Generator {
            rewind($handle);
            $line = 0;
            while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                $line++;
                if ($cells === [null] || ($line === 1 && $hint !== null)) {
                    continue;
                }
                $row = [];
                foreach (array_slice($cells, 0, self::MAX_COLUMNS) as $i => $cell) {
                    if ($cell !== null && $cell !== '') {
                        $row[$i] = strlen($cell) > self::MAX_CELL ? mb_substr($cell, 0, self::MAX_CELL) : $cell;
                    }
                }
                yield $line => $row;
            }
        };
    }

    /**
     * El separador con el que las primeras filas quedan todas con el mismo número de columnas, y con más.
     *
     * @param  resource  $handle
     */
    private static function delimiter($handle): string
    {
        $best = ',';
        $top = 0.0;
        foreach ([',', ';', "\t", '|'] as $delimiter) {
            rewind($handle);
            $widths = [];
            while (count($widths) < 30 && ($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                if ($cells !== [null]) {
                    $widths[] = count($cells);
                }
            }
            if ($widths === []) {
                continue;
            }
            $times = array_count_values($widths);
            arsort($times);
            $columns = (int) array_key_first($times);
            $score = ($times[$columns] / count($widths)) ** 2 * ($columns - 1);
            if ($score > $top) {
                [$best, $top] = [$delimiter, $score];
            }
        }

        return $best;
    }

    /**
     * Una tabla web: cada `<tr>` es una fila.
     *
     * @return Closure(): Generator<int, array<int, string>>
     */
    private static function table(string $html): Closure
    {
        return function () use ($html): Generator {
            $at = 0;
            $line = 0;
            while (preg_match('~<tr\b[^>]*>(.*?)(?=</tr\b|<tr\b|</table\b|\z)~is', $html, $row, PREG_OFFSET_CAPTURE, $at) === 1) {
                $at = $row[0][1] + strlen($row[0][0]);
                $line++;
                preg_match_all('~<t[dh]\b([^>]*)>(.*?)(?=<t[dh]\b|</t[dh]\b|\z)~is', $row[1][0], $found, PREG_SET_ORDER);
                $cells = [];
                $column = 0;
                foreach ($found as [, $attributes, $inner]) {
                    if ($column >= self::MAX_COLUMNS) {
                        break;
                    }
                    $text = html_entity_decode(strip_tags((string) preg_replace('~<br\s*/?>|</p>~i', "\n", $inner)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $text = trim(str_replace("\u{A0}", ' ', $text));
                    if ($text !== '') {
                        $cells[$column] = mb_substr($text, 0, self::MAX_CELL);
                    }
                    $column += preg_match('/colspan\s*=\s*["\']?(\d{1,3})/i', $attributes, $span) === 1 ? max(1, (int) $span[1]) : 1;
                }
                yield $line => $cells;
            }
        };
    }

    /** El texto en UTF-8, venga como venga, con las tildes en su lugar. */
    private static function utf8(string $raw): string
    {
        $from = match (true) {
            str_starts_with($raw, "\xEF\xBB\xBF") => 'UTF-8',
            str_starts_with($raw, "\xFF\xFE") => 'UTF-16LE',
            str_starts_with($raw, "\xFE\xFF") => 'UTF-16BE',
            default => null,
        };
        if ($from === null) {
            // UTF-16 sin su marca: una de cada dos letras es un cero.
            $head = substr($raw, 0, 4000);
            $zeros = [0, 0];
            for ($i = 0, $n = strlen($head); $i < $n; $i++) {
                $zeros[$i % 2] += $head[$i] === "\0" ? 1 : 0;
            }
            $half = max(1, strlen($head) / 2);
            $from = $zeros[1] / $half > 0.4 && $zeros[0] / $half < 0.1 ? 'UTF-16LE' : ($zeros[0] / $half > 0.4 && $zeros[1] / $half < 0.1 ? 'UTF-16BE' : 'UTF-8');
        }
        $text = $from === 'UTF-8' ? $raw : (string) mb_convert_encoding($raw, 'UTF-8', $from);
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        if (! mb_check_encoding($text, 'UTF-8')) {
            // Un texto en UTF-8 con una letra partida no es uno de Windows: solo si las que no cuadran son más que las que sí.
            $scrubbed = mb_scrub($text, 'UTF-8');
            $broken = substr_count($scrubbed, '?') - substr_count($text, '?');
            $right = preg_match_all('/[\xC3-\xF4][\x80-\xBF]/', $text);
            $text = $right > $broken * 4 ? $scrubbed : (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        // «PÃ©rez»: alguien lo abrió en Excel como si fuera de Windows y lo guardó así. Se devuelve a su lugar.
        if (preg_match_all('/Ã[\x{80}-\x{BF}\x{2018}-\x{2122}\x{152}-\x{178}]/u', mb_strcut($text, 0, 200_000)) >= 2) {
            $back = (string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
            $text = mb_check_encoding($back, 'UTF-8') ? $back : $text;
        }

        return $text;
    }
}
