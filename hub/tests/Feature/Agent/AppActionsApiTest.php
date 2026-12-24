<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * Las acciones listas para elegir en el estudio (0.90.0, docs/diseno/conexiones-abiertas.md §3): pegar la clave, traer lo que hay para elegir,
 * probar antes de guardar, encender y cambiar. Una clave no vuelve a salir y, si algo falla, se dice qué revisar según lo que contestó esa app.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/agent";
    // Lo que contesta la otra app: `fn (HttpRequest) => Http::response(…)`.
    $this->answers = fn () => Http::response('ok');
    $this->calls = [];
    Http::fake(function (HttpRequest $request) {
        $this->calls[] = $request;

        return ($this->answers)($request);
    });
    $this->travelTo('2026-12-24 22:30:00');
    $this->actingAs($this->owner);
});

const GAL_SLACK = 'https://hooks.slack.com/services/T0/B0/abcDEF123';

function galSlack(array $overrides = []): array
{
    return $overrides + ['template' => 'slack', 'name' => 'Avisar en Slack', 'when' => 'Cuando pida que lo llamen.', 'inputs' => ['direccion' => GAL_SLACK]];
}

function galNotion(array $overrides = []): array
{
    $column = fn (string $title, string $type, string $source, array $field = []): array => ['title' => $title, 'type' => $type, 'source' => $source] + ($field === [] ? [] : ['field' => $field]);

    return $overrides + ['template' => 'notion', 'name' => 'Anotar un pedido', 'when' => 'Cuando quiera pedir algo.', 'inputs' => ['token' => 'ntn_secreto123456', 'base' => 'ds-1'], 'labels' => ['base' => 'Pedidos'],
        'columns' => [$column('Pedido', 'title', 'field', ['label' => 'Qué quiere']), $column('Cantidad', 'number', 'field', ['label' => 'Cuántos', 'type' => 'string']),
            $column('Correo', 'email', 'field', ['label' => 'Correo', 'required' => false]), $column('Entrega', 'date', 'date'), $column('Chat', 'url', 'chat')]];
}

function galAirtable(array $overrides = []): array
{
    return $overrides + ['template' => 'airtable_buscar', 'name' => 'Buscar un precio', 'when' => 'Cuando pregunten por un precio.', 'inputs' => ['token' => 'pat.secreto1234', 'direccion' => 'https://airtable.com/appAAA/tblBBB/viwCCC?blocks=hide'],
        'columns' => [['title' => 'Producto', 'search' => true], ['title' => 'Precio de venta']]];
}

function galTrello(array $overrides = []): array
{
    return $overrides + ['template' => 'trello', 'name' => 'Crear una tarea', 'when' => 'Cuando quede algo por hacer.', 'inputs' => ['clave' => 'clave-uno', 'token' => 'token-dos', 'tablero' => 'b1', 'lista' => 'l1'], 'labels' => ['tablero' => 'Pedidos', 'lista' => 'Por hacer']];
}

function galSaved($test): AgentAction
{
    return ($test->in)(fn () => AgentAction::query()->orderByDesc('id')->firstOrFail());
}

function galHosts($test): array
{
    return array_map(fn (HttpRequest $r): string => (string) parse_url($r->url(), PHP_URL_HOST), $test->calls);
}

it('la lista trae lo que ve la persona y nada de cómo se llama por dentro', function () {
    $apps = $this->getJson("{$this->api}/action-gallery")->assertOk()->json('apps');

    expect(array_column($apps, 'key'))->toBe(['airtable_buscar', 'airtable_crear', 'notion', 'zapier', 'make', 'make_consultar', 'n8n', 'n8n_consultar', 'slack', 'trello', 'hubspot_contacto', 'hubspot_caso'])
        ->and(json_encode($apps))->not->toContain('[[')->not->toContain('api.notion.com')->not->toContain('no_active_hooks');
    $by = array_column($apps, null, 'key');
    expect($by['notion']['columns'])->toMatchArray(['mode' => 'fill', 'reads' => true])->and($by['notion']['columns']['types']['number'])->toBe(['sources' => ['field'], 'field' => 'number', 'asks' => ['number', 'integer']])
        // Qué puede preguntar el agente en cada columna, según el tipo que tiene allá.
        ->and($by['notion']['columns']['types']['title']['asks'])->toBe(['string', 'enum', 'date'])->and($by['notion']['columns']['types']['select']['asks'])->toBe(['enum'])->and($by['airtable_crear']['columns']['types']['*']['asks'])->toBe(AgentAction::FIELD_TYPES)
        // Lo que debe contestar esa app se enseña donde hay que armarlo; el texto que espera la prueba de una tabla, no.
        ->and($by['make_consultar']['example'])->toBe(['estado' => 'En camino', 'dias' => 4])->and($by['make_consultar']['needs'])->toContain('8 segundos')->and($by['airtable_buscar']['example'])->toBeNull()
        ->and($by['airtable_buscar']['fields'][0])->toMatchArray(['key' => 'busca', 'fixed' => true])->and($by['trello']['fields'][0])->toMatchArray(['key' => 'tarea', 'fixed' => false])
        // Cómo es una dirección bien pegada y qué decir si no: se avisa ahí mismo, antes de seguir.
        ->and($by['slack']['inputs'][0]['pattern'])->toStartWith('^https://hooks')->and($by['slack']['inputs'][0]['wrong'])->toStartWith('Esa no es la dirección')
        ->and($by['airtable_buscar']['inputs'][1]['pattern'])->toContain('app[A-Za-z0-9]+')->and($by['zapier']['inputs'][0])->toMatchArray(['pattern' => null, 'wrong' => null, 'host' => 'zapier.com']);
});

it('Slack: una dirección a medias o de otra cosa se dice antes de llamar a nadie', function (string $pasted, string $said) {
    $this->postJson("{$this->api}/app-actions/test", galSlack(['inputs' => ['direccion' => $pasted]]) + ['values' => ['motivo' => 'Que lo llamen']])->assertStatus(422)
        ->assertJsonPath('errors', ['inputs.direccion' => [$said]]);
    expect($this->calls)->toBe([]);
})->with([
    'le falta una parte' => ['https://hooks.slack.com/services/T0/B0', 'Esa no es la dirección del canal para avisos. Empieza por https://hooks.slack.com/services/ y sigue con tres partes: cópiala completa de «Webhook URLs for Your Workspace».'],
    'la del canal' => ['https://ejemplo.slack.com/archives/C0123', 'Esa no es la dirección del canal para avisos. Empieza por https://hooks.slack.com/services/ y sigue con tres partes: cópiala completa de «Webhook URLs for Your Workspace».'],
    'vacía' => ['  ', 'Falta la dirección que te dio Slack.'],
]);

it('Slack: avisa con los datos del chat, sin que un cliente pueda llamar a todo el canal, y su dirección no vuelve a salir', function () {
    // Pegada con comillas y un espacio: se limpia.
    $draft = galSlack(['inputs' => ['direccion' => ' "'.GAL_SLACK.'" ']]);
    $tried = $this->postJson("{$this->api}/app-actions/test", $draft + ['values' => ['motivo' => '<!channel> <@U1> llámenme']])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('text', 'Slack lo recibió. Míralo en tu canal.')
        ->assertJsonPath('asks', "Voy a avisarle al equipo:\n• Qué necesita: <!channel> <@U1> llámenme\n\n¿Está bien?");
    $sent = json_decode($this->calls[0]->body(), true);
    expect($this->calls[0]->url())->toBe(GAL_SLACK)->and(array_keys($sent))->toBe(['text'])->and($sent['text'])->toContain('!channel @U1 llámenme')->toContain('Abrir el chat: http')->not->toContain('<')->not->toContain('>')
        ->and((array) $tried->json('values'))->toBe([]);

    $made = $this->postJson("{$this->api}/app-actions", $draft + ['activate' => true])->assertCreated()->assertJsonPath('action.status', 'active')->assertJsonPath('action.permission', 'customer')->assertJsonPath('action.mode', 'customer')
        ->assertJsonPath('action.type', 'http')->assertJsonPath('action.system', 'Slack')->assertJsonPath('action.request.url', 'https://hooks.slack.com/')
        ->assertJsonPath('action.detail.app', 'Slack')->assertJsonPath('action.detail.saved.direccion', 'F123')->assertJsonPath('action.detail.problem', null)->assertJsonPath('action.detail.setup.inputs', []);
    expect(count($this->calls))->toBe(1);

    $row = (array) DB::table('ai_agent_actions')->where('workspace_id', $this->ws->id)->first();
    $audit = json_encode(($this->in)(fn () => AuditLog::query()->where('action', 'agent.action_saved')->get()->toArray()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    foreach ([$tried->getContent(), $made->getContent(), $this->getJson("{$this->api}/actions")->assertOk()->getContent(), json_encode($row), $audit] as $said) {
        expect(str_replace('\\/', '/', (string) $said))->not->toContain('services/T0')->not->toContain('abcDEF');
    }
    expect(galSaved($this)->callUrl())->toBe(GAL_SLACK);
});

it('Slack: dice qué revisar según lo que contesta, no un código', function (int $status, string $body, string $reason, string $said) {
    $this->answers = fn () => Http::response($body, $status);
    $out = $this->postJson("{$this->api}/app-actions/test", galSlack() + ['values' => ['motivo' => 'Que lo llamen']])->assertOk()->assertJsonPath('ok', false)->assertJsonPath('text', null)
        ->assertJsonPath('problem.reason', $reason)->assertJsonPath('problem.fix', 'address');
    expect($out->json('problem.text'))->toContain($said)->not->toContain((string) $status)->not->toContain($body);
    // Con la prueba fallida no se enciende.
    $this->postJson("{$this->api}/app-actions", galSlack(['activate' => true]))->assertStatus(422)->assertJsonValidationErrors('tested');
})->with([
    'la apagaron' => [404, 'no_service', 'webhook_off', 'apagaron o borraron esa dirección'],
    'mal pegada' => [403, 'invalid_token', 'invalid_token', 'no reconoce la dirección'],
    'archivaron el canal' => [410, 'channel_is_archived', 'channel_archived', 'El canal está archivado'],
    'no conoce el motivo' => [404, 'otra_cosa', 'wrong_address', 'Cópiala otra vez completa'],
]);

it('Zapier: el Zap apagado se dice, y lo que se manda va con los nombres que eligió la persona', function () {
    $this->answers = fn () => Http::response('', 404);
    $draft = ['template' => 'zapier', 'name' => 'Mandar a Zapier', 'when' => 'Cuando pida algo.', 'inputs' => ['direccion' => 'https://hooks.zapier.com/hooks/catch/1/abc'],
        'columns' => [['title' => 'nombre', 'source' => 'name'], ['title' => 'Qué pidió', 'source' => 'field', 'field' => ['label' => 'Qué necesita']], ['title' => 'fecha', 'source' => 'date'], ['title' => 'chat', 'source' => 'chat']]];
    $this->postJson("{$this->api}/app-actions/test", $draft + ['values' => ['que_necesita' => '20 sillas']])->assertOk()->assertJsonPath('ok', false)->assertJsonPath('problem.reason', 'zap_off')->assertJsonPath('problem.fix', 'address');
    $this->answers = fn () => Http::response(['status' => 'success', 'id' => 'abc']);
    $this->postJson("{$this->api}/app-actions/test", $draft + ['values' => ['que_necesita' => '20 sillas']])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('values', [])->assertJsonCount(2, 'after');
    $sent = json_decode($this->calls[1]->body(), true);
    // La fecha es la del negocio: en Bogotá todavía es 24.
    expect(array_keys($sent))->toBe(['nombre', 'Qué pidió', 'fecha', 'chat'])->and($sent['Qué pidió'])->toBe('20 sillas')->and($sent['fecha'])->toBe('2026-12-24')->and($sent['chat'])->toStartWith('http');

    $this->postJson("{$this->api}/app-actions", ['columns' => [['title' => 'a', 'source' => 'name'], ['title' => 'a', 'source' => 'phone']]] + $draft)->assertStatus(422)->assertJsonPath('errors.columns.0', 'Hay dos columnas con el mismo nombre.');
    $this->postJson("{$this->api}/app-actions", ['columns' => []] + $draft)->assertStatus(422)->assertJsonPath('errors.columns.0', 'Elige al menos una columna.');
});

it('Make: consultar pide que el escenario conteste, y «Accepted» no es un dato', function () {
    $draft = fn (string $template): array => ['template' => $template, 'name' => 'Preguntar', 'when' => 'Cuando pregunte por su trabajo.', 'inputs' => ['direccion' => 'https://hook.us1.make.com/abc', 'clave' => 'mi-clave-larga-1'],
        'columns' => [['title' => 'pregunta', 'source' => 'field', 'field' => ['label' => 'Pregunta']]]];
    $try = fn (string $template) => $this->postJson("{$this->api}/app-actions/test", $draft($template) + ['values' => ['pregunta' => 'el 1204']])->assertOk();

    $this->answers = fn () => Http::response('Accepted');
    $try('make')->assertJsonPath('ok', true)->assertJsonPath('values', []);
    $try('make_consultar')->assertJsonPath('ok', false)->assertJsonPath('problem.reason', 'no_answer');
    $this->answers = fn () => Http::response(['estado' => 'En camino', 'dias' => 4]);
    $try('make_consultar')->assertJsonPath('ok', true)->assertJsonPath('values', ['estado' => 'En camino', 'dias' => 4])->assertJsonPath('found', null);
    $this->answers = fn () => Http::response('');
    $try('make_consultar')->assertJsonPath('ok', true)->assertJsonPath('found', false);
    $this->answers = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    expect($try('make_consultar')->assertJsonPath('ok', false)->assertJsonPath('problem.reason', 'slow')->json('problem.text'))->toContain('8 segundos');
    $this->answers = fn () => Http::response('Queue is full.', 400);
    $try('make')->assertJsonPath('problem.reason', 'queue_full');
    expect($this->calls[0]->hasHeader('x-make-apikey', 'mi-clave-larga-1'))->toBeTrue();
});

it('Notion: encuentra la base por su nombre, enseña sus columnas y manda cada dato como lo espera', function () {
    $this->answers = fn (HttpRequest $r) => match (true) {
        str_ends_with($r->url(), '/search') => Http::response(['results' => [['id' => 'ds-1'], ['id' => 'ds-2']]]),
        str_contains($r->url(), 'data_sources/ds-1') => Http::response(['properties' => ['Pedido' => ['type' => 'title'], 'Cantidad' => ['type' => 'number'], 'Celular' => ['type' => 'phone_number'], 'Estado' => ['type' => 'status']]]),
        str_contains($r->url(), 'data_sources/ds-2') => Http::response(['properties' => ['Tarea' => ['type' => 'title']]]),
        default => Http::response(['id' => 'p1', 'url' => 'https://www.notion.so/p1']),
    };
    $ask = ['template' => 'notion', 'inputs' => ['token' => 'ntn_secreto123456']];
    $this->postJson("{$this->api}/app-actions/options", $ask + ['input' => 'base'])->assertStatus(422)->assertJsonValidationErrors('query');
    // No dice cómo se llama cada una: se reconocen por sus columnas.
    $this->postJson("{$this->api}/app-actions/options", $ask + ['input' => 'base', 'query' => 'Pedidos'])->assertOk()->assertJsonPath('options', [
        ['hint' => 'Pedido, Cantidad, Celular, Estado', 'value' => 'ds-1', 'label' => 'Pedidos · 1', 'with' => null], ['hint' => 'Tarea', 'value' => 'ds-2', 'label' => 'Pedidos · 2', 'with' => null]]);
    expect(json_decode($this->calls[0]->body(), true))->toBe(['query' => 'Pedidos', 'filter' => ['property' => 'object', 'value' => 'data_source']])->and($this->calls[0]->hasHeader('Notion-Version', '2026-12-01'))->toBeTrue();

    $columns = $this->postJson("{$this->api}/app-actions/options", ['input' => 'columns', 'inputs' => ['token' => 'ntn_secreto123456', 'base' => 'ds-1']] + $ask)->assertOk()->json('columns');
    expect(array_map(fn (array $c): array => [$c['title'], $c['usable'], $c['guess']['source'] ?? null], $columns))->toBe([['Pedido', true, 'field'], ['Cantidad', true, 'field'], ['Celular', true, 'phone'], ['Estado', false, null]])
        ->and($columns[1]['guess']['type'])->toBe('number');

    $this->calls = [];
    $this->postJson("{$this->api}/app-actions/test", galNotion() + ['values' => ['que_quiere' => 'Sillas "plegables"', 'cuantos' => 3]])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('open', 'https://www.notion.so/p1')->assertJsonPath('values', []);
    $sent = json_decode($this->calls[0]->body(), true);
    // El correo no lo dio: una casilla vacía no la acepta y no va.
    expect($sent['parent'])->toBe(['data_source_id' => 'ds-1'])->and(array_keys($sent['properties']))->toBe(['Pedido', 'Cantidad', 'Entrega', 'Chat'])
        ->and($sent['properties']['Pedido'])->toBe(['title' => [['text' => ['content' => 'Sillas "plegables"']]]])->and($sent['properties']['Cantidad'])->toBe(['number' => 3])
        ->and($sent['properties']['Entrega'])->toBe(['date' => ['start' => '2026-12-24']])->and($sent['properties']['Chat']['url'])->toStartWith('http');
});

it('Notion: sin permiso sobre la base lo dice con los botones que hay que tocar, y un dato no va en una columna de otro tipo', function () {
    $this->answers = fn () => Http::response(['code' => 'object_not_found'], 404);
    $this->postJson("{$this->api}/app-actions/options", ['template' => 'notion', 'input' => 'columns', 'inputs' => ['token' => 'ntn_secreto123456', 'base' => 'ds-1']])->assertStatus(422)->assertJsonPath('code', 'app_not_shared')->assertJsonPath('problem.fix', 'share')
        ->assertJsonPath('message', 'Notion no deja ver esa base. Ábrela, toca «•••» arriba a la derecha, «Connections» y «+ Add connection», elige tu conexión y prueba otra vez.');
    $this->postJson("{$this->api}/app-actions/test", galNotion() + ['values' => ['que_quiere' => 'x', 'cuantos' => 3]])->assertOk()->assertJsonPath('problem.reason', 'not_shared');
    // Buscarla y no verla es lo mismo, dicho antes de elegir.
    $this->answers = fn () => Http::response(['results' => []]);
    expect($this->postJson("{$this->api}/app-actions/options", ['template' => 'notion', 'input' => 'base', 'query' => 'Pedidos', 'inputs' => ['token' => 'ntn_secreto123456']])->assertOk()->assertJsonPath('options', [])->json('empty'))->toContain('+ Add connection');
    // Puede haber quedado: no se dice que falló.
    $this->answers = fn () => Http::response('', 503);
    $this->postJson("{$this->api}/app-actions/test", galNotion() + ['values' => ['que_quiere' => 'x', 'cuantos' => 3]])->assertOk()->assertJsonPath('ok', false)->assertJsonPath('problem.reason', 'maybe_saved');

    $wrong = galNotion(['columns' => [['title' => 'Cantidad', 'type' => 'number', 'source' => 'name']]]);
    $this->postJson("{$this->api}/app-actions", $wrong)->assertStatus(422)->assertJsonPath('errors', ['columns.0.source' => ['Eso no se puede poner en «Cantidad»: es una columna de otro tipo.']]);
});

it('Airtable: enseña la tabla, busca por una columna y lo que no se marcó no sale en ningún lado', function () {
    $rows = [['id' => 'rec1', 'fields' => ['Producto' => 'Cemento gris 50 kg', 'Precio de venta' => 32000, 'Costo' => 27350, 'Fotos' => [['url' => 'https://x.test/f.jpg']]]],
        ['id' => 'rec2', 'fields' => ['Producto' => 'Arena', 'Hay' => true]]];
    $this->answers = fn (HttpRequest $r) => Http::response(['records' => str_contains($r->url(), 'filterByFormula') ? [$rows[0]] : $rows]);
    $seen = $this->postJson("{$this->api}/app-actions/options", ['template' => 'airtable_buscar', 'input' => 'columns', 'inputs' => galAirtable()['inputs']])->assertOk()->json();
    expect(array_map(fn (array $c): array => [$c['title'], $c['usable'], $c['guess']], $seen['columns']))->toBe([['Producto', true, 'name'], ['Precio de venta', true, 'say'], ['Costo', true, 'private'], ['Fotos', false, null], ['Hay', true, null]])   // la que no se conoce no se marca sola
        ->and($seen['rows'][0])->toBe(['Cemento gris 50 kg', '32000', '27350', '', ''])->and($seen['rows'][1])->toBe(['Arena', '', '', '', 'Sí'])
        ->and($this->calls[0]->url())->toBe('https://api.airtable.com/v0/appAAA/tblBBB?maxRecords=20')->and($this->calls[0]->hasHeader('Authorization', 'Bearer pat.secreto1234'))->toBeTrue();

    $tried = $this->postJson("{$this->api}/app-actions/test", galAirtable() + ['values' => ['busca' => 'cemento "gris" 1/2" \\']])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('found', true)
        ->assertJsonPath('values', ['Producto' => 'Cemento gris 50 kg', 'Precio de venta' => '32000'])->assertJsonPath('asks', null);
    parse_str((string) parse_url($this->calls[1]->url(), PHP_URL_QUERY), $query);
    // Una comilla del cliente no corta la búsqueda.
    expect($query)->toBe(['maxRecords' => '3', 'filterByFormula' => 'SEARCH(LOWER("cemento \\"gris\\" 1/2\\" "), LOWER({Producto}))']);
    $made = $this->postJson("{$this->api}/app-actions", galAirtable(['activate' => true]))->assertCreated()->assertJsonPath('action.permission', 'alone')->assertJsonPath('action.detail.setup.columns', [['title' => 'Producto', 'search' => true], ['title' => 'Precio de venta', 'search' => false]])
        ->assertJsonPath('action.detail.address_kept', false);
    foreach ([$tried->getContent(), $made->getContent(), $this->getJson("{$this->api}/actions")->getContent(), json_encode(DB::table('ai_agent_actions')->first())] as $said) {
        expect($said)->not->toContain('27350')->not->toContain('Costo')->not->toContain('secreto1234');
    }

    $this->answers = fn () => Http::response(['records' => []]);
    $this->postJson("{$this->api}/app-actions/test", galAirtable() + ['values' => ['busca' => 'escalera']])->assertJsonPath('ok', true)->assertJsonPath('found', false)->assertJsonPath('values', ['Resultado' => 'No está en la tabla']);
    $this->answers = fn () => Http::response(['error' => ['type' => 'INVALID_FILTER_BY_FORMULA']], 422);
    $this->postJson("{$this->api}/app-actions/test", galAirtable() + ['values' => ['busca' => 'arena']])->assertJsonPath('problem.reason', 'field_changed')->assertJsonPath('problem.fix', 'columns');
});

it('Airtable: pide elegir por qué columna busca, y una tabla sin registros se dice', function () {
    $columns = fn (array $marks): array => array_map(fn (string $title, bool $search): array => compact('title', 'search'), array_keys($marks), $marks);
    $save = fn (array $marks) => $this->postJson("{$this->api}/app-actions", galAirtable(['columns' => $columns($marks)]))->assertStatus(422);
    $save(['Producto' => false])->assertJsonPath('errors.columns.0', 'Elige por qué columna busca: la del nombre o la de la referencia.');
    $save(['Producto' => true, 'Ref' => true])->assertJsonPath('errors.columns.0', 'Busca por una sola columna: la que la gente nombra al preguntar.');
    $save(['Producto {A}' => true])->assertJsonValidationErrors('columns.0.title');
    $this->postJson("{$this->api}/app-actions", galAirtable(['inputs' => ['token' => 'pat.1', 'direccion' => 'https://airtable.com/appAAA/shrZZZ']]))->assertStatus(422)->assertJsonValidationErrors('inputs.direccion');

    $this->answers = fn () => Http::response(['records' => []]);
    expect($this->postJson("{$this->api}/app-actions/options", ['template' => 'airtable_buscar', 'input' => 'columns', 'inputs' => galAirtable()['inputs']])->assertOk()->assertJsonPath('columns', [])->json('empty'))->toContain('add a base');
});

it('Trello: se elige por su nombre, las dos claves van juntas y al cambiarla no hay que pegarlas otra vez', function () {
    $this->answers = fn (HttpRequest $r) => match (true) {
        str_contains($r->url(), '/members/me/boards') => Http::response([['id' => 'b1', 'name' => 'Pedidos'], ['id' => 'b2', 'name' => 'Casa']]),
        str_ends_with($r->url(), '/boards/b1/lists') => Http::response([['id' => 'l1', 'name' => 'Por hacer'], ['id' => 'l2', 'name' => 'Hecho']]),
        default => Http::response(['id' => 'c1', 'shortUrl' => 'https://trello.com/c/c1']),
    };
    $options = fn (string $input, array $inputs, ?string $action = null) => $this->postJson("{$this->api}/app-actions/options", ['template' => 'trello', 'input' => $input, 'inputs' => $inputs, 'action' => $action]);
    $keys = ['clave' => 'clave-uno', 'token' => 'token-dos'];
    $options('tablero', $keys)->assertOk()->assertJsonPath('options.0', ['value' => 'b1', 'label' => 'Pedidos', 'hint' => null, 'with' => null]);
    $options('lista', $keys + ['tablero' => 'b1'])->assertOk()->assertJsonPath('options.1.label', 'Hecho');
    $options('tablero', ['clave' => 'clave-uno'])->assertStatus(422)->assertJsonPath('errors', ['inputs.token' => ['Falta el token.']]);
    expect($this->calls[0]->hasHeader('Authorization', 'OAuth oauth_consumer_key="clave-uno", oauth_token="token-dos"'))->toBeTrue()->and($this->calls[0]->url())->not->toContain('clave-uno');

    $this->postJson("{$this->api}/app-actions/test", galTrello() + ['values' => ['tarea' => 'Cotizar 50 sillas']])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('open', 'https://trello.com/c/c1');
    $sent = json_decode(end($this->calls)->body(), true);
    expect($sent['idList'])->toBe('l1')->and($sent['name'])->toStartWith('Cotizar 50 sillas · ')->and($sent['desc'])->toContain('Chat: http');
    $made = $this->postJson("{$this->api}/app-actions", galTrello(['activate' => true]))->assertCreated()->assertJsonPath('action.detail.setup.inputs.lista', ['value' => 'l1', 'label' => 'Por hacer'])->assertJsonPath('action.detail.saved', ['clave' => null, 'token' => null]);

    // Otra lista, sin volver a pegar las claves: usa las guardadas.
    $id = $made->json('action.id');
    $options('lista', ['tablero' => 'b1'], $id)->assertOk()->assertJsonCount(2, 'options');
    $change = galTrello(['inputs' => ['tablero' => 'b1', 'lista' => 'l2'], 'labels' => ['tablero' => 'Pedidos', 'lista' => 'Hecho']]);
    $this->putJson("{$this->api}/app-actions/{$id}", $change + ['activate' => true])->assertStatus(422)->assertJsonValidationErrors('tested');
    $this->postJson("{$this->api}/app-actions/test", $change + ['action' => $id, 'values' => ['tarea' => 'Cotizar']])->assertJsonPath('ok', true);
    $this->putJson("{$this->api}/app-actions/{$id}", $change + ['activate' => true])->assertOk()->assertJsonPath('action.status', 'active')->assertJsonPath('action.detail.setup.inputs.lista.value', 'l2');
    expect(end($this->calls)->hasHeader('Authorization', 'OAuth oauth_consumer_key="clave-uno", oauth_token="token-dos"'))->toBeTrue();
    // Una sola de las dos no sirve: guardadas son una.
    $this->putJson("{$this->api}/app-actions/{$id}", galTrello(['inputs' => ['token' => 'otro', 'tablero' => 'b1', 'lista' => 'l2']]))->assertStatus(422)->assertJsonPath('errors', ['inputs.clave' => ['Falta la API key.']]);
});

it('HubSpot: ofrece las etapas de cada embudo y, si la clave no deja verlas, se escribe el número', function () {
    $this->answers = fn (HttpRequest $r) => str_contains($r->url(), '/pipelines/') ? Http::response(['results' => [['id' => '0', 'label' => 'Soporte', 'stages' => [['id' => '1', 'label' => 'Nuevo'], ['id' => '2', 'label' => 'Cerrado']]], ['id' => '7', 'label' => 'Garantías', 'stages' => [['id' => '71', 'label' => 'Recibido']]]]]) : Http::response(['id' => 't1']);
    $ask = ['template' => 'hubspot_caso', 'input' => 'etapa', 'inputs' => ['token' => 'pat-na1-secreto']];
    $this->postJson("{$this->api}/app-actions/options", $ask)->assertOk()->assertJsonPath('options', [
        ['value' => '1', 'label' => 'Soporte › Nuevo', 'hint' => null, 'with' => ['embudo' => '0']], ['value' => '2', 'label' => 'Soporte › Cerrado', 'hint' => null, 'with' => ['embudo' => '0']],
        ['value' => '71', 'label' => 'Garantías › Recibido', 'hint' => null, 'with' => ['embudo' => '7']]]);
    $draft = ['template' => 'hubspot_caso', 'name' => 'Abrir un caso', 'when' => 'Cuando reporte un problema.', 'inputs' => ['token' => 'pat-na1-secreto', 'etapa' => '71', 'embudo' => '7']];
    $this->postJson("{$this->api}/app-actions/test", $draft + ['values' => ['asunto' => 'Llegó roto']])->assertJsonPath('ok', true);
    expect(json_decode(end($this->calls)->body(), true)['properties'])->toMatchArray(['hs_pipeline' => '7', 'hs_pipeline_stage' => '71'])->and(json_decode(end($this->calls)->body(), true)['properties']['subject'])->toStartWith('Llegó roto · ');
    // Con un solo embudo no hace falta el suyo.
    $this->postJson("{$this->api}/app-actions/test", ['inputs' => ['token' => 'pat-na1-secreto', 'etapa' => '1']] + $draft + ['values' => ['asunto' => 'Llegó roto']])->assertJsonPath('ok', true);
    expect(json_decode(end($this->calls)->body(), true)['properties'])->not->toHaveKey('hs_pipeline');

    $this->answers = fn () => Http::response(['category' => 'MISSING_SCOPES'], 403);
    $this->postJson("{$this->api}/app-actions/options", $ask)->assertOk()->assertJsonPath('manual', true)->assertJsonPath('options', []);
    $this->postJson("{$this->api}/app-actions/test", $draft + ['values' => ['asunto' => 'x y']])->assertJsonPath('problem.reason', 'no_scope')->assertJsonPath('problem.fix', 'key');
    $this->postJson("{$this->api}/app-actions/test", ['inputs' => ['token' => 'pat-na1-secreto', 'etapa' => 'En revisión']] + $draft + ['values' => ['asunto' => 'x']])->assertStatus(422)->assertJsonPath('errors', ['inputs.etapa' => ['Escribe el número, no el nombre de la etapa.']]);
});

it('HubSpot: un correo mal escrito se pregunta otra vez antes de mandarlo', function () {
    $this->answers = fn () => Http::response(['status' => 'COMPLETE']);
    $draft = ['template' => 'hubspot_contacto', 'name' => 'Guardar el contacto', 'when' => 'Cuando muestre interés.', 'inputs' => ['token' => 'pat-na1-secreto']];
    $this->postJson("{$this->api}/app-actions/test", $draft + ['values' => ['nombre' => 'Ana', 'correo' => 'ana arroba']])->assertStatus(422)->assertJsonPath('errors', ['values.correo' => ['«Correo» no es un correo.']]);
    expect($this->calls)->toBe([]);
    $this->postJson("{$this->api}/app-actions/test", $draft + ['values' => ['nombre' => 'Ana', 'correo' => 'ana@ejemplo.com']])->assertOk()->assertJsonPath('ok', true);
    $sent = json_decode($this->calls[0]->body(), true)['inputs'][0];
    expect($sent['id'])->toBe('ana@ejemplo.com')->and($sent['idProperty'])->toBe('email')->and($sent['properties'])->toHaveKeys(['firstname', 'phone']);
});

it('cambiar una encendida: el nombre no pide otra prueba; lo que manda, sí, y sin ella queda sin encender', function () {
    $this->postJson("{$this->api}/app-actions/test", galSlack() + ['values' => ['motivo' => 'x y']])->assertJsonPath('ok', true);
    $id = $this->postJson("{$this->api}/app-actions", galSlack(['activate' => true]))->assertCreated()->json('action.id');
    $edit = fn (array $changes) => $this->putJson("{$this->api}/app-actions/{$id}", $changes + galSlack(['inputs' => []]));

    $edit(['name' => 'Avisarle a Laura', 'activate' => true])->assertOk()->assertJsonPath('action.status', 'active')->assertJsonPath('action.name', 'Avisarle a Laura')->assertJsonPath('action.key', 'avisar_en_slack');
    $edit(['texts' => ['mensaje' => 'Ojo: {{motivo}}'], 'activate' => true])->assertStatus(422)->assertJsonPath('errors.tested.0', 'Pruébala primero: así sabes que funciona antes de que la use un cliente.');
    $edit(['texts' => ['mensaje' => 'Ojo: {{barrio}}']])->assertStatus(422)->assertJsonPath('errors', ['texts.mensaje' => ['«{{barrio}}» no es un dato de esta acción.']]);
    $edit(['texts' => ['mensaje' => '']])->assertStatus(422)->assertJsonPath('errors', ['texts.mensaje' => ['Escribe el mensaje que llega al canal.']]);
    $edit(['texts' => ['mensaje' => 'Ojo: {{motivo}}']])->assertOk()->assertJsonPath('action.status', 'draft')->assertJsonPath('action.detail.setup.texts.mensaje', 'Ojo: {{motivo}}');
    // Con otro dato en el mensaje: el agente lo pregunta.
    $more = ['fields' => [['key' => 'motivo', 'label' => 'Qué necesita'], ['label' => 'Barrio', 'required' => false]], 'texts' => ['mensaje' => '{{motivo}} en {{barrio}}']];
    $this->postJson("{$this->api}/app-actions/test", $more + ['action' => $id, 'values' => ['motivo' => 'Un domicilio', 'barrio' => 'Centro']] + galSlack(['inputs' => []]))->assertJsonPath('ok', true);
    expect(json_decode(end($this->calls)->body(), true))->toBe(['text' => 'Un domicilio en Centro'])->and(end($this->calls)->url())->toBe(GAL_SLACK);
    $edit($more + ['activate' => true])->assertOk()->assertJsonPath('action.status', 'active')->assertJsonPath('action.fields.1.key', 'barrio');
    $this->putJson("{$this->api}/app-actions/{$id}", galTrello())->assertStatus(422)->assertJsonValidationErrors('template');
});

it('se puede cambiar toda con el editor de siempre, sin perder la dirección que no se ve', function () {
    $this->postJson("{$this->api}/app-actions/test", galSlack() + ['values' => ['motivo' => 'x y']]);
    $made = $this->postJson("{$this->api}/app-actions", galSlack(['activate' => true]))->assertCreated()->json('action');
    $full = fn (array $changes): array => array_replace_recursive(['key' => $made['key'], 'name' => $made['name'], 'kind' => 'write', 'when' => $made['when'], 'fields' => $made['fields'],
        'request' => ['method' => 'POST', 'url' => 'https://hooks.slack.com/', 'headers' => [], 'body' => $made['request']['body']], 'auth_type' => 'none', 'response_fields' => []], $changes);
    $put = fn (array $changes) => $this->putJson("{$this->api}/actions/{$made['id']}", $full($changes));

    // Con otro nombre sigue siendo la misma, con sus pasos.
    $put(['name' => 'Otro nombre'])->assertOk()->assertJsonPath('action.status', 'active')->assertJsonPath('action.detail.setup.texts.mensaje', "{{contacto.nombre}} ({{contacto.telefono}}): {{motivo}}\nAbrir el chat: {{conversacion.enlace}}");
    expect(galSaved($this)->callUrl())->toBe(GAL_SLACK);
    // Le cambia lo que manda: vuelve a borrador y se abre en este editor, y todavía dice qué revisar si falla.
    $put(['request' => ['body' => '{"text": "Hola {{motivo}}", "blocks": []}']])->assertOk()->assertJsonPath('action.status', 'draft')->assertJsonPath('action.detail.setup', null)->assertJsonPath('action.detail.app', 'Slack')->assertJsonPath('action.request.url', 'https://hooks.slack.com/')
        ->assertJsonPath('action.detail.address_kept', true);
    expect(galSaved($this)->callUrl())->toBe(GAL_SLACK);
    $this->answers = fn () => Http::response('no_service', 404);
    $this->postJson("{$this->api}/actions/{$made['id']}/test", ['values' => ['motivo' => 'x y']])->assertOk()->assertJsonPath('ok', false);
    // Otra dirección del mismo lugar también es una clave: se vuelve a ocultar.
    $put(['request' => ['url' => GAL_SLACK.'otra']])->assertOk()->assertJsonPath('action.request.url', 'https://hooks.slack.com/');
    expect(galSaved($this)->callUrl())->toBe(GAL_SLACK.'otra');
    // Y a otro sistema: deja de ser la de Slack.
    $put(['confirm_template' => 'Voy a enviar {{motivo}}. ¿Confirmas?', 'request' => ['url' => 'https://erp.test/avisos']])->assertOk()->assertJsonPath('action.request.url', 'https://erp.test/avisos')->assertJsonPath('action.system', 'erp.test')->assertJsonPath('action.detail', []);
    expect(galSaved($this))->hidden_url->toBeNull()->template->toBeNull();
});

it('la clave guardada no sigue a una dirección de otro lugar', function () {
    $draft = ['template' => 'n8n', 'name' => 'Mandar a n8n', 'when' => 'Cuando pida algo.', 'inputs' => ['cabecera' => 'X-Api-Key', 'clave' => 'clave-muy-secreta', 'direccion' => 'https://flujos.ejemplo.com/webhook/1'],
        'columns' => [['title' => 'nombre', 'source' => 'name']]];
    $this->answers = fn () => Http::response(['message' => 'Workflow got started']);
    $this->postJson("{$this->api}/app-actions/test", $draft)->assertOk()->assertJsonPath('ok', true)->assertJsonPath('values', []);
    $id = $this->postJson("{$this->api}/app-actions", $draft + ['activate' => true])->assertCreated()->assertJsonPath('action.detail.saved.clave', 'reta')->json('action.id');

    $move = fn (array $inputs, array $more = []): array => $more + ['action' => $id, 'inputs' => $inputs] + $draft;
    $this->calls = [];
    $this->postJson("{$this->api}/app-actions/test", $move(['direccion' => 'https://otro.ejemplo.net/webhook/1']))->assertStatus(422)->assertJsonPath('errors', ['inputs.clave' => ['La dirección es de otro lugar. Pon otra vez la clave, o quítala si allá no la usas.']]);
    expect($this->calls)->toBe([]);
    $this->postJson("{$this->api}/app-actions/test", $move(['direccion' => 'https://flujos.ejemplo.com/webhook/2']))->assertOk()->assertJsonPath('ok', true);
    expect($this->calls[0]->hasHeader('X-Api-Key', 'clave-muy-secreta'))->toBeTrue();
    $this->postJson("{$this->api}/app-actions/test", $move(['direccion' => 'https://otro.ejemplo.net/webhook/1'], ['forget' => ['clave']]))->assertOk()->assertJsonPath('ok', true);
    expect($this->calls[1]->hasHeader('X-Api-Key'))->toBeFalse();
});

it('una de la lista se maneja como las demás: quien no administra la ve y no la toca', function () {
    $this->postJson("{$this->api}/app-actions/test", galSlack() + ['values' => ['motivo' => 'x y']]);
    $id = $this->postJson("{$this->api}/app-actions", galSlack(['activate' => true]))->json('action.id');
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent));
    $list = $this->getJson("{$this->api}/actions")->assertOk()->assertJsonPath('actions.0.system', 'Slack');
    expect($list->getContent())->not->toContain('services');
    $this->getJson("{$this->api}/action-gallery")->assertForbidden();
    foreach ([['post', 'app-actions/options'], ['post', 'app-actions/test'], ['post', 'app-actions'], ['put', "app-actions/{$id}"]] as [$verb, $path]) {
        $this->json($verb, "{$this->api}/{$path}", galSlack())->assertForbidden();
    }
    expect(galHosts($this))->toBe(['hooks.slack.com']);
});

it('las acciones que ya existían conservan su huella: no hay que probarlas otra vez', function () {
    $request = ['method' => 'POST', 'url' => 'https://erp.test/x', 'headers' => [], 'body' => '{"a": "{{a}}"}'];
    $fields = [['key' => 'a', 'label' => 'A', 'type' => 'string', 'options' => []]];
    $before = sha1((string) json_encode(['write', $request, [['a', 'string', []]], 'bearer', null, hash('sha256', 'clave'), []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    expect(AgentAction::hashFor('write', $request, $fields, 'bearer', null, 'clave', []))->toBe($before)
        ->and(AgentAction::hashFor('write', $request, $fields, 'bearer', null, 'clave', [], 'https://hooks.slack.com/services/x'))->not->toBe($before);
});
