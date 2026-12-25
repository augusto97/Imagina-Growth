<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Reader;

use App\Domain\Commerce\Feed\FeedProblem;
use Generator;

/**
 * Los productos de un texto con una columna por dato, uno por uno (0.95.0): separado por tabuladores, como lo pide Google, o por comas, punto y
 * coma o barras. Un valor de varios renglones va entre comillas; una comilla suelta (una pantalla de 14") no se come los productos que siguen.
 */
final class TextItems
{
    /** Lo más largo que puede ser un renglón, y cuántos puede ocupar un producto. */
    private const LINE = 2 * 1024 * 1024;

    private const SPAN = 400;

    /** @var resource */
    private $in;

    /** @var non-empty-string */
    private string $separator = "\t";

    private int $width = 0;

    private int $line = 0;

    public function __construct(string $path)
    {
        $this->in = fopen($path, 'rb') ?: throw new FeedProblem('unreadable');
    }

    /** @return Generator<int, array<string, string>> */
    public function each(): Generator
    {
        try {
            $columns = $this->columns();
            $uneven = 0;
            $last = '';
            while (($record = $this->record()) !== null) {
                [$values, $raw] = $record;
                if ($values === []) {
                    continue;
                }
                $short = count($values) < $this->width;
                $uneven += $short ? 1 : 0;
                $last = $raw;
                // Le faltan columnas solo al último y no termina en un salto: el archivo llegó cortado.
                if ($short && $uneven === 1 && feof($this->in) && ! str_ends_with($raw, "\n")) {
                    throw new FeedProblem('broken', ['line' => $this->line]);
                }
                $item = [];
                foreach ($columns as $i => $field) {
                    $value = trim($values[$i] ?? '');
                    if ($value !== '' && ! isset($item[$field])) {
                        $item[$field] = FeedFields::cut($field, $value);
                    }
                }
                if ($item !== []) {
                    yield $item;
                }
            }
        } finally {
            fclose($this->in);
        }
    }

    /**
     * El encabezado: qué dato va en cada columna. Hace falta el nombre del producto y algo que diga cuál es.
     *
     * @return array<int, string>
     */
    private function columns(): array
    {
        do {
            $header = $this->line();
        } while ($header !== null && trim($header) === '');
        if ($header === null) {
            throw new FeedProblem('empty');
        }
        $most = 0;
        foreach (["\t", ',', ';', '|'] as $separator) {
            if (substr_count($header, $separator) > $most) {
                [$most, $this->separator] = [substr_count($header, $separator), $separator];
            }
        }
        $names = str_getcsv(rtrim($header, "\r\n"), $this->separator, '"', '');
        $this->width = count($names);
        $columns = array_filter(array_map(fn (?string $name): ?string => FeedFields::of((string) $name), $names));
        $missing = match (true) {
            ! in_array('title', $columns, true) => 'title',
            array_intersect(['id', 'link', 'sku'], $columns) === [] => 'id',
            default => null,
        };
        if ($missing !== null) {
            throw new FeedProblem('no_columns', ['column' => $missing]);
        }

        return $columns;
    }

    /** @return array{0: list<string>, 1: string}|null los valores del siguiente producto y cómo venía escrito; [] si el renglón está vacío */
    private function record(): ?array
    {
        $raw = $this->line();
        if ($raw === null) {
            return null;
        }
        if (trim($raw) === '') {
            return [[], $raw];
        }
        if (! $this->open($raw)) {
            return [$this->split($raw), $raw];
        }
        // Un valor entre comillas que sigue en el renglón de abajo, o una comilla suelta: solo se sabe buscando dónde cierra.
        [$back, $line] = [ftell($this->in), $this->line];
        $whole = $raw;
        for ($i = 0; $i < self::SPAN && strlen($whole) < self::LINE; $i++) {
            $next = $this->line();
            if ($next === null) {
                break;
            }
            $whole .= $next;
            if (! $this->open($whole)) {
                return [$this->split($whole), $whole];
            }
        }
        fseek($this->in, (int) $back);
        $this->line = $line;

        return [$this->split($raw, loose: true), $raw];
    }

    /** ¿Queda un valor entre comillas sin cerrar? */
    private function open(string $record): bool
    {
        if (! str_contains($record, '"')) {
            return false;
        }
        if ($this->separator !== "\t") {
            return substr_count($record, '"') % 2 === 1;
        }
        // Con tabuladores casi nadie usa comillas para agrupar: solo si le faltan columnas y una empieza con comilla y no la cierra.
        $parts = explode("\t", rtrim($record, "\r\n"));
        $last = end($parts);

        return count($parts) < $this->width && str_starts_with($last, '"') && substr_count($last, '"') % 2 === 1;
    }

    /** @return list<string> */
    private function split(string $record, bool $loose = false): array
    {
        $record = rtrim($record, "\r\n");
        if ($this->separator !== "\t" && ! $loose) {
            return array_map(strval(...), str_getcsv($record, $this->separator, '"', ''));
        }
        $parts = explode($this->separator, $record);
        if (count($parts) > $this->width) {
            $quoted = array_map(strval(...), str_getcsv($record, $this->separator, '"', ''));
            $parts = count($quoted) <= $this->width ? $quoted : $parts;
        }

        return array_map(fn (string $v): string => strlen($v) > 1 && $v[0] === '"' && $v[-1] === '"' && ! str_contains(str_replace('""', '', substr($v, 1, -1)), '"') ? str_replace('""', '"', substr($v, 1, -1)) : $v, $parts);
    }

    private function line(): ?string
    {
        $line = fgets($this->in, self::LINE);
        if ($line === false) {
            return null;
        }
        $this->line++;
        if (strlen($line) >= self::LINE - 1 && ! str_ends_with($line, "\n")) {
            throw new FeedProblem('unknown_format');
        }

        return $line;
    }
}
