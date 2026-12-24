<?php

use App\Domain\Intelligence\Ai\Agent\Gallery\ActionGallery;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Agent\Support\GalleryRules;

/*
 * Las acciones listas para elegir (0.90.0, docs/diseno/conexiones-abiertas.md §3): cada archivo de resources/actions cumple el molde, y armada
 * con sus propios datos de ejemplo se prueba, se guarda encendida y se lee lo que contesta esa app. Si escribes una nueva
 * (resources/actions/LEEME.md), corre este archivo: dice todo lo que hay que corregir y dónde.
 */

function agfRaw(string $key): array
{
    return json_decode((string) file_get_contents(resource_path("actions/{$key}.json")), true, 512, JSON_THROW_ON_ERROR);
}

dataset('las de la lista', fn () => array_map(fn (string $path): string => basename($path, '.json'), glob(__DIR__.'/../../../resources/actions/*.json') ?: []));

/** El borrador que mandaría la pantalla, con lo que trae el archivo. */
function agfDraft(string $key): array
{
    $raw = agfRaw($key);
    $app = ActionGallery::find($key);
    $inputs = [];
    foreach ($app->inputs as $i) {
        $inputs[$i['key']] = match ($i['type']) {
            'address' => GalleryRules::sample($raw, $i['key']) ?: 'https://hooks.ejemplo.com/abc123',
            'secret' => 'clave-de-mentira-'.$i['key'],
            'choice' => 'opcion1',
            default => (string) $i['default'],
        };
    }
    $columns = [];
    if ($app->columns !== null) {
        $field = fn (string $label, ?string $type): array => ['label' => $label, 'type' => $type ?? 'string', 'options' => $type === 'enum' ? ['Uno', 'Dos'] : []];
        $columns = match ($app->columns['mode']) {
            'say' => array_map(fn (string $title, int $i): array => ['title' => $title, 'search' => $i === 0], array_keys($raw['example'][$app->response['list']][0][$app->response['each']]), [0, 1]),
            'send' => array_map(fn (array $c): array => ['title' => $c['title'], 'source' => $c['source']] + ($c['source'] === 'field' ? ['field' => $c['field']] : []), $app->columns['start']),
            default => array_map(fn (string $type, array $rule): array => ['title' => 'Columna '.$type, 'type' => $type === '*' ? null : $type, 'source' => in_array('field', $rule['sources'], true) ? 'field' : $rule['sources'][0],
                'field' => $field('Dato '.preg_replace('/[^a-z]/', '', $type), $rule['field'])], array_map(strval(...), array_keys($app->columns['types'])), array_values($app->columns['types'])),
        };
    }

    return ['template' => $key, 'name' => $app->name, 'when' => $app->when, 'inputs' => $inputs, 'columns' => $columns, 'done_template' => $app->done];
}

/** Lo que diría un cliente de ejemplo. */
function agfValues(string $key, array $draft): array
{
    $values = array_column(ActionGallery::find($key)->fields, 'example', 'key');
    foreach ($draft['columns'] as $c) {
        if (($c['source'] ?? null) === 'field') {
            $values[Str::slug($c['field']['label'], '_')] = match ($c['field']['type'] ?? 'string') {
                'number' => 3, 'date' => '2026-12-28', 'enum' => 'Uno', default => 'Quiere 20 unidades'
            };
        }
    }

    return $values;
}

it('cumple el molde y dice qué revisar', function (string $key) {
    $problems = GalleryRules::problems($key, agfRaw($key));

    expect($problems)->toBe([], $problems === [] ? '' : "Corrige resources/actions/{$key}.json:\n- ".implode("\n- ", $problems));
})->with('las de la lista');

it('cada una tiene su lugar y su nombre', function () {
    $apps = ActionGallery::all();

    expect(count(array_unique(array_map(fn ($a) => $a->position, $apps))))->toBe(count($apps))
        ->and(count(array_unique(array_map(fn ($a) => $a->name, $apps))))->toBe(count($apps));
});

it('se arma, se prueba con lo que contesta esa app y queda encendida', function (string $key) {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $api = "/api/w/{$ws->publicId()}/agent";
    $app = ActionGallery::find($key);
    Http::fake(['*' => fn () => is_string($app->example) ? Http::response($app->example) : Http::response(json_encode($app->example ?: new stdClass), 200, ['Content-Type' => 'application/json'])]);
    $draft = agfDraft($key);

    $tried = $this->actingAs($owner)->postJson("{$api}/app-actions/test", ['values' => agfValues($key, $draft)] + $draft)->assertOk()->assertJsonPath('ok', true)->assertJsonPath('text', $app->success)->json();
    // Una que consulta trae algo que decir; una que manda, no promete más de lo que esa app contestó.
    expect((array) $tried['values'] !== [])->toBe($app->kind === 'read')->and($tried['asks'] === null)->toBe($app->kind === 'read')->and($tried['open'] === null)->toBe($app->response['open'] === null);

    $saved = $this->postJson("{$api}/app-actions", ['activate' => true] + $draft)->assertCreated()->assertJsonPath('action.status', 'active')->assertJsonPath('action.permission', $app->kind === 'read' ? 'alone' : 'customer')
        ->assertJsonPath('action.system', $app->app)->assertJsonPath('action.detail.template', $key);
    $action = app(CurrentWorkspace::class)->run($ws, fn () => AgentAction::query()->sole());
    Http::assertSentCount(1);
    [$request] = Http::recorded()->first();
    $url = urldecode($request->url());

    // Nada quedó sin llenar, la clave va en su cabecera y no en la dirección ni en los datos, y no sale en lo que recibe el panel.
    expect($url.$request->body())->not->toContain('[[')->not->toContain('{{')->not->toContain('clave-de-mentira')
        ->and($saved->getContent())->not->toContain('clave-de-mentira')->not->toContain('ejemplo.com/abc123')->not->toContain('hooks.slack.com/services/')
        ->and($action->testedCurrent())->toBeTrue();
    if ($app->auth !== null) {
        expect(json_encode($request->headers()))->toContain('clave-de-mentira');
    }
})->with('las de la lista');

it('encuentra lo que está mal y dice dónde', function (string $key, Closure $break, string $expected) {
    $raw = agfRaw($key);
    $break($raw);

    expect(implode("\n", GalleryRules::problems($key, $raw)))->toContain($expected);
})->with([
    'una clave mal escrita' => ['slack', function (array &$a) {
        $a['errors'][0]['arreglo'] = 'address';
    }, 'errors[0].arreglo: esa clave no existe en el molde'],
    'una parte que falta' => ['slack', function (array &$a) {
        unset($a['steps']);
    }, 'falta «steps»'],
    'un grupo que no está en el panel' => ['slack', function (array &$a) {
        $a['group'] = 'chat';
    }, 'group: «chat» no es un grupo'],
    'sin los pasos' => ['slack', function (array &$a) {
        $a['steps'] = [['text' => 'Copia la dirección de Slack.']];
    }, 'steps: los pasos para sacar la clave'],
    'un botón a medias' => ['zapier', function (array &$a) {
        $a['steps'][0]['text'] = 'Toca **Trigger en tu Zap.';
    }, 'steps[0]: un botón empieza con ** y no termina'],
    'una dirección sin https' => ['notion', function (array &$a) {
        $a['request']['url'] = 'http://api.notion.com/v1/pages';
    }, 'request.url: la dirección empieza por https://'],
    'una marca de ningún lado' => ['slack', function (array &$a) {
        $a['request']['body']['text'] = '[[texto]]';
    }, 'request.body: [[texto]] no puede ir ahí'],
    'algo que se pide y no se usa' => ['trello', function (array &$a) {
        unset($a['request']['body']['desc']);
    }, '«descripcion» se pide y no se usa'],
    'la clave en la dirección' => ['trello', function (array &$a) {
        $a['request']['url'] .= '?key=[[clave]]';
    }, 'request.url: [[clave]] no puede ir ahí'],
    'la clave en los datos' => ['notion', function (array &$a) {
        $a['request']['body']['token'] = '[[token]]';
    }, 'request.body: [[token]] no puede ir ahí'],
    'un dato que no se pregunta' => ['slack', function (array &$a) {
        $a['texts'][0]['default'] .= ' {{barrio}}';
    }, 'texts[0].default: {{barrio}} no sale de ningún lado'],
    'una lista que necesita algo que aún no se eligió' => ['trello', function (array &$a) {
        [$a['inputs'][2], $a['inputs'][3]] = [$a['inputs'][3], $a['inputs'][2]];
    }, '[[tablero]] todavía no se sabe'],
    'un ejemplo que no se lee' => ['airtable_buscar', function (array &$a) {
        $a['example'] = ['rows' => []];
    }, 'example: no se lee con response (records · fields)'],
    'una que no puede contestar y promete' => ['zapier', function (array &$a) {
        unset($a['response']['note']);
    }, 'response.note: qué sabe el agente'],
    'un problema que nunca se diría' => ['slack', function (array &$a) {
        array_unshift($a['errors'], ['key' => 'todo', 'status' => [400, 403, 404], 'fault' => 'gone', 'fix' => 'address', 'text' => 'Slack no reconoce la dirección que tenemos.']);
    }, '«todo» va antes y ya lo cubre'],
    'un tropiezo que apagaría la acción' => ['airtable_buscar', function (array &$a) {
        $a['errors'][4]['sure'] = true;
    }, 'busy se arregla esperando'],
    'un botón que no lleva a nada' => ['zapier', function (array &$a) {
        $a['errors'][0]['fix'] = 'key';
    }, 'errors[0].fix: aquí no hay nada de eso'],
    'un código en vez de qué pasó' => ['zapier', function (array &$a) {
        $a['errors'][0]['text'] = 'Zapier contestó con un error 404 inesperado.';
    }, 'errors[0].text: dice un código'],
    'una palabra de quien programa' => ['make', function (array &$a) {
        $a['success'] = 'Make contestó con un JSON.';
    }, 'success: «JSON» es una palabra de quien programa'],
]);
