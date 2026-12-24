<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetAnswer;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetProblem;
use App\Domain\Sheets\Data\SheetSnapshot;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetCopy;
use App\Domain\Sheets\Support\SheetSearch;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Sheets\Support\SheetTable;

/**
 * «Buscar en una hoja» (0.90.0, docs/diseno/conexiones-abiertas.md §2.3): el agente dice qué busca y el código lo encuentra en la copia de la
 * hoja (`SheetCopy`). De ahí salen solo las columnas que la persona dejó decir, ni una más: ni a la IA, ni en la prueba, ni en el historial, ni
 * en un error.
 *
 * `SheetLink` (`use = lookup`): `columns` = `[{title, n, of, search}]` (las de `search` son por las que busca, y también se dicen) y
 * `options` = `{header_row, hidden}` (`hidden`: cuántas tiene la hoja que no se dicen, sin decir cuáles).
 */
final class SheetLookupRunner extends SheetRunner implements AnswersFromCopy
{
    /** El único dato que pide. */
    public const FIELD = 'busqueda';

    private const QUERY_MAX = 200;

    public function __construct(private readonly SheetCopy $copies) {}

    /**
     * Como lo guarda `AgentAction::$fields`.
     *
     * @return array{key: string, label: string, type: string, required: bool, description: null, options: list<string>, from_customer: bool}
     */
    public static function field(): array
    {
        return ['key' => self::FIELD, 'label' => __('Qué buscar'), 'type' => 'string', 'required' => true, 'description' => null, 'options' => [], 'from_customer' => false];
    }

    public function type(): string
    {
        return 'sheet_lookup';
    }

    public function schema(AgentAction $action): array
    {
        $link = self::link($action);
        $columns = $link === null ? [] : self::columns($link);
        $by = implode(', ', array_column(array_filter($columns, fn (array $c): bool => $c['search']), 'title'));

        return ['type' => 'object', 'properties' => (object) [self::FIELD => ['type' => 'string', 'description' => mb_substr(
            'Lo que se busca en la hoja del negocio, como estaría escrito ahí: el nombre o la referencia, bien escrito y con pocas palabras («cemento gris 50 kg»), sin saludos ni la pregunta. '
            .'Una sola cosa por búsqueda; si pregunta por varias, búscalas una por una.'.($by === '' ? '' : ' Busca en: '.$by.'.')
            .($columns === [] ? '' : ' Devuelve: '.implode(', ', array_column($columns, 'title')).'.'), 0, 900)]],
            'required' => [self::FIELD], 'additionalProperties' => false];
    }

    public function values(AgentAction $action, array $input): array
    {
        $query = is_scalar($input[self::FIELD] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $input[self::FIELD])), 0, self::QUERY_MAX) : '';

        return SheetSearch::usable($query) ? [[self::FIELD => $query], null]
            : [[], ['field' => self::FIELD, 'message' => __('Falta qué buscar: un nombre o una referencia.'), 'missing' => true]];
    }

    public function summary(ActionCall $call): string
    {
        return __('Buscar «:text» en la hoja «:file».', ['text' => $call->values[self::FIELD] ?? '', 'file' => self::link($call->action)->file_name ?? '']);
    }

    public function preview(ActionCall $call): array
    {
        $link = self::link($call->action);

        return ['busca' => $call->values[self::FIELD] ?? '', 'en' => $link === null ? null : $link->file_name.' · '.$link->tab_name,
            'por' => $link === null ? [] : array_values(array_column(array_filter(self::columns($link), fn (array $c): bool => $c['search']), 'title'))];
    }

    public function run(ActionCall $call): ActionOutcome
    {
        $started = microtime(true);
        $link = self::link($call->action);
        if ($link === null) {
            return (new SheetProblem('gone'))->outcome(self::ms($started));
        }
        try {
            $answer = $this->search($link, (string) ($call->values[self::FIELD] ?? ''));
        } catch (SheetProblem $e) {
            self::failed($link, $e, $call);

            return $e->outcome(self::ms($started));
        }
        self::worked($link, $call);

        return $answer->outcome(self::ms($started));
    }

    public function look(SheetLink $link): void
    {
        $this->read($link, true);
    }

    /**
     * Lo que dice la hoja de eso, con las columnas elegidas.
     *
     * @throws SheetProblem
     */
    public function search(SheetLink $link, string $query): SheetAnswer
    {
        $columns = self::columns($link);
        [$copy, $table, $at] = $this->read($link);
        $by = array_values(array_intersect_key($at, array_filter($columns, fn (array $c): bool => $c['search'])));

        return SheetAnswer::read($table, SheetSearch::find($table, $query, $by), $columns, $at, $copy);
    }

    /**
     * La hoja con las columnas elegidas en su sitio.
     *
     * @return array{0: SheetSnapshot, 1: SheetTable, 2: list<int>}
     *
     * @throws SheetProblem
     */
    private function read(SheetLink $link, bool $now = false): array
    {
        $columns = self::columns($link);
        $of = [$link->workspace_id, $link->file_id, $link->tab_id];
        try {
            $copy = $now ? $this->copies->refresh(...$of) : $this->copies->read(...$of);
            [$table, $place] = self::table($link, $columns, $copy->rows);
            if ($place['problem'] !== null) {
                // La copia puede ser de mientras cambiaban la hoja: antes de darla por rota se mira una vez más.
                $copy = $this->copies->newer(...[...$of, $copy]);
                [$table, $place] = self::table($link, $columns, $copy->rows);
            }
        } catch (SheetsError $e) {
            throw self::problem($e, $link);
        }

        return $place['problem'] === null ? [$copy, $table, $place['at']] : throw new SheetProblem($place['problem'], $place['title'], $link->file_name, $link->tab_name);
    }

    public function present(AgentAction $action): array
    {
        $link = self::link($action);
        $columns = $link === null ? [] : self::columns($link);

        return ['sheet' => SheetProblem::sheet($link), 'columns' => $columns, 'header_row' => (int) ($link->options['header_row'] ?? 0), 'hidden' => (int) ($link->options['hidden'] ?? 0),
            'problem' => SheetProblem::view($action, $link)];
    }

    /**
     * @param  list<array{title: string, n: int, of: int, search: bool}>  $columns
     * @param  list<list<string>>  $rows
     * @return array{0: SheetTable, 1: array{at: list<int>, problem: 'column'|'repeated'|null, title: string}}
     */
    private static function table(SheetLink $link, array $columns, array $rows): array
    {
        $table = SheetTable::read($rows, isset($link->options['header_row']) ? (int) $link->options['header_row'] : null, $columns);

        return [$table, $table->place($columns)];
    }

    /** @return list<array{title: string, n: int, of: int, search: bool}> */
    public static function columns(SheetLink $link): array
    {
        $out = [];
        foreach ($link->columns as $c) {
            if (is_array($c) && is_string($c['title'] ?? null) && $c['title'] !== '') {
                $out[] = ['title' => $c['title'], 'n' => max(1, (int) ($c['n'] ?? 1)), 'of' => max(1, (int) ($c['of'] ?? 1)), 'search' => (bool) ($c['search'] ?? false)];
            }
        }

        return $out;
    }
}
