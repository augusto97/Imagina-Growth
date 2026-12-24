<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Sheets;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Runners\SheetAppendRunner;
use App\Domain\Intelligence\Ai\Agent\Runners\SheetLookupRunner;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetTable;
use App\Domain\Sheets\Support\SheetText;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lo que manda la pantalla de una acción de hojas, ya revisado (0.90.0, docs/diseno/conexiones-abiertas.md §2.3 y §2.4): lo que va en la acción
 * y lo que va en su hoja (`SheetLink`). Lo mismo se prueba y se guarda.
 *
 * La huella (`hash`) son el archivo, la pestaña y las columnas con lo que lleva cada una: cambiar el nombre o cuándo se usa no obliga a probarla
 * otra vez.
 */
final class SheetDraft
{
    /** Por cuántas columnas se puede buscar. */
    public const SEARCH_MAX = 3;

    public const COLUMNS_MAX = 30;

    private const RESERVED = ['contacto', 'conversacion', 'respuesta', SheetAppendRunner::AGAIN];

    /**
     * @param  array<string, mixed>  $attributes  de `AgentAction`
     * @param  array<string, mixed>  $sheet  de `SheetLink`
     */
    private function __construct(public readonly string $type, public readonly array $attributes, public readonly array $sheet, public readonly string $hash) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  bool  $complete  también el nombre y cuándo se usa (al guardar); al probar todavía no hacen falta
     *
     * @throws ValidationException
     */
    public static function read(array $input, bool $complete = true): self
    {
        $data = Validator::make($input, [
            'type' => ['required', Rule::in(['sheet_lookup', 'sheet_append'])],
            'name' => [$complete ? 'required' : 'nullable', 'string', 'max:'.AgentAction::NAME_MAX],
            'when' => [$complete ? 'required' : 'nullable', 'string', 'max:'.AgentAction::WHEN_MAX],
            'sheet' => ['required', 'array'],
            'sheet.file_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,128}$/'],
            'sheet.file_name' => ['required', 'string', 'max:255'],
            'sheet.tab_id' => ['required', 'integer', 'min:0'],
            'sheet.tab_name' => ['required', 'string', 'max:255'],
            'header_row' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.(SheetTable::HEADER_ROWS - 1)],
            'columns' => ['required', 'array', 'min:1', 'max:'.self::COLUMNS_MAX],
            'columns.*.title' => ['required', 'string', 'max:80'],
            'columns.*.n' => ['sometimes', 'integer', 'min:1', 'max:'.self::COLUMNS_MAX],
            'columns.*.of' => ['sometimes', 'integer', 'min:1', 'max:'.self::COLUMNS_MAX],
            'columns.*.search' => ['sometimes', 'boolean'],
            'columns.*.source' => ['required_if:type,sheet_append', Rule::in(['field', ...SheetAppendRunner::PUTS])],
            'columns.*.field' => ['sometimes', 'nullable', 'array'],
            'columns.*.field.key' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9_]{1,32}$/'],
            'columns.*.field.label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'columns.*.field.type' => ['sometimes', Rule::in(AgentAction::FIELD_TYPES)],
            'columns.*.field.required' => ['sometimes', 'boolean'],
            'columns.*.field.description' => ['sometimes', 'nullable', 'string', 'max:'.AgentAction::FIELD_DESCRIPTION_MAX],
            'columns.*.field.options' => ['sometimes', 'nullable', 'array', 'max:'.AgentAction::OPTIONS_MAX],
            'columns.*.field.options.*' => ['string', 'max:60'],
            'columns.*.field.from_customer' => ['sometimes', 'boolean'],
            'confirm_template' => ['sometimes', 'nullable', 'string', 'max:'.AgentAction::TEMPLATE_MAX],
            'done_template' => ['sometimes', 'nullable', 'string', 'max:'.AgentAction::TEMPLATE_MAX],
        ], [
            'sheet.required' => __('Elige la hoja y la pestaña.'), 'sheet.file_id.required' => __('Elige la hoja y la pestaña.'), 'sheet.tab_id.required' => __('Elige la pestaña.'),
            'columns.required' => __('Elige al menos una columna.'), 'columns.min' => __('Elige al menos una columna.'),
        ], ['name' => __('el nombre'), 'when' => __('cuándo usarla'), 'columns.*.title' => __('el título de la columna'), 'columns.*.field.label' => __('el nombre del dato')])->validate();
        $columns = [];
        foreach (array_values((array) $data['columns']) as $c) {
            $columns[] = ['title' => trim((string) $c['title']), 'n' => (int) ($c['n'] ?? 1), 'of' => max((int) ($c['of'] ?? 1), (int) ($c['n'] ?? 1))] + $c;
        }
        if (count(array_unique(array_map(fn (array $c): string => SheetText::title($c['title']).'#'.$c['n'], $columns))) < count($columns)) {
            throw ValidationException::withMessages(['columns' => __('Hay dos columnas con el mismo título. Ponles nombres distintos en la hoja y vuelve a leerla.')]);
        }

        return $data['type'] === 'sheet_lookup' ? self::lookup($data, $columns) : self::append($data, $columns);
    }

    /** La acción armada sin guardar, con su hoja, para probarla. */
    public function action(Workspace $workspace): AgentAction
    {
        $action = new AgentAction(['workspace_id' => $workspace->id, 'type' => $this->type, 'key' => 'prueba', 'status' => 'draft', 'version_hash' => $this->hash, 'request' => []] + $this->attributes);
        $action->id = str_repeat('0', 26);

        return $action->setRelation('sheetLink', new SheetLink(['workspace_id' => $workspace->id] + $this->sheet));
    }

    public function link(): SheetLink
    {
        return new SheetLink($this->sheet);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $columns
     */
    private static function lookup(array $data, array $columns): self
    {
        $columns = array_map(fn (array $c): array => ['title' => $c['title'], 'n' => $c['n'], 'of' => $c['of'], 'search' => (bool) ($c['search'] ?? false)], $columns);
        $by = count(array_filter($columns, fn (array $c): bool => $c['search']));
        if ($by === 0) {
            throw ValidationException::withMessages(['columns' => __('Elige por qué columna busca: la del nombre o la de la referencia.')]);
        }
        if ($by > self::SEARCH_MAX) {
            throw ValidationException::withMessages(['columns' => __('Busca por :max columnas como mucho: elige las que la gente nombra al preguntar.', ['max' => self::SEARCH_MAX])]);
        }

        return self::make($data, ['kind' => 'read', 'fields' => [SheetLookupRunner::field()], 'confirm_template' => null, 'done_template' => null], 'lookup', $columns,
            ['header_row' => (int) ($data['header_row'] ?? 0)], []);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $columns
     */
    private static function append(array $data, array $columns): self
    {
        $fields = $kept = [];
        foreach ($columns as $i => $c) {
            $source = (string) $c['source'];
            if ($source === 'field') {
                $field = self::field((array) ($c['field'] ?? []), $c['title'], $i, array_column($fields, 'key'));
                $fields[] = $field;
                $source = SheetAppendRunner::FIELD.$field['key'];
            }
            $kept[] = ['title' => $c['title'], 'n' => $c['n'], 'of' => $c['of'], 'source' => $source];
        }
        $sources = array_column($kept, 'source');
        if (array_diff($sources, ['code']) === []) {
            throw ValidationException::withMessages(['columns' => __('Elige qué se anota: al menos un dato que pregunte el agente o que ponga la app.')]);
        }
        if (count($fields) > AgentAction::FIELDS_MAX) {
            throw ValidationException::withMessages(['columns' => __('El agente pregunta :max datos como mucho: una persona se cansa antes. Deja los que de verdad necesitas.', ['max' => AgentAction::FIELDS_MAX])]);
        }
        if (count(array_keys($sources, 'code', true)) > 1) {
            throw ValidationException::withMessages(['columns' => __('El código va en una sola columna.')]);
        }
        $done = is_string($data['done_template'] ?? null) && trim($data['done_template']) !== '' ? trim($data['done_template']) : null;
        $confirm = is_string($data['confirm_template'] ?? null) && trim($data['confirm_template']) !== '' ? trim($data['confirm_template']) : null;

        return self::make($data, ['kind' => 'write', 'fields' => $fields, 'confirm_template' => $confirm, 'done_template' => $done], 'append', $kept,
            ['header_row' => (int) ($data['header_row'] ?? 0), 'code' => in_array('code', $sources, true) ? null : SheetAppendRunner::codeTitle()],
            array_map(fn (array $f): array => [$f['key'], $f['type'], $f['options']], $fields));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, mixed>  $options
     * @param  list<mixed>  $shape
     */
    private static function make(array $data, array $attributes, string $use, array $columns, array $options, array $shape): self
    {
        $sheet = (array) $data['sheet'];

        return new self((string) $data['type'], ['name' => trim((string) ($data['name'] ?? '')), 'when' => trim((string) ($data['when'] ?? ''))] + $attributes, [
            'use' => $use, 'subject' => AgentAction::SHEET_SUBJECT, 'file_id' => (string) $sheet['file_id'], 'file_name' => trim((string) $sheet['file_name']),
            'tab_id' => (int) $sheet['tab_id'], 'tab_name' => trim((string) $sheet['tab_name']), 'columns' => $columns, 'options' => $options,
        ], AgentAction::fingerprint((string) $data['type'], [$sheet['file_id'], (int) $sheet['tab_id'], $columns, $shape]));
    }

    /**
     * Lo que pregunta el agente para una columna. Su nombre corto sale de cómo se llama y ya no cambia: con otro habría que probarla otra vez.
     *
     * @param  array<string, mixed>  $f
     * @param  list<string>  $taken
     * @return array{key: string, label: string, type: string, required: bool, description: string|null, options: list<string>, from_customer: bool}
     */
    private static function field(array $f, string $title, int $index, array $taken): array
    {
        $label = trim((string) ($f['label'] ?? ''));
        $label = $label !== '' ? $label : mb_substr($title, 0, 60);
        $type = (string) ($f['type'] ?? 'string');
        $options = array_values(array_unique(array_filter(array_map(fn ($o): string => trim((string) $o), (array) ($f['options'] ?? [])), fn (string $o): bool => $o !== '')));
        if ($type === 'enum' && $options === []) {
            throw ValidationException::withMessages(["columns.$index.field.options" => __('Escribe las opciones de la lista.')]);
        }
        $base = is_string($f['key'] ?? null) && $f['key'] !== '' ? $f['key'] : trim(substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Str::ascii($label))), '_'), 0, 28), '_');
        $base = $base === '' || in_array($base, self::RESERVED, true) ? 'dato' : $base;
        for ($n = 1, $key = $base; in_array($key, $taken, true); $key = $base.'_'.(++$n)) {
        }
        $description = is_string($f['description'] ?? null) ? trim($f['description']) : '';

        return ['key' => $key, 'label' => $label, 'type' => $type, 'required' => (bool) ($f['required'] ?? true), 'description' => $description !== '' ? $description : null,
            'options' => $type === 'enum' ? $options : [], 'from_customer' => (bool) ($f['from_customer'] ?? false)];
    }
}
