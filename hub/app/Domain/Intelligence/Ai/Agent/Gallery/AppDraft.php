<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Gallery;

use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Intelligence\Ai\Agent\Support\AskedField;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lo que manda la pantalla de una app de la lista, ya revisado y con la llamada armada (0.90.0, docs/diseno/conexiones-abiertas.md §3). Lo mismo
 * se prueba y se guarda. La llamada pasa por la misma revisión que la de «Tu propio sistema» (`SaveAgentAction::read`): por eso después se puede
 * cambiar toda, como cualquiera.
 *
 * @phpstan-import-type AppColumns from GalleryApp
 */
final class AppDraft
{
    public const COLUMNS_MAX = 20;

    private const COLUMN_NAME_MAX = 80;

    /** De dónde sale lo que pone la app en una columna. */
    private const PUTS = ['name' => 'contacto.nombre', 'phone' => 'contacto.telefono', 'email' => 'contacto.correo', 'date' => 'fecha.hoy', 'chat' => 'conversacion.enlace'];

    /** @param  array<string, mixed>  $data  lo que se guarda en la acción */
    private function __construct(public readonly GalleryApp $app, public readonly array $data, public readonly string $hash) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  bool  $complete  también el nombre y cuándo se usa (al guardar); al probar todavía no hacen falta
     *
     * @throws ValidationException
     */
    public static function read(array $input, ?AgentAction $action, SaveAgentAction $save, bool $complete = true): self
    {
        $data = self::validated($input, $complete);
        $app = ActionGallery::find((string) $data['template']) ?? throw ValidationException::withMessages(['template' => __('Esa acción ya no está en la lista. Elige otra.')]);
        if ($action !== null && $action->template !== $app->key) {
            throw ValidationException::withMessages(['template' => __('Esta acción es de otro tipo: se cambia desde su propia pantalla.')]);
        }
        $inputs = AppInputs::read($app, $data, $action);
        $given = array_values((array) ($data['columns'] ?? []));
        $marks = $inputs->marks;
        $setup = ['inputs' => $inputs->kept];
        $answers = [];
        if ($app->columns === null) {
            $fields = self::fields($app, array_values((array) ($data['fields'] ?? [])));
            $setup['texts'] = $texts = self::texts($app, (array) ($data['texts'] ?? []), array_column($fields, 'key'));
            $marks += $texts;
        } elseif ($app->columns['mode'] === 'say') {
            $fields = self::fields($app, []);
            [$setup['columns'], $marks['busca_en']] = self::said($given);
            $answers = self::answers($app, $setup['columns']);
        } else {
            [$setup['columns'], $marks['columnas'], $fields] = self::sent($app->columns, $given);
        }
        $url = AppFill::url($app->request['url'], $marks, $app->request['query']);
        $body = $app->request['body'] === null ? null : (string) json_encode(AppFill::tree($app->request['body'], $marks), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $header = $app->auth['header'] ?? null;
        [$ready, $hash] = $save->read([
            'key' => $action->key ?? 'accion', 'name' => self::written($data['name'] ?? null) ?? $app->name, 'kind' => $app->kind, 'when' => self::written($data['when'] ?? null) ?? $app->when, 'fields' => $fields,
            'request' => ['method' => $app->request['method'], 'url' => $inputs->hidden !== null ? AgentAction::hostOnly($url) : $url, 'headers' => $app->request['headers'], 'body' => $body],
            'auth_type' => $inputs->secret === null ? 'none' : (string) ($app->auth['type'] ?? 'none'), 'auth_header' => $inputs->secret === null || $header === null ? null : AppFill::text($header, $marks), 'auth_secret' => $inputs->secret,
            'response_fields' => $answers, 'confirm_template' => self::written($data['confirm_template'] ?? null), 'done_template' => self::written($data['done_template'] ?? null),
        ], $action, ['template' => $app->key, 'template_setup' => $setup, 'hidden_url' => $inputs->hidden !== null ? $url : null]);

        return new self($app, $ready, $hash);
    }

    /** La acción armada sin guardar, para probarla. */
    public function action(Workspace $workspace): AgentAction
    {
        $action = new AgentAction(['workspace_id' => $workspace->id, 'type' => 'http', 'status' => 'draft', 'version_hash' => $this->hash] + $this->data);
        $action->id = str_repeat('0', 26);

        return $action;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function validated(array $input, bool $complete): array
    {
        return Validator::make($input, [
            'template' => ['required', 'string', 'max:40'],
            'name' => [$complete ? 'required' : 'nullable', 'string', 'max:'.AgentAction::NAME_MAX],
            'when' => [$complete ? 'required' : 'nullable', 'string', 'max:'.AgentAction::WHEN_MAX],
            'inputs' => ['sometimes', 'nullable', 'array', 'max:10'],
            'inputs.*' => ['nullable', 'string', 'max:2000'],
            'labels' => ['sometimes', 'nullable', 'array', 'max:10'],
            'labels.*' => ['nullable', 'string', 'max:300'],
            'forget' => ['sometimes', 'nullable', 'array', 'max:10'],
            'forget.*' => ['string', 'max:40'],
            'fields' => ['sometimes', 'nullable', 'array', 'max:'.AgentAction::FIELDS_MAX],
            ...AskedField::rules('fields.*'),
            'texts' => ['sometimes', 'nullable', 'array', 'max:10'],
            'texts.*' => ['nullable', 'string', 'max:2000'],
            'columns' => ['sometimes', 'nullable', 'array', 'max:'.self::COLUMNS_MAX],
            'columns.*.title' => ['required', 'string', 'max:'.self::COLUMN_NAME_MAX],
            'columns.*.type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'columns.*.search' => ['sometimes', 'boolean'],
            'columns.*.source' => ['sometimes', 'nullable', Rule::in(['field', ...array_keys(self::PUTS)])],
            'columns.*.field' => ['sometimes', 'nullable', 'array'],
            ...AskedField::rules('columns.*.field'),
            'confirm_template' => ['sometimes', 'nullable', 'string', 'max:'.AgentAction::TEMPLATE_MAX],
            'done_template' => ['sometimes', 'nullable', 'string', 'max:'.AgentAction::TEMPLATE_MAX],
        ], [
            'columns.max' => __('Usa :max columnas como mucho.'), 'fields.max' => __('El agente pregunta :max datos como mucho: una persona se cansa antes. Deja los que de verdad necesitas.'),
        ], ['name' => __('el nombre'), 'when' => __('cuándo usarla'), 'columns.*.title' => __('el nombre de la columna'), 'columns.*.field.label' => __('el nombre del dato'), 'fields.*.label' => __('el nombre del dato'),
            'confirm_template' => __('el resumen para confirmar'), 'done_template' => __('el mensaje al terminar')])->validate();
    }

    /**
     * Lo que pide el agente cuando no va por columnas. Los que la llamada nombra siempre están, y siempre se piden.
     *
     * @param  list<mixed>  $given
     * @return list<array<string, mixed>>
     */
    private static function fields(GalleryApp $app, array $given): array
    {
        $own = array_column($app->fields, null, 'key');
        $fixed = $app->fixedFields();
        $given = $given === [] ? array_values($own) : $given;
        foreach (array_diff($fixed, array_column(array_filter($given, is_array(...)), 'key')) as $key) {
            $given[] = $own[$key];
        }
        $fields = [];
        foreach ($given as $i => $f) {
            $f = (array) $f;
            $key = is_string($f['key'] ?? null) ? $f['key'] : '';
            if (in_array($key, $fixed, true)) {
                $f = ['type' => $own[$key]['type'], 'required' => $own[$key]['required']] + $f;
            }
            if (trim((string) ($f['label'] ?? '')) === '' && $key === '') {
                throw ValidationException::withMessages(["fields.$i.label" => __('Ponle un nombre a este dato.')]);
            }
            $fields[] = AskedField::read($f, $own[$key]['label'] ?? $key, "fields.$i", array_column($fields, 'key'));
        }

        return $fields;
    }

    /**
     * Los textos que manda, con sus datos del chat.
     *
     * @param  array<array-key, mixed>  $given
     * @param  list<string>  $fields
     * @return array<string, string>
     */
    private static function texts(GalleryApp $app, array $given, array $fields): array
    {
        $known = [...$fields, ...ActionTemplate::CONTEXT_VARIABLES];
        $texts = [];
        foreach ($app->texts as $text) {
            $written = array_key_exists($text['key'], $given) ? trim((string) $given[$text['key']]) : $text['default'];
            $problem = match (true) {
                $written === '' && ! $text['optional'] => __('Escribe :what.', ['what' => mb_lcfirst($text['label'])]),
                mb_strlen($written) > $text['max'] => __('Hasta :max letras.', ['max' => $text['max']]),
                default => null,
            };
            foreach (ActionTemplate::placeholders($written) as $name) {
                $problem ??= in_array($name, $known, true) ? null : __('«:name» no es un dato de esta acción.', ['name' => '{{'.$name.'}}']);
            }
            if ($problem !== null) {
                throw ValidationException::withMessages(['texts.'.$text['key'] => $problem]);
            }
            $texts[$text['key']] = $written;
        }

        return $texts;
    }

    /**
     * Las columnas que el agente puede decir y por cuál busca.
     *
     * @param  list<array<string, mixed>>  $given
     * @return array{0: list<array{title: string, search: bool}>, 1: string}
     */
    private static function said(array $given): array
    {
        $columns = array_map(fn (array $c): array => ['title' => trim((string) $c['title']), 'search' => (bool) ($c['search'] ?? false)], $given);
        self::distinct($columns);
        $by = array_column(array_filter($columns, fn (array $c): bool => $c['search']), 'title');
        if (count($by) !== 1) {
            throw ValidationException::withMessages(['columns' => $by === [] ? __('Elige por qué columna busca: la del nombre o la de la referencia.') : __('Busca por una sola columna: la que la gente nombra al preguntar.')]);
        }

        return [$columns, $by[0]];
    }

    /**
     * Las columnas que llena: qué se guarda, qué se manda y lo que pide el agente.
     *
     * @param  AppColumns  $wants
     * @param  list<array<string, mixed>>  $given
     * @return array{0: list<array{title: string, type: string|null, source: string}>, 1: array<string, mixed>, 2: list<array<string, mixed>>}
     */
    private static function sent(array $wants, array $given): array
    {
        self::distinct($given);
        $columns = $tree = $fields = [];
        foreach ($given as $i => $c) {
            $title = trim((string) $c['title']);
            $type = is_string($c['type'] ?? null) ? $c['type'] : null;
            $rule = $wants['types'][(string) $type] ?? $wants['types']['*'] ?? null;
            $source = (string) ($c['source'] ?? '');
            if ($source === '') {
                throw ValidationException::withMessages(["columns.$i.source" => __('Elige qué va en «:column».', ['column' => $title])]);
            }
            if (($rule === null && $wants['types'] !== []) || ($rule !== null && ! in_array($source, $rule['sources'], true))) {
                throw ValidationException::withMessages(["columns.$i.source" => __('Eso no se puede poner en «:column»: es una columna de otro tipo.', ['column' => $title])]);
            }
            $mark = self::PUTS[$source] ?? null;
            if ($mark === null) {
                $asked = (array) ($c['field'] ?? []);
                $field = AskedField::read(['type' => self::fieldType($rule, (string) ($asked['type'] ?? ''))] + $asked, $title, "columns.$i.field", array_column($fields, 'key'));
                if (($rule['field'] ?? null) === 'enum' && str_contains(implode('', $field['options']), ',')) {
                    throw ValidationException::withMessages(["columns.$i.field.options" => __('Escribe las opciones sin comas.')]);
                }
                $fields[] = $field;
                $mark = $field['key'];
                $source = 'field:'.$mark;
            }
            $columns[] = ['title' => $title, 'type' => $type, 'source' => $source];
            $tree[$title] = $rule === null ? '{{'.$mark.'}}' : self::placed($rule['as'], '{{'.$mark.'}}');
        }
        if ($columns === []) {
            throw ValidationException::withMessages(['columns' => __('Elige al menos una columna.')]);
        }
        if (count($fields) > AgentAction::FIELDS_MAX) {
            throw ValidationException::withMessages(['columns' => __('El agente pregunta :max datos como mucho: una persona se cansa antes. Deja los que de verdad necesitas.', ['max' => AgentAction::FIELDS_MAX])]);
        }

        return [$columns, $tree, $fields];
    }

    /**
     * El tipo que admite la columna: uno que la otra app no acepta haría fallar cada anotación.
     *
     * @param  array{as: mixed, sources: list<string>, field: string|null}|null  $rule
     */
    private static function fieldType(?array $rule, string $asked): string
    {
        $fits = self::asks($rule);

        return in_array($asked, $fits, true) ? $asked : $fits[0];
    }

    /**
     * Los tipos de dato que el agente puede preguntar para esa columna, primero el que se propone.
     *
     * @param  array{as: mixed, sources: list<string>, field: string|null}|null  $rule
     * @return non-empty-list<string>
     */
    public static function asks(?array $rule): array
    {
        return match (true) {
            $rule === null || is_string($rule['as']) => AgentAction::FIELD_TYPES,
            $rule['field'] === 'number' => ['number', 'integer'],
            $rule['field'] !== null => [$rule['field']],
            default => ['string', 'enum', 'date'],
        };
    }

    private static function placed(mixed $as, string $mark): mixed
    {
        return is_array($as) ? array_map(fn (mixed $child): mixed => self::placed($child, $mark), $as) : (is_string($as) ? str_replace('{{valor}}', $mark, $as) : $as);
    }

    /** @param  list<array<string, mixed>>  $columns */
    private static function distinct(array $columns): void
    {
        foreach ($columns as $i => $c) {
            $title = trim((string) $c['title']);
            // Con llaves en el nombre, la otra app leería otra cosa.
            if ($title === '' || preg_match('/[{}\\\\]/', $title) === 1) {
                throw ValidationException::withMessages(["columns.$i.title" => __('El nombre de «:column» lleva un signo que no podemos usar ({ } o \\). Cámbialo allá y vuelve a traer las columnas.', ['column' => $title])]);
            }
        }
        if (count(array_unique(array_map(fn (array $c): string => trim((string) $c['title']), $columns))) < count($columns)) {
            throw ValidationException::withMessages(['columns' => __('Hay dos columnas con el mismo nombre.')]);
        }
    }

    /**
     * De dónde sale cada dato que puede decir, también para quien después la cambie toda con el editor de siempre.
     *
     * @param  list<array{title: string, search: bool}>  $columns
     * @return list<array{path: string, label: string}>
     */
    private static function answers(GalleryApp $app, array $columns): array
    {
        $out = $taken = [];
        foreach ($columns as $c) {
            $base = trim(mb_substr(trim((string) preg_replace('/[^\pL\pN_ ]+/u', ' ', $c['title'])), 0, 36));
            $base = $base === '' ? __('Dato') : $base;
            for ($n = 1, $label = $base; in_array(mb_strtolower($label), $taken, true); $label = $base.' '.(++$n)) {
            }
            $taken[] = mb_strtolower($label);
            $out[] = ['path' => $app->response['list'].'.0.'.$app->response['each'].'.'.$c['title'], 'label' => $label];
        }

        return $out;
    }

    private static function written(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
