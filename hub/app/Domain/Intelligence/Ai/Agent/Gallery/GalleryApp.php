<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Gallery;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;

/**
 * Una acción lista para elegir, leída de su archivo (0.90.0, docs/diseno/conexiones-abiertas.md §3): lo que ve la persona (los pasos, lo que
 * pega, lo que manda), la llamada ya armada y qué revisar según lo que conteste esa app.
 *
 * Marcas de la llamada: `[[x]]` se llena una vez, al configurarla (la dirección, la lista elegida, las columnas); `{{x}}`, en cada chat.
 *
 * @phpstan-type AppSource array{method: string, url: string, headers: array<string, string>, body: mixed, items: string|null, value: string, label: string|null, describe: bool,
 *     tree: array{value: string, label: string, parent: string}|null, records: string|null, each: string|null, keys: string|null, type: string|null, empty: string}
 * @phpstan-type AppInput array{key: string, type: string, secret: bool, optional: bool, generate: bool, label: string, help: string|null, placeholder: string|null, default: string|null,
 *     max: int, pattern: string|null, parts: string|null, wrong: string, host: string|null, search: string|null, after: string|null, with: string|null, from: AppSource|null,
 *     manual: array{label: string, help: string, pattern: string, wrong: string}|null}
 * @phpstan-type AppField array{key: string, label: string, type: string, required: bool, description: string|null, options: list<string>, from_customer: bool, example: string, quotes: bool, format: string|null}
 * @phpstan-type AppText array{key: string, label: string, default: string, max: int, lines: int, optional: bool}
 * @phpstan-type AppColumns array{mode: string, from: AppSource|null, start: list<array{title: string, source: string, field: array<string, mixed>|null}>, types: array<string, array{as: mixed, sources: list<string>, field: string|null}>}
 * @phpstan-type AppError array{key: string, status: list<int>, contains: list<string>, equals: string|null, on: string|null, fault: string, sure: bool, fix: string|null, text: string}
 */
final class GalleryApp
{
    /** Lo más largo que se pega si el archivo no dice otra cosa. */
    private const INPUT_MAX = 2000;

    /**
     * @param  list<string>  $search  otras palabras con las que alguien la buscaría
     * @param  string|null  $needs  lo que hay que saber antes de empezar
     * @param  string|null  $other  si también se conecta con un enlace («Otra app»)
     * @param  list<array{text: string, url: string|null}>  $steps  los pasos para sacar la clave, con los botones entre `**`
     * @param  list<string>  $after  lo que falta hacer en esa app después de la prueba
     * @param  list<AppInput>  $inputs  lo que se pega o se elige
     * @param  list<AppField>  $fields  lo que pide el agente en el chat
     * @param  list<AppText>  $texts  los textos que manda, con datos del chat
     * @param  AppColumns|null  $columns  las columnas que llena o las que puede decir
     * @param  array{method: string, url: string, query: array<string, string>, headers: array<string, string>, body: mixed}  $request
     * @param  array{type: string, header: string|null, value: string}|null  $auth
     * @param  array{none: bool, ignore: list<string>, list: string|null, each: string|null, max: int, note: string|null, open: string|null, warn: list<array{key: string, contains: string, text: string}>}  $response
     * @param  bool  $omitEmpty  lo que quedó vacío no se manda
     * @param  string  $strip  las letras que se quitan de lo que dijo el cliente
     * @param  string|null  $confirm  cómo empieza lo que el cliente confirma
     * @param  list<AppError>  $errors  qué revisar; gana el primero que coincida
     */
    private function __construct(
        public readonly string $key,
        public readonly string $app,
        public readonly string $name,
        public readonly string $does,
        public readonly string $group,
        public readonly string $icon,
        public readonly int $position,
        public readonly array $search,
        public readonly string $kind,
        public readonly ?string $needs,
        public readonly ?string $other,
        public readonly array $steps,
        public readonly array $after,
        public readonly array $inputs,
        public readonly string $when,
        public readonly array $fields,
        public readonly array $texts,
        public readonly ?array $columns,
        public readonly array $request,
        public readonly ?array $auth,
        public readonly array $response,
        public readonly bool $omitEmpty,
        public readonly string $strip,
        public readonly ?string $confirm,
        public readonly ?string $done,
        public readonly string $test,
        public readonly string $success,
        public readonly mixed $example,
        public readonly array $errors,
    ) {}

    /** @param  array<string, mixed>  $raw  el archivo, leído */
    public static function fromArray(string $key, array $raw): self
    {
        $request = (array) ($raw['request'] ?? []);
        $auth = is_array($raw['auth'] ?? null) ? $raw['auth'] : null;
        $response = (array) ($raw['response'] ?? []);
        $columns = is_array($raw['columns'] ?? null) ? $raw['columns'] : null;

        return new self(
            key: $key,
            app: self::string($raw, 'app'),
            name: self::string($raw, 'name'),
            does: self::string($raw, 'does'),
            group: self::string($raw, 'group'),
            icon: self::string($raw, 'icon'),
            position: (int) ($raw['position'] ?? 999),
            search: self::strings($raw['search'] ?? []),
            kind: ($raw['kind'] ?? null) === 'read' ? 'read' : 'write',
            needs: self::maybe($raw, 'needs'),
            other: self::maybe($raw, 'other'),
            steps: array_map(fn (array $s): array => ['text' => self::string($s, 'text'), 'url' => self::maybe($s, 'url')], self::rows($raw['steps'] ?? [])),
            after: self::strings($raw['after'] ?? []),
            inputs: array_map(self::readInput(...), self::rows($raw['inputs'] ?? [])),
            when: self::string($raw, 'when'),
            fields: array_map(self::readField(...), self::rows($raw['fields'] ?? [])),
            texts: array_map(fn (array $t): array => ['key' => self::string($t, 'key'), 'label' => self::string($t, 'label'), 'default' => self::string($t, 'default'), 'max' => (int) ($t['max'] ?? 1000),
                'lines' => (int) ($t['lines'] ?? 3), 'optional' => (bool) ($t['optional'] ?? false)], self::rows($raw['texts'] ?? [])),
            columns: $columns === null ? null : [
                'mode' => self::string($columns, 'mode'),
                'from' => is_array($columns['from'] ?? null) ? self::readSource($columns['from']) : null,
                'start' => array_map(fn (array $c): array => ['title' => self::string($c, 'title'), 'source' => self::string($c, 'source'), 'field' => is_array($c['field'] ?? null) ? $c['field'] : null], self::rows($columns['start'] ?? [])),
                'types' => array_map(fn (mixed $t): array => ['as' => ((array) $t)['as'] ?? null, 'sources' => self::strings(((array) $t)['sources'] ?? []), 'field' => self::maybe((array) $t, 'field')], (array) ($columns['types'] ?? [])),
            ],
            request: ['method' => self::string($request, 'method'), 'url' => self::string($request, 'url'), 'query' => self::map($request['query'] ?? []), 'headers' => self::map($request['headers'] ?? []), 'body' => $request['body'] ?? null],
            auth: $auth === null ? null : ['type' => self::string($auth, 'type'), 'header' => self::maybe($auth, 'header'), 'value' => self::string($auth, 'value')],
            response: ['none' => (bool) ($response['none'] ?? false), 'ignore' => self::strings($response['ignore'] ?? []), 'list' => self::maybe($response, 'list'), 'each' => self::maybe($response, 'each'),
                'max' => (int) ($response['max'] ?? 3), 'note' => self::maybe($response, 'note'), 'open' => self::maybe($response, 'open'),
                'warn' => array_map(fn (array $w): array => ['key' => self::string($w, 'key'), 'contains' => self::string($w, 'contains'), 'text' => self::string($w, 'text')], self::rows($response['warn'] ?? []))],
            omitEmpty: (bool) ($raw['omit_empty'] ?? false),
            strip: self::string((array) ($raw['values'] ?? []), 'remove'),
            confirm: self::maybe($raw, 'confirm'),
            done: self::maybe($raw, 'done'),
            test: self::string($raw, 'test'),
            success: self::string($raw, 'success'),
            example: $raw['example'] ?? null,
            errors: array_map(fn (array $e): array => ['key' => self::string($e, 'key'), 'status' => array_values(array_map(intval(...), (array) ($e['status'] ?? []))), 'contains' => self::strings($e['contains'] ?? []),
                'equals' => self::maybe($e, 'equals'), 'on' => self::maybe($e, 'on'), 'fault' => self::string($e, 'fault'), 'sure' => (bool) ($e['sure'] ?? false), 'fix' => self::maybe($e, 'fix'),
                'text' => self::string($e, 'text')], self::rows($raw['errors'] ?? [])),
        );
    }

    /** @return AppInput|null */
    public function input(string $key): ?array
    {
        return array_column($this->inputs, null, 'key')[$key] ?? null;
    }

    /** @return AppError|null qué se sabe de esa falla */
    public function error(?string $key): ?array
    {
        return $key === null ? null : array_column($this->errors, null, 'key')[$key] ?? null;
    }

    /**
     * Los datos que la llamada usa por su nombre: se les puede cambiar lo que dicen, pero no quitarlos.
     *
     * @return list<string>
     */
    public function fixedFields(): array
    {
        $used = json_encode([$this->request['url'], $this->request['query'], $this->request['body']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return array_values(array_filter(array_column($this->fields, 'key'), fn (string $key): bool => str_contains((string) $used, '{{'.$key.'}}')));
    }

    /**
     * Lo que recibe el panel: todo menos cómo se llama por dentro.
     *
     * @return array<string, mixed>
     */
    public function present(): array
    {
        $fixed = $this->fixedFields();

        return [
            'key' => $this->key, 'app' => $this->app, 'name' => $this->name, 'does' => $this->does, 'group' => $this->group, 'icon' => $this->icon, 'search' => $this->search, 'kind' => $this->kind,
            'needs' => $this->needs === null ? null : AppProblem::filled($this->needs), 'other' => $this->other, 'steps' => $this->steps, 'after' => $this->after,
            'inputs' => array_map(fn (array $i): array => ['key' => $i['key'], 'type' => $i['type'], 'secret' => $i['secret'], 'optional' => $i['optional'], 'generate' => $i['generate'], 'label' => $i['label'],
                'help' => $i['help'], 'placeholder' => $i['placeholder'], 'default' => $i['default'], 'max' => $i['max'], 'host' => $i['host'], 'search' => $i['search'], 'after' => $i['after'], 'with' => $i['with'],
                'pattern' => $i['pattern'] ?? $i['parts'], 'wrong' => $i['wrong'] === '' ? null : $i['wrong'],
                'manual' => $i['manual'] === null ? null : ['label' => $i['manual']['label'], 'help' => $i['manual']['help']]], $this->inputs),
            'when' => $this->when,
            'fields' => array_map(fn (array $f): array => array_diff_key($f, ['quotes' => true, 'format' => true]) + ['fixed' => in_array($f['key'], $fixed, true)], $this->fields),
            'texts' => $this->texts,
            'columns' => $this->columns === null ? null : ['mode' => $this->columns['mode'], 'reads' => $this->columns['from'] !== null, 'start' => $this->columns['start'],
                'types' => (object) array_map(fn (array $t): array => ['sources' => $t['sources'], 'field' => $t['field'], 'asks' => AppDraft::asks($t)], $this->columns['types'])],
            'confirm' => $this->confirm, 'done' => $this->done, 'test' => $this->test, 'success' => $this->success,
            // Lo que contestaría, para armarlo en esa app: solo si el agente lo usa.
            'example' => $this->kind === 'read' && $this->response['list'] === null ? $this->example : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $i
     * @return AppInput
     */
    private static function readInput(array $i): array
    {
        $type = self::string($i, 'type');
        $manual = is_array($i['manual'] ?? null) ? $i['manual'] : null;

        return ['key' => self::string($i, 'key'), 'type' => $type, 'secret' => $type === 'secret' || (bool) ($i['secret'] ?? false), 'optional' => (bool) ($i['optional'] ?? false), 'generate' => (bool) ($i['generate'] ?? false),
            'label' => self::string($i, 'label'), 'help' => self::maybe($i, 'help'), 'placeholder' => self::maybe($i, 'placeholder'), 'default' => self::maybe($i, 'default'), 'max' => (int) ($i['max'] ?? self::INPUT_MAX),
            'pattern' => self::maybe($i, 'pattern'), 'parts' => self::maybe($i, 'parts'), 'wrong' => self::string($i, 'wrong'), 'host' => self::maybe($i, 'host'), 'search' => self::maybe($i, 'search'),
            'after' => self::maybe($i, 'after'), 'with' => self::maybe($i, 'with'), 'from' => is_array($i['from'] ?? null) ? self::readSource($i['from']) : null,
            'manual' => $manual === null ? null : ['label' => self::string($manual, 'label'), 'help' => self::string($manual, 'help'), 'pattern' => self::string($manual, 'pattern'), 'wrong' => self::string($manual, 'wrong')]];
    }

    /**
     * @param  array<string, mixed>  $f
     * @return AppField
     */
    private static function readField(array $f): array
    {
        $type = self::string($f, 'type');

        return ['key' => self::string($f, 'key'), 'label' => self::string($f, 'label'), 'type' => in_array($type, AgentAction::FIELD_TYPES, true) ? $type : 'string', 'required' => (bool) ($f['required'] ?? true),
            'description' => self::maybe($f, 'description'), 'options' => self::strings($f['options'] ?? []), 'from_customer' => (bool) ($f['from_customer'] ?? false), 'example' => self::string($f, 'example'),
            'quotes' => ($f['inside'] ?? null) === 'quotes', 'format' => self::maybe($f, 'format')];
    }

    /**
     * De dónde salen las opciones de una lista o las columnas de una tabla.
     *
     * @param  array<string, mixed>  $s
     * @return AppSource
     */
    private static function readSource(array $s): array
    {
        $tree = is_array($s['tree'] ?? null) ? $s['tree'] : null;

        return ['method' => self::string($s, 'method'), 'url' => self::string($s, 'url'), 'headers' => self::map($s['headers'] ?? []), 'body' => $s['body'] ?? null,
            'items' => isset($s['items']) ? (string) $s['items'] : null, 'value' => self::string($s, 'value'), 'label' => self::maybe($s, 'label'), 'describe' => ($s['describe'] ?? null) === 'columns',
            'tree' => $tree === null ? null : ['value' => self::string($tree, 'value'), 'label' => self::string($tree, 'label'), 'parent' => self::string($tree, 'parent')],
            'records' => self::maybe($s, 'records'), 'each' => self::maybe($s, 'each'), 'keys' => self::maybe($s, 'keys'), 'type' => self::maybe($s, 'type'), 'empty' => self::string($s, 'empty')];
    }

    /** @param  array<array-key, mixed>  $from */
    private static function string(array $from, string $key): string
    {
        return is_scalar($from[$key] ?? null) ? (string) $from[$key] : '';
    }

    /** @param  array<array-key, mixed>  $from */
    private static function maybe(array $from, string $key): ?string
    {
        return self::string($from, $key) === '' ? null : self::string($from, $key);
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return array_values(array_map(strval(...), array_filter((array) $value, is_scalar(...))));
    }

    /** @return array<string, string> */
    private static function map(mixed $value): array
    {
        $out = [];
        foreach ((array) $value as $key => $item) {
            $out[(string) $key] = is_scalar($item) ? (string) $item : '';
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return array_values(array_filter((array) $value, is_array(...)));
    }
}
