<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Testing;

use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Data\SheetChanges;
use App\Domain\Sheets\Data\SheetColumn;
use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Sheets\Data\SheetFile;
use App\Domain\Sheets\Data\SheetGlance;
use App\Domain\Sheets\Data\SheetTab;
use App\Domain\Sheets\Support\SheetsError;

/**
 * Google Sheets de mentira para las pruebas: guarda las hojas en memoria y contesta como el de verdad (mismos motivos, mismas formas).
 *
 *     $sheets = FakeSheets::install();
 *     $sheets->connect($ws->id);
 *     $file = $sheets->file('Precios', ['Lista' => [['Producto', 'Precio'], ['Cemento gris', '$ 32.000']]]);
 *     $sheets->fail('gone');                    // la siguiente llamada falla; fail('busy', 3), las tres siguientes
 *     $sheets->failOn('change', 'rejected');    // la siguiente escritura; failOn('rows', 'connection', after: 1), la de después
 *     $sheets->loseAnswer();                    // la siguiente escritura queda, pero su respuesta se pierde
 *     $sheets->read($file, 'Lista');            // lo que quedó escrito
 *     $sheets->before('change', fn () => …);    // justo antes de la próxima llamada a `change`: la persona ordena la hoja
 *     $sheets->after('change', fn () => throw new SheetsError('connection'));   // quedó escrito, pero la respuesta se perdió
 */
final class FakeSheets implements SheetsApi
{
    /** @var array<string, true> */
    private array $connected = [];

    /** @var array<string, array{name: string, tabs: array<int, array{name: string, rows: list<list<string>>}>}> */
    private array $files = [];

    /** @var array<string, array<int, true>> por archivo, las pestañas que la persona ocultó */
    private array $hidden = [];

    /** @var array{reason: string, times: int}|null */
    private ?array $failure = null;

    /** @var array<string, array{reason: string, after: int}> por método */
    private array $failures = [];

    private bool $lost = false;

    /** @var list<array{0: string, 1: string}> método y archivo de cada llamada que habría ido a Google */
    public array $calls = [];

    /** @var list<array{file: string, tab: int, changes: SheetChanges}> */
    public array $written = [];

    /** @var array<string, list<callable(): mixed>> */
    private array $before = [];

    /** @var array<string, list<callable(): mixed>> */
    private array $after = [];

    private int $next = 0;

    public static function install(): self
    {
        $fake = new self;
        app()->instance(SheetsApi::class, $fake);

        return $fake;
    }

    public function connect(string $workspaceId): self
    {
        $this->connected[$workspaceId] = true;

        return $this;
    }

    public function disconnect(string $workspaceId): self
    {
        unset($this->connected[$workspaceId]);

        return $this;
    }

    /**
     * Una hoja que ya existe, con sus pestañas y lo que se ve en cada celda. Devuelve su id.
     *
     * @param  array<string, list<list<string|int|float>>>  $tabs
     */
    public function file(string $name, array $tabs): string
    {
        $id = 'hoja_de_prueba_'.(++$this->next);
        $this->files[$id] = ['name' => $name, 'tabs' => []];
        foreach ($tabs as $tab => $rows) {
            $this->files[$id]['tabs'][count($this->files[$id]['tabs']) === 0 ? 0 : 1000 + ++$this->next] = ['name' => $tab,
                'rows' => array_map(fn (array $row): array => array_map(strval(...), array_values($row)), array_values($rows))];
        }

        return $id;
    }

    public function fail(string $reason, int $times = 1): self
    {
        $this->failure = $times > 0 ? ['reason' => $reason, 'times' => $times] : null;

        return $this;
    }

    /** Falla la próxima llamada de ese método; con `after`, deja pasar antes esas. */
    public function failOn(string $method, string $reason, int $after = 0): self
    {
        $this->failures[$method] = ['reason' => $reason, 'after' => $after];

        return $this;
    }

    /** La próxima escritura queda en la hoja, pero Google «no contesta». */
    public function loseAnswer(): self
    {
        $this->lost = true;

        return $this;
    }

    /**
     * Algo que pasa una vez, justo antes de la próxima llamada a ese método (o de la que sigue, si se pide dos veces).
     *
     * @param  callable(): mixed  $do
     */
    public function before(string $method, callable $do): self
    {
        $this->before[$method][] = $do;

        return $this;
    }

    /**
     * Algo que pasa una vez, cuando ese método ya hizo lo suyo y antes de que conteste.
     *
     * @param  callable(): mixed  $do
     */
    public function after(string $method, callable $do): self
    {
        $this->after[$method][] = $do;

        return $this;
    }

    /** @return list<list<string>> lo que hay escrito, sin rellenar */
    public function read(string $fileId, string|int $tab = 0): array
    {
        return $this->files[$fileId]['tabs'][is_int($tab) ? $tab : $this->tabId($fileId, $tab)]['rows'];
    }

    public function tabId(string $fileId, string $name): int
    {
        foreach ($this->files[$fileId]['tabs'] as $id => $tab) {
            if ($tab['name'] === $name) {
                return $id;
            }
        }

        throw new \LogicException('La hoja no tiene la pestaña '.$name);
    }

    /**
     * La persona cambia la hoja a mano: recibe las filas y devuelve cómo quedan (ordena, borra, inserta).
     *
     * @param  callable(list<list<string>>): list<list<string>>  $edit
     */
    public function edit(string $fileId, string|int $tab, callable $edit): void
    {
        $id = is_int($tab) ? $tab : $this->tabId($fileId, $tab);
        $this->files[$fileId]['tabs'][$id]['rows'] = array_values($edit($this->files[$fileId]['tabs'][$id]['rows']));
    }

    public function renameTab(string $fileId, string $from, string $to): void
    {
        $this->files[$fileId]['tabs'][$this->tabId($fileId, $from)]['name'] = $to;
    }

    public function hideTab(string $fileId, string $name): void
    {
        $this->hidden[$fileId][$this->tabId($fileId, $name)] = true;
    }

    public function renameFile(string $fileId, string $to): void
    {
        $this->files[$fileId]['name'] = $to;
    }

    public function removeTab(string $fileId, string $name): void
    {
        unset($this->files[$fileId]['tabs'][$this->tabId($fileId, $name)]);
    }

    public function removeFile(string $fileId): void
    {
        unset($this->files[$fileId]);
    }

    public function connected(string $workspaceId): bool
    {
        return isset($this->connected[$workspaceId]);
    }

    public function create(string $workspaceId, string $name, string $tab, array $columns): SheetFile
    {
        $this->called($workspaceId, 'create', '');
        $id = $this->file($name, [$tab => [array_map(fn (SheetColumn $c): string => $c->title, $columns)]]);

        return $this->present($id);
    }

    public function open(string $workspaceId, string $fileId): SheetFile
    {
        $this->called($workspaceId, 'open', $fileId);

        return $this->present($fileId);
    }

    public function addTab(string $workspaceId, string $fileId, string $name, array $columns): SheetTab
    {
        $this->called($workspaceId, 'addTab', $fileId);
        $taken = array_map(fn (array $t): string => mb_strtolower($t['name']), $this->files[$fileId]['tabs']);
        for ($n = 1, $title = $name; in_array(mb_strtolower($title), $taken, true); $title = $name.' '.(++$n)) {
        }
        $id = 1000 + ++$this->next;
        $this->files[$fileId]['tabs'][$id] = ['name' => $title, 'rows' => [array_map(fn (SheetColumn $c): string => $c->title, $columns)]];

        return new SheetTab($id, $title, 1000, 26);
    }

    public function addColumns(string $workspaceId, string $fileId, int $tabId, int $row, int $column, array $columns): void
    {
        $rows = $this->tab($workspaceId, 'addColumns', $fileId, $tabId);
        foreach ($columns as $i => $c) {
            $line = $rows[$row] ?? [];
            $rows[$row] = array_replace(array_fill(0, max(count($line), $column + $i + 1), ''), $line, [$column + $i => $c->title]);
        }
        $this->files[$fileId]['tabs'][$tabId]['rows'] = array_values(array_map(array_values(...), $rows));
    }

    public function rows(string $workspaceId, string $fileId, int $tabId, int $maxRows, int $maxColumns): array
    {
        $rows = array_map(fn (array $row): array => array_slice($row, 0, $maxColumns), array_slice($this->tab($workspaceId, 'rows', $fileId, $tabId), 0, $maxRows));
        while ($rows !== [] && implode('', $rows[count($rows) - 1]) === '') {
            array_pop($rows);
        }
        $width = $rows === [] ? 0 : max(array_map('count', $rows));

        return array_map(fn (array $row): array => array_pad($row, $width, ''), $rows);
    }

    public function columns(string $workspaceId, string $fileId, int $tabId, array $columns, int $maxRows): array
    {
        $rows = array_slice($this->tab($workspaceId, 'columns', $fileId, $tabId), 0, $maxRows);
        $out = [];
        foreach (array_unique($columns) as $column) {
            $out[$column] = array_map(fn (array $row): string => $row[$column] ?? '', $rows);
        }

        return $out;
    }

    public function glance(string $workspaceId, string $fileId, int $tabId, int $headRows, ?int $column = null): SheetGlance
    {
        $rows = $this->tab($workspaceId, 'glance', $fileId, $tabId);
        $codes = $column === null ? [] : array_filter(array_map(fn (array $row): string => $row[$column] ?? '', $rows), fn (string $v): bool => $v !== '');

        return $this->done('glance', new SheetGlance(array_slice($rows, 0, $headRows), $codes));
    }

    public function change(string $workspaceId, string $fileId, int $tabId, SheetChanges $changes, bool $waiting = false): void
    {
        if ($changes->isEmpty()) {
            return;
        }
        $rows = $this->tab($workspaceId, 'change', $fileId, $tabId);
        foreach ($changes->cells as $cell) {
            if (! isset($rows[$cell->row])) {
                throw new SheetsError('rejected');   // la fila ya no está: no queda nada escrito
            }
            $rows[$cell->row] = array_replace(array_fill(0, max(count($rows[$cell->row]), $cell->column + 1), ''), $rows[$cell->row], [$cell->column => self::seen($cell->value)]);
        }
        while ($changes->rows !== [] && $rows !== [] && implode('', $rows[array_key_last($rows)]) === '') {
            array_pop($rows);   // Google agrega después de la última fila que tiene algo
        }
        foreach ($changes->rows as $row) {
            $rows[] = array_map(self::seen(...), $row);
        }
        $this->files[$fileId]['tabs'][$tabId]['rows'] = array_values(array_map(array_values(...), $rows));
        $this->written[] = ['file' => $fileId, 'tab' => $tabId, 'changes' => $changes];
        $this->done('change', null);
        if ($this->lost) {
            $this->lost = false;

            throw new SheetsError('connection');
        }
    }

    /**
     * @template T
     *
     * @param  T  $answer
     * @return T
     */
    private function done(string $method, mixed $answer): mixed
    {
        $do = isset($this->after[$method]) ? array_shift($this->after[$method]) : null;
        if ($do !== null) {
            $do();
        }

        return $answer;
    }

    /** @return list<list<string>> */
    private function tab(string $workspaceId, string $method, string $fileId, int $tabId): array
    {
        $this->called($workspaceId, $method, $fileId);

        return ($this->files[$fileId]['tabs'][$tabId] ?? throw new SheetsError('tab'))['rows'];
    }

    private function called(string $workspaceId, string $method, string $fileId): void
    {
        if (! $this->connected($workspaceId)) {
            throw new SheetsError('auth');
        }
        $do = isset($this->before[$method]) ? array_shift($this->before[$method]) : null;
        if ($do !== null) {
            $do();
        }
        $this->calls[] = [$method, $fileId];
        if (isset($this->failures[$method]) && $this->failures[$method]['after']-- <= 0) {
            $reason = $this->failures[$method]['reason'];
            unset($this->failures[$method]);

            throw new SheetsError($reason);
        }
        if ($this->failure !== null) {
            $reason = $this->failure['reason'];
            $this->failure = $this->failure['times'] > 1 ? ['reason' => $reason, 'times' => $this->failure['times'] - 1] : null;

            throw new SheetsError($reason, $reason === 'busy' ? 30 : null);
        }
        if ($fileId !== '' && ! isset($this->files[$fileId])) {
            throw new SheetsError('gone');
        }
    }

    private function present(string $id): SheetFile
    {
        $tabs = [[], []];
        foreach ($this->files[$id]['tabs'] as $tabId => $tab) {
            $tabs[(int) isset($this->hidden[$id][$tabId])][] = new SheetTab($tabId, $tab['name'], max(1000, count($tab['rows'])), max(26, ...array_map('count', $tab['rows']), ...[0]));
        }

        return new SheetFile($id, $this->files[$id]['name'], 'https://docs.google.com/spreadsheets/d/'.$id.'/edit', ...$tabs);
    }

    /** Como se ve en la hoja. */
    private static function seen(string|int|float|bool|SheetDate|null $value): string
    {
        return match (true) {
            $value === null => '',
            $value instanceof SheetDate => $value->at->format($value->withTime ? 'd/m/Y H:i' : 'd/m/Y'),
            is_bool($value) => $value ? 'VERDADERO' : 'FALSO',
            default => (string) $value,
        };
    }
}
