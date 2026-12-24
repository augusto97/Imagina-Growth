<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Gallery;

use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentAction;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Runners\HttpRunner;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetGuess;
use App\Domain\Intelligence\Ai\Agent\Support\ActionCaller;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\TriedActions;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Las acciones de la lista en el estudio (0.90.0, docs/diseno/conexiones-abiertas.md §3): traer de esa app lo que hay para elegir (la tabla, la
 * lista de tareas, las columnas), probar antes de guardar y guardar. En un chat las hace `HttpRunner`, como cualquier llamada; aquí se prueba con
 * ese mismo.
 *
 * @phpstan-import-type AppSource from GalleryApp
 */
final class AppActions
{
    /** Lo que se trae por hora: elegir no le cuesta nada a nadie, pero sí gasta el límite de la otra app. */
    private const READS = 240;

    private const OPTIONS_MAX = 200;

    /** De cuántas del mismo nombre se miran las columnas, para reconocerlas. */
    private const DESCRIBED = 5;

    /** Las filas de muestra. */
    private const SEEN = 5;

    public function __construct(
        private readonly ActionCaller $caller,
        private readonly HttpRunner $runner,
        private readonly SaveAgentAction $save,
        private readonly ActionHealth $health,
    ) {}

    /**
     * Lo que hay para elegir en esa app con la clave que se acaba de pegar: `options` o, si pide las columnas, `columns` con las primeras filas.
     *
     * @param  array<string, mixed>  $input  `{template, input, inputs, labels?, query?}`
     * @return array<string, mixed>
     *
     * @throws AppProblem|ValidationException
     */
    public function options(Workspace $workspace, array $input, ?AgentAction $action): array
    {
        $data = Validator::make($input, [
            'template' => ['required', 'string', 'max:40'], 'input' => ['required', 'string', 'max:40'], 'inputs' => ['sometimes', 'nullable', 'array', 'max:10'], 'inputs.*' => ['nullable', 'string', 'max:2000'],
            'query' => ['sometimes', 'nullable', 'string', 'max:120'],
        ])->validate();
        $app = ActionGallery::find((string) $data['template']) ?? abort(404);
        $wanted = (string) $data['input'];
        $source = ($wanted === 'columns' ? $app->columns['from'] ?? null : $app->input($wanted)['from'] ?? null) ?? abort(404);
        if ($action !== null && $action->template !== $app->key) {
            $action = null;
        }
        $query = trim((string) preg_replace('/[{}\[\]]+/', ' ', (string) ($data['query'] ?? '')));
        $asks = $app->input($wanted)['search'] ?? null;
        if ($asks !== null && $query === '') {
            throw ValidationException::withMessages(['query' => __('Escribe :what.', ['what' => mb_lcfirst($asks)])]);
        }
        TriedActions::take($workspace->id, 'app-reads', self::READS);
        $json = $this->fetch($workspace, $app, $source, $data, $action, $query, isset($app->input($wanted)['manual']));
        if ($json === null) {
            return ['options' => [], 'manual' => true, 'empty' => null];
        }
        if ($wanted === 'columns') {
            return self::columns($app, $source, $json);
        }
        $options = $source['tree'] !== null ? self::branches($source['tree'], $json) : self::items($source, $json, $query);
        $from = $source['describe'] ? $app->columns['from'] ?? null : null;
        if ($from !== null) {
            $options = array_map(function (array $option, int $i) use ($workspace, $app, $from, $data, $wanted, $action): array {
                if ($i >= self::DESCRIBED) {
                    return $option;
                }
                $about = $this->fetch($workspace, $app, $from, ['inputs' => [$wanted => $option['value']] + (array) ($data['inputs'] ?? [])], $action, '', false);

                return ['hint' => implode(', ', array_slice(array_column(self::columns($app, $from, $about)['columns'], 'title'), 0, 6))] + $option;
            }, $options, array_keys($options));
        }

        return ['options' => $options, 'manual' => false, 'empty' => $options === [] ? $source['empty'] : null];
    }

    /**
     * La prueba de verdad, con un cliente de ejemplo.
     *
     * @param  array<string, mixed>  $input  el borrador
     * @param  array<string, mixed>  $values  lo que diría el cliente
     * @return array<string, mixed>
     */
    public function test(Workspace $workspace, array $input, ?AgentAction $action, array $values): array
    {
        $draft = AppDraft::read($input, $action, $this->save, false);
        $made = $draft->action($workspace);
        [$typed, $problem] = $this->runner->values($made, $values);
        if ($problem !== null) {
            throw ValidationException::withMessages(['values.'.$problem['field'] => $problem['message']]);
        }
        $call = ActionCall::sample($made, $typed, strtoupper((string) Str::ulid()));
        TriedActions::take($workspace->id, 'action-tests', max(1, (int) config('igr-ai.actions.tests_per_hour', 20)));
        $outcome = $this->runner->refuses($call) === null ? $this->runner->run($call) : ActionOutcome::failed('refused', 0);
        TriedActions::keep($workspace->id, $draft->hash, $outcome);
        $app = $draft->app;
        $warned = array_column($app->response['warn'], 'text', 'key')[(string) $outcome->hint] ?? null;

        return [
            'ok' => $outcome->ok, 'text' => $outcome->ok ? $app->success : null, 'warning' => $outcome->ok ? $warned : null, 'after' => $outcome->ok ? $app->after : [], 'open' => $outcome->link,
            'values' => (object) $outcome->values, 'found' => $outcome->found, 'http_status' => $outcome->httpStatus, 'ms' => $outcome->ms,
            'asks' => $made->kind === 'write' ? $this->runner->summary($call) : null, 'problem' => $outcome->ok ? null : AppProblem::of($app, $outcome)->toArray(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function save(Workspace $workspace, ?AgentAction $action, array $input, bool $activate, ?string $userId): AgentAction
    {
        $draft = AppDraft::read($input, $action, $this->save);
        $tried = TriedActions::toSave($workspace->id, $draft->hash, $action, $activate);
        $key = ['key' => $action->key ?? SaveAgentAction::keyFor($workspace->id, (string) $draft->data['name'])];
        $saved = $this->save->store($workspace, $action, 'http', $key + $draft->data + $tried + ($activate ? ['status' => 'active'] : []), $draft->hash, $userId);
        if ($tried !== []) {
            $this->health->proven($saved, $userId);   // la acaban de probar así y funciona: las fallas de antes ya no cuentan
        }

        return $saved;
    }

    /**
     * @param  AppSource  $source
     * @param  array<string, mixed>  $data
     * @param  bool  $manual  si la clave no alcanza para traerla, se escribe a mano: no es una falla
     * @return mixed lo que contestó; null si toca escribirlo a mano
     *
     * @throws AppProblem|ValidationException
     */
    private function fetch(Workspace $workspace, GalleryApp $app, array $source, array $data, ?AgentAction $action, string $query, bool $manual): mixed
    {
        $marks = AppFill::marks($source['url'].json_encode($source['body'], JSON_UNESCAPED_SLASHES));
        $inputs = AppInputs::read($app, $data, $action, $marks);
        $filled = $inputs->marks + ['busqueda' => $query];
        $call = new AgentAction(['workspace_id' => $workspace->id, 'key' => 'elegir', 'type' => 'http', 'kind' => 'read', 'fields' => [],
            'request' => ['method' => $source['method'], 'url' => AppFill::url($source['url'], $filled), 'headers' => $source['headers'],
                'body' => $source['body'] === null ? null : (string) json_encode(AppFill::tree($source['body'], $filled), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
            'auth_type' => $inputs->secret === null ? 'none' : (string) ($app->auth['type'] ?? 'none'), 'auth_header' => $app->auth['header'] ?? null, 'auth_secret' => $inputs->secret]);
        $answer = $this->caller->send($call, []);
        $reader = new AppCall($app);
        if (is_array($answer)) {
            [$response, $ms] = $answer;
            if ($manual && $response->status() === 403) {
                return null;
            }
            $answer = $reader->error($response->status(), $response->body(), $ms);
            $json = json_decode(trim($response->body()), true);
            if ($answer === null && is_array($json)) {
                return $json;
            }
        }

        throw AppProblem::of($app, $answer ?? ActionOutcome::failed('not_json', 0));
    }

    /**
     * @param  AppSource  $source
     * @return list<array{value: string, label: string, hint: string|null, with: null}>
     */
    private static function items(array $source, mixed $json, string $query): array
    {
        $items = array_values(array_filter((array) ($source['items'] === '' || $source['items'] === null ? $json : ((array) $json)[$source['items']] ?? []), is_array(...)));
        $out = [];
        foreach (array_slice($items, 0, self::OPTIONS_MAX) as $n => $item) {
            $value = $item[$source['value']] ?? null;
            // Donde esa app no dice cómo se llama lo que encontró, se usa lo que se buscó, y sus columnas ayudan a reconocerlo.
            $label = $source['label'] === null ? $query.(count($items) > 1 ? ' · '.($n + 1) : '') : $item[$source['label']] ?? null;
            if (is_scalar($value) && is_scalar($label) && (string) $value !== '') {
                $out[] = ['value' => (string) $value, 'label' => mb_substr(trim((string) $label), 0, 120), 'hint' => null, 'with' => null];
            }
        }

        return $out;
    }

    /**
     * Opciones que van dentro de otras (las etapas de cada embudo), a cualquier altura.
     *
     * @param  array{value: string, label: string, parent: string}  $tree
     * @param  array{value: string, label: string}|null  $above
     * @return list<array{value: string, label: string, hint: null, with: array<string, string>|null}>
     */
    private static function branches(array $tree, mixed $json, ?array $above = null): array
    {
        $out = [];
        foreach (is_array($json) ? $json : [] as $node) {
            if (! is_array($node)) {
                continue;
            }
            $value = $node[$tree['value']] ?? null;
            $label = $node[$tree['label']] ?? null;
            $here = is_scalar($value) && is_scalar($label) ? ['value' => (string) $value, 'label' => trim((string) $label)] : null;
            $below = self::branches($tree, $node, $here ?? $above);
            if ($below !== []) {
                array_push($out, ...$below);
            } elseif ($here !== null) {
                $out[] = ['value' => $here['value'], 'label' => mb_substr(($above === null ? '' : $above['label'].' › ').$here['label'], 0, 120), 'hint' => null, 'with' => $above === null ? null : [$tree['parent'] => $above['value']]];
            }
        }

        return array_slice($out, 0, self::OPTIONS_MAX);
    }

    /**
     * Las columnas de esa tabla, qué se propone para cada una y las primeras filas.
     *
     * @param  AppSource  $source
     * @return array{columns: list<array<string, mixed>>, rows: list<list<string>>, empty: string|null}
     */
    private static function columns(GalleryApp $app, array $source, mixed $json): array
    {
        $say = $app->columns !== null && $app->columns['mode'] === 'say';
        $types = $app->columns['types'] ?? [];
        $columns = $rows = [];
        if ($source['records'] !== null) {
            $records = array_values(array_filter((array) (((array) $json)[$source['records']] ?? []), is_array(...)));
            $cells = array_map(fn (array $r): array => array_map(AppCall::cell(...), (array) ($r[(string) $source['each']] ?? [])), $records);
            $titles = array_map(strval(...), array_keys(array_replace([], ...array_values($cells))));
            foreach ($titles as $title) {
                $columns[] = ['title' => $title, 'type' => null, 'usable' => implode('', array_map(fn (array $c): string => $c[$title] ?? '', $cells)) !== ''];
            }
            $rows = array_map(fn (array $c): array => array_map(fn (string $t): string => mb_substr($c[$t] ?? '', 0, 120), $titles), array_slice($cells, 0, self::SEEN));
        } else {
            foreach ((array) (((array) $json)[(string) $source['keys']] ?? []) as $title => $about) {
                $type = (string) (((array) $about)[(string) $source['type']] ?? '');
                $columns[] = ['title' => (string) $title, 'type' => $type, 'usable' => isset($types[$type]) || isset($types['*'])];
            }
        }
        $columns = array_map(fn (array $c): array => $c + ['guess' => ! $c['usable'] ? null : ($say ? SheetGuess::lookup($c['title']) : self::guess($c['title'], $types[(string) $c['type']] ?? $types['*'] ?? null, (string) $c['type']))], $columns);

        return ['columns' => $columns, 'rows' => $rows, 'empty' => array_filter($columns, fn (array $c): bool => $c['usable']) === [] ? $source['empty'] : null];
    }

    /**
     * Qué se propone poner en esa columna, si cabe en ella.
     *
     * @param  array{as: mixed, sources: list<string>, field: string|null}|null  $rule
     * @return array{source: string, type: string, required: bool}|null
     */
    private static function guess(string $title, ?array $rule, string $type): ?array
    {
        $guess = SheetGuess::append($title);
        $fits = $rule['sources'] ?? [];
        $source = in_array($guess['source'], $fits, true) ? $guess['source'] : null;
        if ($source === null && $type === 'title') {
            $source = 'field';   // el nombre de la fila: sin él no se reconoce en la lista
        }
        if ($source === null || ($source === 'field' && ($rule['field'] ?? null) === 'enum')) {
            return null;   // una lista necesita sus opciones: las escribe la persona
        }

        return ['source' => $source, 'type' => $source === 'field' ? (string) ($rule['field'] ?? $guess['type']) : 'string', 'required' => $source === 'field' && ($guess['source'] !== 'field' || $guess['required'])];
    }
}
