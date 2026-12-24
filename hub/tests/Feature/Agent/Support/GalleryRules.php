<?php

declare(strict_types=1);

namespace Tests\Feature\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Gallery\AppFill;
use App\Domain\Intelligence\Ai\Agent\Gallery\GalleryApp;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;

/**
 * Lo que tiene que cumplir una acción de la lista (`resources/actions/*.json`, 0.90.0): el molde, que cada marca tenga de dónde salir, que la
 * clave no viaje por donde no debe y que lo que lee la persona se entienda. Devuelve **todos** los problemas con el lugar del archivo donde
 * están, para corregirlos de una vez. La guía para escribir una es `resources/actions/LEEME.md`.
 *
 * @phpstan-import-type AppSource from GalleryApp
 */
final class GalleryRules
{
    private const SOURCE = ['method', 'url', 'headers', 'body', 'items', 'value', 'label', 'describe', 'tree', 'records', 'each', 'keys', 'type', 'empty'];

    /** Lo que puede llevar cada parte: una clave mal escrita se perdería sin avisar. Las que no están aquí (el cuerpo, el ejemplo) son libres. */
    private const SHAPE = [
        '' => ['app', 'name', 'does', 'group', 'icon', 'position', 'search', 'kind', 'checked', 'docs', 'needs', 'other', 'steps', 'after', 'inputs', 'when', 'fields', 'texts', 'columns', 'values', 'omit_empty',
            'request', 'auth', 'response', 'confirm', 'done', 'test', 'success', 'example', 'errors'],
        'steps' => ['text', 'url'],
        'inputs' => ['key', 'type', 'secret', 'optional', 'generate', 'max', 'default', 'label', 'help', 'placeholder', 'sample', 'pattern', 'parts', 'wrong', 'host', 'after', 'with', 'search', 'from', 'manual'],
        'inputs.from' => self::SOURCE,
        'inputs.from.tree' => ['value', 'label', 'parent'],
        'inputs.manual' => ['label', 'help', 'pattern', 'wrong'],
        'fields' => ['key', 'label', 'type', 'required', 'description', 'options', 'example', 'from_customer', 'inside', 'format'],
        'texts' => ['key', 'label', 'lines', 'max', 'optional', 'default'],
        'columns' => ['mode', 'from', 'start', 'types'],
        'columns.from' => self::SOURCE,
        'columns.start' => ['title', 'source', 'field'],
        'columns.start.field' => ['label', 'type', 'required', 'description', 'example'],
        'values' => ['remove'],
        'request' => ['method', 'url', 'query', 'headers', 'body'],
        'auth' => ['type', 'header', 'value'],
        'response' => ['none', 'ignore', 'list', 'each', 'max', 'note', 'open', 'warn'],
        'response.warn' => ['key', 'contains', 'text'],
        'errors' => ['key', 'status', 'contains', 'equals', 'on', 'fault', 'sure', 'fix', 'text'],
    ];

    private const REQUIRED = ['app', 'name', 'does', 'group', 'icon', 'position', 'search', 'kind', 'checked', 'docs', 'steps', 'inputs', 'when', 'request', 'response', 'test', 'success', 'example', 'errors'];

    /** Los de la lista del panel (`resources/js/features/agent/gallery/groups.ts`). */
    private const GROUPS = ['tables', 'automation', 'team', 'customers'];

    private const SOURCES = ['name', 'phone', 'email', 'date', 'chat', 'field'];

    /** Lo que `ActionHealth` sabe tratar; `refused` es «no con esos datos» y no pausa la acción. */
    private const FAULTS = ['timeout', 'connection', 'unsafe_url', 'http_5xx', 'not_json', 'too_large', 'auth', 'gone', 'changed', 'busy', 'no_result', 'refused'];

    /** Las que se arreglan esperando: marcarlas como seguras apagaría la acción por un tropiezo. */
    private const PASSING = ['timeout', 'connection', 'http_5xx', 'busy', 'no_result', 'refused'];

    private const FIXES = ['key', 'address', 'choose', 'columns', 'share', 'text', 'retry'];

    /** Palabras de quien programa. El nombre exacto de un botón va entre `**` (un paso) o «» (lo demás), y ahí sí se vale. */
    private const JARGON = '/\b(json|endpoint|payload|request|response|http|header|scope|string|null|array|parámetro|petición)\b/iu';

    /**
     * Todo lo que hay que corregir en un archivo.
     *
     * @param  array<string, mixed>  $raw  el archivo, leído
     * @return list<string>
     */
    public static function problems(string $key, array $raw): array
    {
        $out = self::shape($key, $raw);
        if ($out !== []) {
            return $out;
        }
        $app = GalleryApp::fromArray($key, $raw);

        return [...self::head($app, $raw), ...self::inputs($app, $raw), ...self::fields($app), ...self::columns($app), ...self::call($app), ...self::answers($app, $raw), ...self::errors($app), ...self::words($app)];
    }

    /**
     * El molde: las partes que faltan y las claves que nadie lee.
     *
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private static function shape(string $key, array $raw): array
    {
        $out = preg_match('/^[a-z][a-z0-9_]{2,39}$/', $key) === 1 ? [] : ['el nombre del archivo va en minúsculas, sin tildes y con guion bajo'];
        foreach (array_diff(self::REQUIRED, array_keys($raw)) as $missing) {
            $out[] = "falta «{$missing}»";
        }
        $check = function (mixed $node, string $path, string $shape) use (&$check, &$out): void {
            if (! is_array($node) || ! isset(self::SHAPE[$shape])) {
                return;
            }
            if ($node !== [] && array_is_list($node)) {
                foreach ($node as $i => $item) {
                    $check($item, $path."[{$i}]", $shape);
                }

                return;
            }
            foreach ($node as $k => $item) {
                in_array($k, self::SHAPE[$shape], true) ? $check($item, trim("{$path}.{$k}", '.'), trim("{$shape}.{$k}", '.')) : $out[] = trim("{$path}.{$k}", '.').': esa clave no existe en el molde';
            }
        };
        $check($raw, '', '');
        foreach ((array) ($raw['columns']['types'] ?? []) as $type => $rule) {
            foreach (array_diff(array_keys((array) $rule), ['as', 'sources', 'field']) as $k) {
                $out[] = "columns.types.{$type}.{$k}: esa clave no existe en el molde";
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private static function head(GalleryApp $app, array $raw): array
    {
        $out = [];
        foreach (['app' => [2, 24], 'name' => [6, 40], 'does' => [30, 120], 'when' => [30, AgentAction::WHEN_MAX], 'test' => [15, 160], 'success' => [10, 80]] as $part => $between) {
            $out = [...$out, ...self::long($part, (string) $raw[$part], $between)];
        }
        if (! in_array($app->group, self::GROUPS, true)) {
            $out[] = "group: «{$app->group}» no es un grupo (".implode(', ', self::GROUPS).')';
        }
        if (! in_array($raw['kind'], AgentAction::KINDS, true)) {
            $out[] = 'kind: es read (consulta) o write (cambia o manda algo)';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $raw['checked']) !== 1) {
            $out[] = 'checked: el día en que se leyó la documentación, como 2026-12-24';
        }
        if ((array) $raw['docs'] === []) {
            $out[] = 'docs: falta la página oficial de donde salió';
        }
        foreach ((array) $raw['docs'] as $i => $url) {
            $out = [...$out, ...self::https("docs[{$i}]", (string) $url)];
        }
        if (count($app->steps) < 2) {
            $out[] = 'steps: los pasos para sacar la clave, uno por uno';
        }
        foreach ($app->steps as $i => $step) {
            $out = [...$out, ...self::long("steps[{$i}]", $step['text'], [10, 330]), ...($step['url'] === null ? [] : self::https("steps[{$i}].url", $step['url']))];
            if (substr_count($step['text'], '**') % 2 !== 0) {
                $out[] = "steps[{$i}]: un botón empieza con ** y no termina";
            }
        }
        foreach ($app->search as $word) {
            if (preg_match('/^[a-z0-9][a-z0-9 .-]+$/', $word) !== 1) {
                $out[] = "search: «{$word}» va en minúscula y sin tildes";
            }
        }
        if (count(array_unique($app->search)) !== count($app->search)) {
            $out[] = 'search: hay una palabra repetida';
        }
        if ($app->kind === 'write' && ($app->confirm === null || ! str_ends_with($app->confirm, ':'))) {
            $out[] = 'confirm: cómo empieza lo que confirma el cliente, terminado en dos puntos («Voy a anotar esto:»)';
        }
        if ($app->kind === 'write' && $app->done === null) {
            $out[] = 'done: lo que se le dice al cliente cuando queda hecho';
        }
        if ($app->kind === 'read' && ($app->confirm !== null || $app->done !== null)) {
            $out[] = 'confirm: una que consulta no le pide permiso al cliente';
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private static function inputs(GalleryApp $app, array $raw): array
    {
        $out = [];
        $seen = [];
        foreach ($app->inputs as $i => $input) {
            $at = "inputs[{$i}]";
            $out = [...$out, ...self::key($at, $input['key'], $seen), ...self::long("{$at}.label", $input['label'], [3, 60])];
            if (! in_array($input['type'], ['address', 'secret', 'text', 'choice'], true)) {
                $out[] = "{$at}.type: es address, secret, text o choice";
            }
            foreach (['pattern', 'parts'] as $kind) {
                if ($input[$kind] !== null && @preg_match('~'.$input[$kind].'~', '') === false) {
                    $out[] = "{$at}.{$kind}: ese molde no se puede leer";
                }
            }
            if (($input['pattern'] !== null || $input['parts'] !== null) && $input['wrong'] === '') {
                $out[] = "{$at}.wrong: falta qué decir cuando no cumple el molde";
            }
            $sample = self::sample($raw, $input['key']);
            if ($input['type'] === 'address') {
                if ($input['placeholder'] === null) {
                    $out[] = "{$at}.placeholder: cómo empieza la dirección o de dónde se copia";
                }
                foreach (array_filter([$input['pattern'], $input['parts']]) as $pattern) {
                    if (@preg_match('~'.$pattern.'~', $sample) !== 1) {
                        $out[] = "{$at}.sample: falta una dirección de mentira que cumpla el molde";
                    }
                }
            } elseif ($input['host'] !== null || isset($raw['inputs'][$i]['secret'])) {
                $out[] = "{$at}: `host` y `secret` son de una dirección";
            }
            if ($input['type'] === 'choice') {
                $out = [...$out, ...($input['from'] === null ? ["{$at}.from: falta de dónde salen las opciones"] : self::source($app, "{$at}.from", $input['from'], $seen, $input['search'] !== null))];
            } elseif ($input['from'] !== null || $input['manual'] !== null || $input['search'] !== null) {
                $out[] = "{$at}: `from`, `search` y `manual` son de una lista (choice)";
            }
            foreach (array_filter([$input['after'], $input['with']]) as $other) {
                if (! in_array($other, $seen, true)) {
                    $out[] = "{$at}: «{$other}» tiene que ir antes";
                }
            }
            $seen[] = $input['key'];
        }
        if (array_filter($app->inputs, fn (array $i): bool => $i['secret']) === []) {
            $out[] = 'inputs: nada está marcado como clave; quien tenga esos datos podría usarlos';
        }

        return $out;
    }

    /** @return list<string> */
    private static function fields(GalleryApp $app): array
    {
        $out = [];
        $seen = [];
        foreach ($app->fields as $i => $field) {
            $out = [...$out, ...self::key("fields[{$i}]", $field['key'], $seen), ...self::long("fields[{$i}].label", $field['label'], [3, 60]),
                ...self::long("fields[{$i}].description", (string) $field['description'], [10, AgentAction::FIELD_DESCRIPTION_MAX])];
            if ($field['example'] === '') {
                $out[] = "fields[{$i}].example: falta un ejemplo; con él se prueba";
            }
            $seen[] = $field['key'];
        }
        foreach ($app->texts as $i => $text) {
            $out = [...$out, ...self::key("texts[{$i}]", $text['key'], $seen), ...self::long("texts[{$i}].label", $text['label'], [3, 60])];
            foreach (array_diff(ActionTemplate::placeholders($text['default']), [...array_column($app->fields, 'key'), ...ActionTemplate::CONTEXT_VARIABLES]) as $unknown) {
                $out[] = "texts[{$i}].default: {{{$unknown}}} no sale de ningún lado";
            }
            $seen[] = $text['key'];
        }
        $used = self::written($app).implode(' ', array_column($app->texts, 'default'));
        foreach (array_column($app->fields, 'key') as $key) {
            if (! str_contains($used, '{{'.$key.'}}')) {
                $out[] = "fields: «{$key}» se le pregunta al cliente y no se usa";
            }
        }
        if ($app->columns !== null && $app->columns['mode'] !== 'say' && ($app->fields !== [] || $app->texts !== [])) {
            $out[] = 'fields: con columnas que se llenan, los datos salen de ellas';
        }

        return $out;
    }

    /** @return list<string> */
    private static function columns(GalleryApp $app): array
    {
        if ($app->columns === null) {
            return [];
        }
        $out = in_array($app->columns['mode'], ['say', 'fill', 'send'], true) ? [] : ['columns.mode: es say (las que puede decir), fill (las que llena) o send (los nombres los pone la persona)'];
        if (($app->columns['from'] === null) !== ($app->columns['mode'] === 'send')) {
            $out[] = 'columns.from: las de una tabla se traen; las de «send» las escribe la persona';
        }
        if ($app->columns['from'] !== null) {
            $out = [...$out, ...self::source($app, 'columns.from', $app->columns['from'], array_column($app->inputs, 'key'), false)];
        }
        if ($app->columns['mode'] === 'send' && $app->columns['start'] === []) {
            $out[] = 'columns.start: con qué datos empieza';
        }
        foreach ($app->columns['start'] as $i => $start) {
            if (! in_array($start['source'], self::SOURCES, true) || ($start['source'] === 'field') !== ($start['field'] !== null)) {
                $out[] = "columns.start[{$i}].source: de dónde sale (".implode(', ', self::SOURCES).'); si es field, con su `field`';
            }
        }
        foreach ($app->columns['types'] as $type => $rule) {
            if (! str_contains((string) json_encode($rule['as']), '{{valor}}')) {
                $out[] = "columns.types.{$type}.as: falta {{valor}}, donde va el dato";
            }
            if ($rule['sources'] === [] || array_diff($rule['sources'], self::SOURCES) !== [] || ($rule['field'] !== null && ! in_array($rule['field'], AgentAction::FIELD_TYPES, true))) {
                $out[] = "columns.types.{$type}: qué se puede poner ahí (".implode(', ', self::SOURCES).')';
            }
        }

        return $out;
    }

    /**
     * La llamada: por https, con cada marca de algún lado y la clave únicamente en su cabecera.
     *
     * @return list<string>
     */
    private static function call(GalleryApp $app): array
    {
        $request = $app->request;
        $out = in_array($request['method'], AgentAction::METHODS, true) ? [] : ['request.method: es '.implode(', ', AgentAction::METHODS)];
        if (($request['method'] === 'GET') !== ($request['body'] === null)) {
            $out[] = 'request.body: lo llevan todas menos las GET';
        }
        $addresses = array_column(array_filter($app->inputs, fn (array $i): bool => $i['type'] === 'address'), 'key');
        if (! in_array($request['url'], array_map(fn (string $k): string => "[[{$k}]]", $addresses), true)) {
            $out = [...$out, ...self::https('request.url', $request['url'])];
        }
        $plain = self::gives($app, false);
        $mode = $app->columns['mode'] ?? null;
        $allowed = [
            'request.url' => [$request['url'], [...$plain, ...self::gives($app, true, 'address')]],
            'request.query' => [implode(' ', $request['query']), [...$plain, ...($mode === 'say' ? ['busca_en'] : [])]],
            'request.headers' => [implode(' ', $request['headers']), []],
            'request.body' => [(string) json_encode($request['body'], JSON_UNESCAPED_UNICODE), [...$plain, ...array_column($app->texts, 'key'), ...($mode === null || $mode === 'say' ? [] : ['columnas'])]],
            'auth.header' => [(string) ($app->auth['header'] ?? ''), $plain],
            'auth.value' => [(string) ($app->auth['value'] ?? ''), self::gives($app, true, 'secret')],
        ];
        $used = [];
        foreach ($allowed as $at => [$text, $names]) {
            $marks = AppFill::marks($text);
            $used = [...$used, ...$marks];
            foreach (array_diff($marks, $names) as $mark) {
                $out[] = "{$at}: [[{$mark}]] no puede ir ahí o no sale de ningún lado";
            }
        }
        foreach ($app->inputs as $input) {
            foreach (array_filter([$input['from']]) as $from) {
                $used = [...$used, ...AppFill::marks($from['url'].json_encode($from['body']))];
            }
        }
        if ($app->auth === null && self::gives($app, true, 'secret') !== []) {
            $out[] = 'auth: hay una clave y no se manda';
        }
        if ($app->auth !== null && ! in_array($app->auth['type'], ['bearer', 'header', 'basic'], true)) {
            $out[] = 'auth.type: es bearer, header o basic';
        }
        foreach ([...array_map(fn (array $i): array => self::marksOf($i), $app->inputs), ...array_map(fn (array $t): array => [$t['key']], $app->texts), ...($mode === null ? [] : [[$mode === 'say' ? 'busca_en' : 'columnas']])] as $marks) {
            if (array_intersect($marks, $used) === []) {
                $out[] = "«{$marks[0]}» se pide y no se usa en la llamada";
            }
        }
        foreach (array_diff(ActionTemplate::placeholders(self::written($app)), [...array_column($app->fields, 'key'), ...ActionTemplate::CONTEXT_VARIABLES]) as $unknown) {
            $out[] = "request: {{{$unknown}}} no es un dato que se pregunte ni uno de la app";
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private static function answers(GalleryApp $app, array $raw): array
    {
        $response = $app->response;
        $out = [];
        if ($app->kind === 'write' && $response['note'] === null) {
            $out[] = 'response.note: qué sabe el agente cuando esa app dice que sí, y qué no puede prometer';
        }
        if ($app->kind === 'read' && $response['none']) {
            $out[] = 'response.none: una que consulta tiene que contestar algo';
        }
        if (($response['list'] === null) === (($app->columns['mode'] ?? null) === 'say')) {
            $out[] = 'response.list: va con las columnas que puede decir (columns.mode say)';
        }
        if ($response['list'] !== null) {
            $first = $raw['example'][$response['list']][0][(string) $response['each']] ?? null;
            if (! is_array($first) || $first === []) {
                $out[] = "example: no se lee con response ({$response['list']} · {$response['each']})";
            }
        }
        if ($response['open'] !== null && ! str_starts_with((string) ($raw['example'][$response['open']] ?? ''), 'https://')) {
            $out[] = "example: no trae «{$response['open']}», el enlace que dice response.open";
        }
        if ($app->kind === 'read' && $app->example === null) {
            $out[] = 'example: lo que contesta esa app';
        }

        return $out;
    }

    /** @return list<string> */
    private static function errors(GalleryApp $app): array
    {
        $out = [];
        $seen = [];
        foreach ($app->errors as $i => $error) {
            $at = "errors[{$i}]";
            $out = [...$out, ...self::key($at, $error['key'], array_column($seen, 'key')), ...self::long("{$at}.text", $error['text'], [20, 260])];
            if (! in_array($error['fault'], self::FAULTS, true)) {
                $out[] = "{$at}.fault: «{$error['fault']}» no es un motivo (".implode(', ', self::FAULTS).')';
            }
            if ($error['sure'] && in_array($error['fault'], self::PASSING, true)) {
                $out[] = "{$at}.sure: {$error['fault']} se arregla esperando; así apagaría la acción por un tropiezo";
            }
            if (! in_array($error['fix'], self::FIXES, true)) {
                $out[] = "{$at}.fix: qué hay que tocar (".implode(', ', self::FIXES).')';
            }
            $has = ['key' => self::gives($app, true, 'secret') !== [], 'address' => array_filter($app->inputs, fn (array $x): bool => $x['type'] === 'address') !== [],
                'choose' => array_filter($app->inputs, fn (array $x): bool => $x['type'] === 'choice') !== [], 'columns' => $app->columns !== null, 'text' => $app->texts !== []];
            if (($has[$error['fix']] ?? true) === false) {
                $out[] = "{$at}.fix: aquí no hay nada de eso que tocar";
            }
            if ($error['status'] === [] && $error['contains'] === [] && $error['equals'] === null && $error['on'] === null) {
                $out[] = "{$at}: falta cuándo es (status, contains, equals u on)";
            }
            if (preg_match('/\b[45]\d\d\b/', $error['text']) === 1) {
                $out[] = "{$at}.text: dice un código; di qué pasó y qué revisar";
            }
            foreach ($seen as $before) {
                if (self::covers($before, $error)) {
                    $out[] = "{$at}: nunca se dice, porque «{$before['key']}» va antes y ya lo cubre";
                }
            }
            $seen[] = $error;
        }
        if (array_filter($app->errors, fn (array $e): bool => in_array($e['fix'], ['key', 'address'], true)) === []) {
            $out[] = 'errors: falta qué revisar cuando la clave o la dirección no sirven';
        }

        return $out;
    }

    /** @return list<string> */
    private static function words(GalleryApp $app): array
    {
        $texts = ['does' => $app->does, 'needs' => $app->needs, 'other' => $app->other, 'when' => $app->when, 'test' => $app->test, 'success' => $app->success, 'confirm' => $app->confirm, 'done' => $app->done];
        foreach ($app->steps as $i => $step) {
            $texts["steps[{$i}]"] = $step['text'];
        }
        foreach ($app->after as $i => $text) {
            $texts["after[{$i}]"] = $text;
        }
        foreach ($app->inputs as $i => $input) {
            $texts += ["inputs[{$i}].help" => $input['help'], "inputs[{$i}].wrong" => $input['wrong'], "inputs[{$i}].from.empty" => $input['from']['empty'] ?? null, "inputs[{$i}].manual.help" => $input['manual']['help'] ?? null];
        }
        foreach ($app->errors as $i => $error) {
            $texts["errors[{$i}].text"] = $error['text'];
        }
        foreach ($app->response['warn'] as $i => $warn) {
            $texts["response.warn[{$i}].text"] = $warn['text'];
        }
        $out = [];
        foreach (array_filter($texts, fn (?string $t): bool => $t !== null && $t !== '') as $at => $text) {
            $said = (string) preg_replace('/\*\*[^*]+\*\*|«[^»]+»/u', '', (string) $text);
            if (preg_match(self::JARGON, $said, $m) === 1) {
                $out[] = "{$at}: «{$m[0]}» es una palabra de quien programa; si es un botón, va entre ** (o «»)";
            }
            if (preg_match('/[.:?!»*]$/u', (string) $text) !== 1) {
                $out[] = "{$at}: termina en punto";
            }
        }

        return $out;
    }

    /**
     * @param  AppSource  $from
     * @param  list<string>  $before  lo que ya eligió la persona cuando se trae esto
     * @return list<string>
     */
    private static function source(GalleryApp $app, string $at, array $from, array $before, bool $searches): array
    {
        $out = self::https("{$at}.url", $from['url']);
        $known = $searches ? ['busqueda'] : [];
        foreach ($app->inputs as $input) {
            if (in_array($input['key'], $before, true) && ! $input['secret']) {
                $known = [...$known, ...self::marksOf($input)];
            }
        }
        foreach (array_diff(AppFill::marks($from['url'].json_encode($from['body'])), $known) as $mark) {
            $out[] = "{$at}: [[{$mark}]] todavía no se sabe cuando se trae la lista";
        }
        if ($searches && ! str_contains((string) json_encode($from['body']).$from['url'], '[[busqueda]]')) {
            $out[] = "{$at}: se busca por un nombre y [[busqueda]] no se manda";
        }
        if ($from['empty'] === '') {
            $out[] = "{$at}.empty: qué decir cuando no hay nada para elegir";
        }
        $columns = str_starts_with($at, 'columns');
        if ($columns ? ($from['records'] === null || $from['each'] === null) && ($from['keys'] === null || $from['type'] === null) : $from['tree'] === null && ($from['items'] === null || $from['value'] === '')) {
            $out[] = $at.($columns ? ': de dónde salen las columnas (records y each, o keys y type)' : ': de dónde salen las opciones (items y value, o tree)');
        }

        return $out;
    }

    /** ¿El de antes ya contesta todo lo que contestaría este? */
    private static function covers(array $before, array $error): bool
    {
        if ($before['on'] !== $error['on'] || $before['equals'] !== null) {
            return false;
        }
        $status = $before['status'] === [] || ($error['status'] !== [] && array_diff($error['status'], $before['status']) === []);

        return $status && ($before['contains'] === [] || ($error['contains'] !== [] && array_diff($error['contains'], $before['contains']) === []));
    }

    /**
     * Las marcas que llenan las entradas de una clase.
     *
     * @return list<string>
     */
    private static function gives(GalleryApp $app, bool $secret, ?string $type = null): array
    {
        $out = [];
        foreach ($app->inputs as $input) {
            $out = $input['secret'] === $secret && ($type === null || $input['type'] === $type) ? [...$out, ...self::marksOf($input)] : $out;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return non-empty-list<string>
     */
    private static function marksOf(array $input): array
    {
        preg_match_all('/\(\?<([a-z_]+)>/', (string) $input['parts'], $m);

        return [(string) $input['key'], ...$m[1]];
    }

    /** Lo que lleva la llamada en cada chat. */
    private static function written(GalleryApp $app): string
    {
        return $app->request['url'].implode(' ', $app->request['query']).json_encode($app->request['body'], JSON_UNESCAPED_UNICODE);
    }

    /** @param  array<string, mixed>  $raw */
    public static function sample(array $raw, string $input): string
    {
        return (string) (array_column((array) $raw['inputs'], 'sample', 'key')[$input] ?? '');
    }

    /**
     * @param  list<string>  $seen
     * @return list<string>
     */
    private static function key(string $at, string $key, array $seen): array
    {
        return [...(preg_match('/^[a-z][a-z_]{1,31}$/', $key) === 1 ? [] : ["{$at}.key: en minúsculas, sin tildes ni números"]), ...(in_array($key, $seen, true) ? ["{$at}.key: «{$key}» está dos veces"] : [])];
    }

    /**
     * @param  array{0: int, 1: int}  $between
     * @return list<string>
     */
    private static function long(string $at, string $text, array $between): array
    {
        $length = mb_strlen($text);

        return $length >= $between[0] && $length <= $between[1] ? [] : ["{$at}: tiene {$length} letras y van de {$between[0]} a {$between[1]}"];
    }

    /** @return list<string> */
    private static function https(string $at, string $url): array
    {
        return preg_match('~^https://[a-z0-9.-]+\.[a-z]{2,}(/|$)~', $url) === 1 ? [] : ["{$at}: la dirección empieza por https:// y dice de quién es"];
    }
}
