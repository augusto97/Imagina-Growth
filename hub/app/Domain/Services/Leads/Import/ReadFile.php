<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Import\Files\OpenFile;
use App\Domain\Services\Leads\Import\Files\Sheet;
use App\Domain\Services\Leads\Import\Files\StoredRows;
use App\Domain\Services\Leads\Import\Files\UnreadableFile;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Workspaces\Models\Workspace;
use Generator;

/**
 * Lee lo que se bajó del otro programa (0.92.0): encuentra la hoja de los negocios y, si vino, la de los contactos, guarda sus filas
 * cifradas y dice qué parece ser cada columna. Las hojas con los mismos títulos (una por año, o un ZIP partido en varios archivos) se
 * juntan en una, y si ninguna columna dice la etapa, el nombre de la hoja sirve de etapa: hay quien lleva «Cotizados» y «Vendidos» en
 * hojas aparte.
 */
final class ReadFile
{
    /** Las mismas de la importación de contactos. */
    public const MAX_ROWS = 100_000;

    /** Filas con las que se sabe de qué es una hoja. */
    private const SAMPLE = 40;

    /**
     * @param  list<array{path: string, name: string}>  $files  el de los negocios y, si se subió aparte, el de los contactos
     *
     * @throws UnreadableFile
     */
    public function handle(LeadImport $import, array $files, Workspace $workspace): void
    {
        $country = (string) ($workspace->setting('default_phone_country', $workspace->country) ?? 'CO');
        $open = [];
        $sheets = [];
        try {
            foreach ($files as $i => $file) {
                $open[] = $opened = new OpenFile($file['path'], $file['name']);
                foreach ($opened->sheets() as $sheet) {
                    $sheets[] = ['sheet' => $sheet, 'second' => $i > 0, ...self::look($sheet, $country)];
                }
            }
            if ($sheets === []) {
                throw new UnreadableFile('empty');
            }
            $deals = self::deals($sheets);
            $main = $sheets[$deals[0]];
            if ($main['filled'] === 0) {
                throw new UnreadableFile('headers');
            }
            if ($main['filled'] < 2) {
                throw new UnreadableFile('one_column');
            }
            $people = self::people($sheets, $deals);
            $facts = [
                'deals' => $this->store($import, 'deals', array_map(fn (int $i) => $sheets[$i]['sheet'], $deals), $country)->toArray(),
                'people' => $people === [] ? null : $this->store($import, 'people', array_map(fn (int $i) => $sheets[$i]['sheet'], $people), $country)->toArray(),
                // Lo que venía y no se leyó: se dice, para que nadie crea que entró.
                'unread' => array_merge(...array_map(fn (OpenFile $file) => $file->unread, $open)),
                'other_sheets' => array_values(array_map(fn (array $s) => $s['sheet']->name, array_diff_key($sheets, array_flip([...$deals, ...$people])))),
            ];
        } finally {
            array_map(fn (OpenFile $file) => $file->close(), $open);
        }
        $import->forceFill(['facts' => $facts, 'path' => $import->folder()]);
    }

    /**
     * El de los contactos cuando se sube después: completa los negocios que no traen el teléfono ni el correo.
     *
     * @param  array{path: string, name: string}  $file
     *
     * @throws UnreadableFile
     */
    public function addPeople(LeadImport $import, array $file, Workspace $workspace): void
    {
        $country = (string) ($workspace->setting('default_phone_country', $workspace->country) ?? 'CO');
        $opened = new OpenFile($file['path'], $file['name']);
        try {
            $sheets = array_map(fn (Sheet $sheet) => ['sheet' => $sheet, 'second' => true, ...self::look($sheet, $country)], $opened->sheets());
            $people = $sheets === [] ? [] : self::people($sheets, []);
            if ($people === []) {
                throw new UnreadableFile('no_people');
            }
            $facts = $this->store($import, 'people', array_map(fn (int $i) => $sheets[$i]['sheet'], $people), $country)->toArray();
        } finally {
            $opened->close();
        }
        $import->forceFill(['facts' => ['people' => $facts] + (array) $import->facts]);
    }

    /**
     * De qué es una hoja, con sus primeras filas.
     *
     * @return array{deal: int, reach: int, filled: int, keys: list<string>}
     */
    private static function look(Sheet $sheet, string $country): array
    {
        $facts = array_map(fn () => new ColumnFacts($country), $sheet->headers);
        foreach ($sheet->sample(self::SAMPLE) as $cells) {
            foreach ($cells as $i => $cell) {
                ($facts[$i] ?? null)?->see($cell);
            }
        }
        $people = ColumnGuess::for($sheet->headers, $facts, 'people');

        return [
            'deal' => ColumnGuess::dealScore(ColumnGuess::for($sheet->headers, $facts, 'deals')),
            'reach' => count(array_intersect(['phone', 'email'], $people)) * 2 + (array_intersect(['contact_name', 'first_name', 'contact_id'], $people) !== [] ? 1 : 0),
            'filled' => count(array_filter($facts, fn (ColumnFacts $f) => $f->filled > 0)),
            'keys' => array_values(array_unique(array_map(Words::key(...), $sheet->headers))),
        ];
    }

    /**
     * La hoja de los negocios (la que más se parece; si ninguna, la de más columnas del primer archivo) y las que traen los mismos títulos.
     *
     * @param  non-empty-list<array{sheet: Sheet, second: bool, deal: int, reach: int, filled: int, keys: list<string>}>  $sheets
     * @return non-empty-list<int>
     */
    private static function deals(array $sheets): array
    {
        $main = 0;
        foreach ($sheets as $i => $sheet) {
            $better = $sheet['deal'] >= 2 || $sheets[$main]['deal'] >= 2 ? $sheet['deal'] > $sheets[$main]['deal'] : ! $sheet['second'] && $sheet['filled'] > $sheets[$main]['filled'];
            $main = $better ? $i : $main;
        }

        return self::alike($sheets, $main, []);
    }

    /**
     * La de los contactos: con teléfono o correo y con quién es. Sirve para completar los negocios que no los traen.
     *
     * @param  non-empty-list<array{sheet: Sheet, second: bool, deal: int, reach: int, filled: int, keys: list<string>}>  $sheets
     * @param  list<int>  $deals
     * @return list<int>
     */
    private static function people(array $sheets, array $deals): array
    {
        $best = null;
        foreach ($sheets as $i => $sheet) {
            if (in_array($i, $deals, true) || $sheet['reach'] < 3) {
                continue;
            }
            $best = $best === null || [$sheet['second'], $sheet['reach'], $sheet['filled']] > [$sheets[$best]['second'], $sheets[$best]['reach'], $sheets[$best]['filled']] ? $i : $best;
        }

        return $best === null ? [] : self::alike($sheets, $best, $deals);
    }

    /**
     * Esa hoja y las que traen casi los mismos títulos, en su orden.
     *
     * @param  non-empty-list<array{sheet: Sheet, second: bool, deal: int, reach: int, filled: int, keys: list<string>}>  $sheets
     * @param  list<int>  $taken
     * @return non-empty-list<int>
     */
    private static function alike(array $sheets, int $main, array $taken): array
    {
        $keys = $sheets[$main]['keys'];
        $alike = [$main];
        foreach ($sheets as $i => $sheet) {
            if ($i !== $main && ! in_array($i, $taken, true) && ! $sheet['sheet']->untitled && count(array_intersect($keys, $sheet['keys'])) >= 0.8 * max(count($keys), count($sheet['keys']))) {
                $alike[] = $i;
            }
        }
        sort($alike);

        return $alike;
    }

    /** @param  non-empty-list<Sheet>  $sheets */
    private function store(LeadImport $import, string $kind, array $sheets, string $country): SheetFacts
    {
        // Las columnas de todas, por su título: en otra hoja pueden venir en otro orden.
        $headers = [];
        $maps = [];
        foreach ($sheets as $n => $sheet) {
            foreach ($sheet->headers as $i => $header) {
                $key = mb_strtolower($header);
                $headers[$key] ??= ['name' => $header, 'at' => count($headers)];
                $maps[$n][$i] = $headers[$key]['at'];
            }
        }
        $names = array_column($headers, 'name');
        $label = count($sheets) > 1 && $kind === 'deals' ? count($names) : null;
        if ($label !== null) {
            $names[] = __('Hoja');
        }
        // Un archivo «para revisar» que vuelve corregido: lo que ya entró no se lee otra vez.
        $entered = in_array(IssueFile::REASON, $names, true) ? array_search(IssueFile::ENTERED, $names, true) : false;
        $facts = array_map(fn () => new ColumnFacts($country), $names);
        $marks = [];
        $count = 0;
        $truncated = false;
        $rows = (function () use ($sheets, $maps, $label, $entered, $facts, &$marks, &$count, &$truncated): Generator {
            $from = 0;
            foreach ($sheets as $n => $sheet) {
                $marks[] = ['name' => $sheet->name, 'from' => $from];
                $last = $from;
                foreach ($sheet->rows() as $line => $cells) {
                    if ($count === self::MAX_ROWS) {
                        $truncated = true;
                        break 2;
                    }
                    $row = [];
                    if ($entered !== false && Words::key($cells[array_search($entered, $maps[$n] ?? [], true)] ?? '') === 'si') {
                        continue;
                    }
                    foreach ($cells as $i => $cell) {
                        if (isset($maps[$n][$i])) {
                            $row[$maps[$n][$i]] = $cell;
                            $facts[$maps[$n][$i]]->see($cell);
                        }
                    }
                    if ($row === []) {
                        continue;
                    }
                    if ($label !== null) {
                        $row[$label] = $sheet->name;
                        $facts[$label]->see($sheet->name);
                    }
                    $count++;
                    yield $last = $from + $line => $row;
                }
                $from = $last;
            }
        })();
        $parts = StoredRows::write($import, $kind, $rows);
        $guess = ColumnGuess::for($names, $facts, $kind);
        if ($label !== null) {
            $guess[$label] = array_intersect(['stage', 'status'], $guess) === [] ? 'stage' : Fields::IGNORE;
        }

        return new SheetFacts($sheets[0]->name, array_map(fn (ColumnFacts $f, string $name) => $f->present($name), $facts, $names), array_values($guess), $parts, $marks, $count, $truncated, $sheets[0]->untitled);
    }
}
