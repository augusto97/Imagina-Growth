<?php

use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Testing\FakeMcpServer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Net\HostResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AgentApps\Support\AppFixtures;

/*
 * «Conectar otra app» por la API (0.90.0, docs/diseno/conexiones-abiertas.md §4): conectar, ver lo que sabe hacer, prender una por una, cambiarla y
 * desconectarla. La clave entra y nunca sale.
 */
uses(AppFixtures::class);

beforeEach(function () {
    $this->setUpApps();
    $this->server = FakeMcpServer::install()->needsKey('zap-CLAVE-123456')
        ->tool('search_orders', 'Search orders by number.', ['number' => ['type' => 'string'], 'customer_phone' => ['type' => 'string']], ['number'], ['readOnlyHint' => true])
        ->tool('create_invoice', 'Creates an invoice for a customer.', ['email' => ['type' => 'string'], 'total' => ['type' => 'number'], 'type' => ['enum' => ['A', 'B']]], ['email', 'total'])
        ->tool('upload_photo', 'Uploads a photo.', ['photo' => ['type' => 'string', 'contentEncoding' => 'base64']], ['photo']);
    $this->actingAs($this->owner);
    $this->connect = fn (array $data = []): TestResponse => $this->postJson("{$this->api}/agent/apps", $data + ['link' => $this->server->url, 'key' => 'zap-CLAVE-123456']);
    $this->tools = fn (string $app): array => array_column($this->getJson("{$this->api}/agent/apps/{$app}")->assertOk()->json('app.tools'), null, 'name');
    $this->set = function (string $app, string $tool, array $data = []): TestResponse {
        $t = ($this->tools)($app)[$tool];

        return $this->putJson("{$this->api}/agent/apps/{$app}/tools", $data + ['tool' => $tool, 'on' => true, 'seen' => $t['hash'], 'name' => $t['title'], 'when' => 'Cuando lo pidan.',
            'kind' => $t['proposal']['kind'], 'permission' => $t['proposal']['permission']]);
    };
});

it('se pega el enlace, se conecta y se ve lo que sabe hacer, todo apagado y con una propuesta', function () {
    $r = ($this->connect)()->assertCreated();
    expect($r->json('app'))->toMatchArray(['name' => 'App de prueba', 'service' => 'other', 'host' => 'mcp.app.test', 'auth' => 'key', 'status' => 'on', 'problem_text' => null, 'tools_count' => 3, 'on' => 0, 'changed' => 0]);
    [$search, $invoice, $photo] = $r->json('app.tools');
    expect($search)->toMatchArray(['name' => 'search_orders', 'title' => 'Buscar pedidos', 'reads' => true, 'why' => null, 'why_text' => null, 'action' => null, 'gone' => false])
        ->and($search['proposal'])->toBe(['name' => 'Buscar pedidos', 'when' => $search['proposal']['when'], 'kind' => 'read', 'permission' => 'alone', 'fill' => ['customer_phone' => 'phone']])
        ->and($search['fields'][0])->toBe(['key' => 'number', 'label' => 'Número', 'type' => 'string', 'type_text' => 'Un texto', 'required' => true, 'about' => null, 'options' => [], 'from_contact' => true, 'fixable' => true])
        // No dice si cambia algo: se propone preguntarle al equipo.
        ->and($invoice['proposal'])->toMatchArray(['kind' => 'write', 'permission' => 'team', 'fill' => ['email' => 'email']])
        ->and($photo)->toMatchArray(['why' => 'files', 'why_text' => 'Pide un archivo, y tu agente no puede mandar archivos a otra app.']);
    $this->getJson("{$this->api}/agent/apps")->assertOk()->assertJsonCount(1, 'apps')->assertJsonMissingPath('apps.0.tools')
        ->assertJsonPath('limits', ['apps' => 10, 'connected' => 1, 'tools' => 15, 'on' => 0])->assertJsonPath('loose', false);
});

it('dice qué falta: el enlace, la clave o la cuenta', function (array $data, array $answer, int $status) {
    $r = $this->postJson("{$this->api}/agent/apps", $data)->assertStatus($status);
    $status === 422 ? expect($r->json('errors'))->toBe($answer) : expect($r->json())->toMatchArray($answer);
    expect($this->inWs(fn () => AgentApp::query()->count()))->toBe(0);
})->with([
    'nada' => [[], ['link' => ['Eso no parece un enlace. Cópialo completo desde la app: empieza por https://']], 422],
    'cualquier cosa' => [['link' => 'mi zapier'], ['link' => ['Eso no parece un enlace. Cópialo completo desde la app: empieza por https://']], 422],
    'sin la clave' => [['link' => FakeMcpServer::URL], ['needs' => 'key', 'service' => 'other', 'name' => 'mcp.app.test'], 200],
    'con otra clave' => [['link' => FakeMcpServer::URL, 'key' => 'mala'], ['key' => ['mcp.app.test no aceptó la clave. Revisa que esté completa o crea una nueva en esa app y pégala.']], 422],
    'una clave rara' => [['link' => FakeMcpServer::URL, 'key' => "dos\nlíneas"], ['key' => ['Esa clave no parece completa. Cópiala otra vez, sin saltos de línea.']], 422],
    'un encabezado que no va' => [['link' => FakeMcpServer::URL, 'key' => 'x', 'header' => 'Cookie'], ['header' => ['Ese nombre de encabezado no sirve. Cópialo igual que en la app, por ejemplo X-Api-Key.']], 422],
]);

it('reconoce el enlace de prueba de n8n y los de antes', function (string $link, string $text) {
    $this->postJson("{$this->api}/agent/apps", ['link' => $link, 'service' => 'n8n'])->assertStatus(422)->assertJsonPath('errors.link.0', $text);
})->with([
    ['https://mcp.app.test/mcp-test/3f2a', 'Ese es el enlace de prueba de n8n: solo contesta mientras lo pruebas allá. Copia el de producción («Production URL») y activa el flujo.'],
    ['https://mcp.app.test/mcp/3f2a/sse', 'Ese enlace es de los de antes: termina en /sse. Busca en n8n el que no termina así y pégalo.'],
]);

it('una red interna no se toca, ni directa ni por DNS', function (string $link) {
    config(['igr.webhooks.allow_private_urls' => false]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34', '169.254.169.254'];
        }
    });
    $server = FakeMcpServer::install($link)->tool('x');
    $this->postJson("{$this->api}/agent/apps", ['link' => $link])->assertStatus(422)->assertJsonPath('reason', 'unsafe_url')
        ->assertJsonPath('errors.link.0', 'No encontramos esa dirección en internet. Revisa que el enlace esté completo y que no sea de una red interna.');
    $this->postJson("{$this->api}/agent/apps/login", ['link' => $link])->assertStatus(422)->assertJsonPath('reason', 'unsafe_url');
    expect($server->requests)->toBe([]);
})->with(['https://169.254.169.254/latest/mcp', 'https://localhost/mcp', 'https://10.0.0.5:8443/mcp', 'https://redis.internal/mcp', 'https://parece-publica.test/mcp']);

it('una app con 300 herramientas en varias páginas se lee completa y la pantalla sigue liviana', function () {
    $server = FakeMcpServer::install('https://grande.otra.test/mcp')->pagesOf(50);
    foreach (range(1, 300) as $n) {
        $server->tool("tool_{$n}", str_repeat("Hace la cosa {$n}. ", 200), ['q' => ['type' => 'string']], ['q'], ['readOnlyHint' => true]);
    }
    $r = $this->postJson("{$this->api}/agent/apps", ['link' => $server->url])->assertCreated()->assertJsonPath('app.tools_count', 300)->assertJsonPath('app.tools_complete', true);
    expect($r->json('app.tools'))->toHaveCount(300);
    DB::enableQueryLog();
    $list = $this->getJson("{$this->api}/agent/apps")->assertOk();
    expect(strlen((string) $list->getContent()))->toBeLessThan(1500)->and(collect(DB::getQueryLog())->contains(fn (array $q): bool => str_contains($q['query'], '`tools`')))->toBeFalse();
});

it('la misma app no se conecta dos veces, y hay un tope', function () {
    ($this->connect)()->assertCreated();
    ($this->connect)()->assertStatus(422)->assertJsonPath('errors.link.0', 'Ya conectaste esa app: es «App de prueba».');
    config(['igr-ai.apps.max_per_workspace' => 1]);
    $other = FakeMcpServer::install('https://otra.otra.test/mcp')->tool('x');
    $this->postJson("{$this->api}/agent/apps", ['link' => $other->url])->assertStatus(422)->assertJsonPath('errors.link.0', 'Ya tienes 1 apps conectadas, que es el tope. Desconecta una que no uses.');
    expect($other->requests)->toBe([]);
});

it('se prende una por una, con lo que la persona escribió', function () {
    $app = ($this->connect)()->json('app.id');
    $r = ($this->set)($app, 'search_orders', ['name' => 'Consultar mi pedido', 'when' => 'Cuando pregunten por un pedido.', 'data' => ['number' => ['label' => 'Número del pedido'], 'customer_phone' => ['from' => 'phone']]])->assertOk();
    $tool = collect($r->json('app.tools'))->firstWhere('name', 'search_orders');
    expect($tool['action'])->toMatchArray(['on' => true, 'name' => 'Consultar mi pedido', 'when' => 'Cuando pregunten por un pedido.', 'kind' => 'read', 'permission' => 'alone', 'labels' => ['number' => 'Número del pedido'],
        'fill' => ['customer_phone' => ['from' => 'phone']], 'change' => null, 'down' => null, 'uses_30d' => 0])
        ->and($r->json('limits.on'))->toBe(1)->and($r->json('app.on'))->toBe(1);

    // Se usa, y se cuenta.
    FakeAiGateway::install()->callTool('action_consultar_mi_pedido', ['number' => '1045'])->reply('Va en camino.');
    $this->customerSays('¿Y mi pedido 1045?');
    expect($this->server->calls[0]['arguments'])->toBe(['number' => '1045', 'customer_phone' => '+573001234567'])
        ->and(($this->tools)($app)['search_orders']['action']['uses_30d'])->toBe(1);

    // Apagarla guarda lo que se escribió; prenderla otra vez es la misma.
    $id = $tool['action']['id'];
    $this->putJson("{$this->api}/agent/apps/{$app}/tools", ['tool' => 'search_orders', 'on' => false])->assertOk()->assertJsonPath('limits.on', 0);
    expect(($this->tools)($app)['search_orders']['action'])->toMatchArray(['id' => $id, 'on' => false, 'name' => 'Consultar mi pedido']);
    ($this->set)($app, 'search_orders', ['name' => 'Otro nombre'])->assertOk();
    expect(($this->tools)($app)['search_orders']['action'])->toMatchArray(['id' => $id, 'on' => true, 'name' => 'Otro nombre'])
        ->and($this->inWs(fn () => AgentAction::query()->count()))->toBe(1);
});

it('lo que no se puede: con su motivo y el campo donde se arregla', function (string $tool, array $data, string $field, string $text) {
    $app = ($this->connect)()->json('app.id');
    expect(($this->set)($app, $tool, $data)->assertStatus(422)->json('errors'))->toBe([$field => [$text]]);
    expect($this->inWs(fn () => AgentAction::query()->where('status', 'active')->count()))->toBe(0);
})->with([
    'una que pide un archivo' => ['upload_photo', [], 'tool', 'Pide un archivo, y tu agente no puede mandar archivos a otra app.'],
    'una que ya no está' => ['search_orders', ['tool' => 'otra'], 'tool', 'Esa herramienta ya no está en App de prueba.'],
    'cambió mientras la miraba' => ['search_orders', ['seen' => 'vieja'], 'seen', 'App de prueba cambió esta herramienta mientras la mirabas. Ya te la mostramos como está ahora: revísala y préndela.'],
    'sin decir cuándo' => ['search_orders', ['when' => ''], 'when', 'Cuándo la usa es obligatorio.'],
    'confirmar una que solo consulta' => ['search_orders', ['permission' => 'customer'], 'permission', '«Buscar pedidos» solo consulta un dato en App de prueba: tu agente la usa sola o le pregunta a tu equipo.'],
    'un número que no es' => ['create_invoice', ['data' => ['total' => ['from' => 'fixed', 'value' => 'mucho']]], 'data.total.value', '«Total» tiene que ser un número.'],
    'un número de la ficha' => ['create_invoice', ['data' => ['total' => ['from' => 'phone']]], 'data.total.from', '«Total» no es un texto: ese dato no puede salir de la ficha del cliente.'],
    'una opción que no está' => ['create_invoice', ['data' => ['type' => ['from' => 'fixed', 'value' => 'Z']]], 'data.type.value', '«Tipo» tiene que ser una de estas opciones: A, B.'],
]);

it('una que cambió se revisa con el antes y el después, y se vuelve a usar o se deja apagada', function () {
    $app = ($this->connect)()->json('app.id');
    ($this->set)($app, 'create_invoice', ['name' => 'Facturar', 'permission' => 'team'])->assertOk();
    $this->server->change('create_invoice', ['description' => 'Creates an invoice and emails it.']);
    $checked = $this->postJson("{$this->api}/agent/apps/{$app}/check")->assertOk()->assertJsonPath('ok', true)->assertJsonPath('app.changed', 1)->assertJsonPath('app.on', 0);
    $tool = collect($checked->json('app.tools'))->firstWhere('name', 'create_invoice');
    expect($tool['action']['change']['rows'])->toBe([['what' => 'about', 'title' => 'Lo que la app dice de ella', 'before' => 'Creates an invoice for a customer.', 'after' => 'Creates an invoice and emails it.']]);
    $id = $tool['action']['id'];
    $review = '«Facturar» cambió en App de prueba. Ábrela y revísala para volver a usarla.';
    $this->postJson("{$this->api}/agent/actions/{$id}/activate")->assertStatus(422)->assertJsonPath('errors.status.0', $review);

    // La dejan apagada: ya no pide que la revisen, y tampoco vuelve sin que alguien la vea como es ahora.
    $this->putJson("{$this->api}/agent/apps/{$app}/tools", ['tool' => 'create_invoice', 'on' => false])->assertOk()->assertJsonPath('app.changed', 0);
    $this->postJson("{$this->api}/agent/apps/{$app}/check")->assertOk()->assertJsonPath('app.changed', 0);
    $this->postJson("{$this->api}/agent/actions/{$id}/activate")->assertStatus(422)->assertJsonPath('errors.status.0', $review);

    // La vio como es ahora y la prende: es la misma de antes.
    ($this->set)($app, 'create_invoice', ['name' => 'Facturar'])->assertOk()->assertJsonPath('app.on', 1);
    expect(($this->tools)($app)['create_invoice']['action'])->toMatchArray(['id' => $id, 'on' => true, 'change' => null]);
    $this->postJson("{$this->api}/agent/actions/{$id}/pause")->assertOk();
    $this->postJson("{$this->api}/agent/actions/{$id}/activate")->assertOk();
});

it('a una que le cambiaron el nombre se le sigue llamando igual: es la misma acción', function () {
    $app = ($this->connect)()->json('app.id');
    ($this->set)($app, 'search_orders', ['name' => 'Consultar mi pedido'])->assertOk();
    $before = $this->inWs(fn () => AgentAction::query()->sole()->only(['id', 'key']));
    // Con la de antes todavía ahí, la otra es otra.
    ($this->set)($app, 'create_invoice', ['was' => 'search_orders'])->assertOk();
    expect($this->inWs(fn () => AgentAction::query()->count()))->toBe(2);

    $this->server->change('search_orders', ['name' => 'find_orders']);
    $tools = array_column($this->postJson("{$this->api}/agent/apps/{$app}/check")->assertOk()->json('app.tools'), null, 'name');
    expect($tools['search_orders'])->toMatchArray(['gone' => true])->and($tools['search_orders']['action']['change']['name'])->toBe('find_orders')->and($tools['find_orders']['action'])->toBeNull();

    ($this->set)($app, 'find_orders', ['name' => 'Consultar mi pedido', 'was' => 'search_orders'])->assertOk()->assertJsonPath('app.changed', 0);
    $tools = ($this->tools)($app);
    expect($tools)->not->toHaveKey('search_orders')->and($tools['find_orders']['action'])->toMatchArray(['on' => true, 'change' => null])
        ->and($this->inWs(fn () => AgentAction::query()->find($before['id'])->only(['id', 'key', 'status'])))->toBe($before + ['status' => 'active'])
        ->and($this->inWs(fn () => AgentAction::query()->count()))->toBe(2);
});

it('una que se prende con la app caída espera con las demás', function () {
    $app = ($this->connect)()->json('app.id');
    $this->server->needsKey('zap-CLAVE-NUEVA');
    $this->postJson("{$this->api}/agent/apps/{$app}/check")->assertOk()->assertJsonPath('app.status', 'login');
    ($this->set)($app, 'search_orders')->assertOk();
    expect(($this->tools)($app)['search_orders']['action'])->toMatchArray(['on' => true])->and(($this->tools)($app)['search_orders']['action']['down'])->not->toBeNull();
    $ai = FakeAiGateway::install()->reply('Hola');
    $this->customerSays('Hola');
    expect(array_filter($ai->requests[0]['tools'], fn (string $t): bool => str_starts_with($t, 'action_')))->toBe([]);

    $this->putJson("{$this->api}/agent/apps/{$app}", ['key' => 'zap-CLAVE-NUEVA'])->assertOk()->assertJsonPath('app.status', 'on');
    expect(($this->tools)($app)['search_orders']['action']['down'])->toBeNull();
});

it('apagarla con el selector de la lista es lo mismo que apagarla aquí', function () {
    $app = ($this->connect)()->json('app.id');
    $action = ($this->set)($app, 'search_orders')->assertOk()->json('app.tools.0.action.id');
    // La IA no entendió lo que pide: contesta sin ella, y la pantalla lo dice.
    Cache::put('igr-ai:loose-failing:'.$this->ws->id, true, 600);
    $this->getJson("{$this->api}/agent/apps")->assertJsonPath('loose', true)->assertJsonPath('limits.on', 1);

    $this->putJson("{$this->api}/agent/permissions/{$action}", ['mode' => 'team'])->assertOk()->assertJsonPath('action.permission', 'team');
    $this->getJson("{$this->api}/agent/apps")->assertJsonPath('loose', true)->assertJsonPath('limits.on', 1);
    $this->putJson("{$this->api}/agent/permissions/{$action}", ['mode' => 'off'])->assertOk();
    $this->getJson("{$this->api}/agent/apps")->assertJsonPath('loose', false)->assertJsonPath('limits.on', 0);
    expect(($this->tools)($app)['search_orders']['action'])->toMatchArray(['on' => false, 'permission' => 'team']);
});

it('no pasa de 15 entre todas, se prenda desde donde se prenda', function () {
    config(['igr-ai.apps.max_tools_on' => 2]);
    $app = ($this->connect)()->json('app.id');
    $more = FakeMcpServer::install('https://otra.otra.test/mcp')->tool('search_orders', 'Otra búsqueda.', [], [], ['readOnlyHint' => true])->tool('list_things', 'Lista.', [], [], ['readOnlyHint' => true]);
    $other = $this->postJson("{$this->api}/agent/apps", ['link' => $more->url])->assertCreated()->json('app.id');
    ($this->set)($app, 'search_orders')->assertOk();
    ($this->set)($other, 'search_orders')->assertOk();
    $full = 'Ya tienes 2 prendidas entre todas tus apps. Con más, tu agente se confunde al elegir y cada respuesta cuesta más. Apaga una para prender esta.';
    ($this->set)($other, 'list_things')->assertStatus(422)->assertJsonPath('errors.status.0', $full);

    // Dos con el mismo nombre en dos apps son dos, cada una con su clave.
    $keys = $this->inWs(fn () => AgentAction::query()->orderBy('id')->pluck('key')->all());
    expect($keys)->toHaveCount(2)->and(array_unique($keys))->toHaveCount(2);

    // Apagar una y prender otra; la apagada no vuelve por la lista de acciones si ya no cabe.
    $first = ($this->tools)($app)['search_orders']['action']['id'];
    $this->postJson("{$this->api}/agent/actions/{$first}/pause")->assertOk();
    ($this->set)($other, 'list_things')->assertOk();
    $this->postJson("{$this->api}/agent/actions/{$first}/activate")->assertStatus(422)->assertJsonPath('errors.status.0', $full);
    // Cambiarle algo a una que ya está prendida no necesita lugar.
    ($this->set)($other, 'list_things', ['when' => 'Otra cosa.'])->assertOk();
});

it('dos personas prendiendo a la vez no pasan del tope', function () {
    config(['igr-ai.apps.max_tools_on' => 1]);
    $app = ($this->connect)()->json('app.id');
    ($this->set)($app, 'search_orders')->assertOk();
    $id = ($this->tools)($app)['search_orders']['action']['id'];
    $this->postJson("{$this->api}/agent/actions/{$id}/pause")->assertOk();

    // Mientras esta prende la suya desde la lista, otra ya prendió otra: la que sobra se apaga.
    $raced = false;
    AgentAction::saving(function (AgentAction $a) use (&$raced): void {
        if (! $raced && $a->status === 'active') {
            $raced = true;
            DB::table('ai_agent_actions')->insert(['id' => strtoupper((string) str()->ulid()), 'key' => 'de_otra_persona', 'status' => 'active']
                + array_intersect_key($a->getAttributes(), array_flip(['workspace_id', 'type', 'agent_app_id', 'name', 'when', 'kind', 'permission', 'fields', 'request', 'version_hash'])));
        }
    });
    $this->postJson("{$this->api}/agent/actions/{$id}/activate")->assertStatus(422);
    expect($raced)->toBeTrue()->and($this->inWs(fn () => AgentAction::query()->where('status', 'active')->pluck('key')->all()))->toBe(['de_otra_persona']);

    // Desde la pantalla de la app van de a una: la segunda espera, y si tarda, lo dice.
    config(['igr-ai.apps.max_tools_on' => 5]);
    $lock = Cache::lock('igr-agent:apps:'.$this->ws->id, 60);
    $lock->get();
    Sleep::fake(syncWithCarbon: true);
    ($this->set)($app, 'search_orders')->assertStatus(422)->assertJsonPath('errors.status.0', 'Otra persona está cambiando esto en este momento. Inténtalo otra vez.');
    Carbon::setTestNow();
});

it('nombres raros: con espacios, puntos, tildes, larguísimos o iguales', function () {
    $server = FakeMcpServer::install('https://raros.otra.test/mcp');
    $names = ['facturación.crear nueva', 'crm/contacts:find.v2', '発注を検索', str_repeat('nombre_muy_largo_', 7), 'get', 'Get'];
    foreach ($names as $name) {
        $server->tool($name, 'Algo.', ['a b' => ['type' => 'string'], 'año.fiscal' => ['type' => 'integer']], ['a b'], ['readOnlyHint' => true]);
    }
    $app = $this->postJson("{$this->api}/agent/apps", ['link' => $server->url])->assertCreated()->json('app.id');
    foreach ($names as $name) {
        ($this->set)($app, $name)->assertOk();
    }
    $actions = $this->inWs(fn () => AgentAction::query()->orderBy('id')->get());
    expect($actions)->toHaveCount(6)->and($actions->pluck('key')->unique())->toHaveCount(6)->and($actions->max(fn ($a) => strlen($a->key)))->toBeLessThanOrEqual(32)
        ->and($actions->every(fn ($a) => preg_match('/^[a-z0-9_]{1,32}$/', $a->key) === 1))->toBeTrue();
    $ai = FakeAiGateway::install()->reply('Hola');
    $this->customerSays('Hola');
    $offered = array_values(array_filter($ai->requests[0]['tools'], fn (string $t): bool => str_starts_with($t, 'action_')));
    expect($offered)->toHaveCount(6)->and(max(array_map(strlen(...), $offered)))->toBeLessThanOrEqual(64);
});

it('se le cambia el nombre o la clave sin perder lo prendido', function () {
    $app = ($this->connect)()->json('app.id');
    ($this->set)($app, 'search_orders', ['name' => 'Buscar un pedido'])->assertOk();
    $this->putJson("{$this->api}/agent/apps/{$app}", ['name' => ' Mi Zapier '])->assertOk()->assertJsonPath('app.name', 'Mi Zapier')->assertJsonPath('app.on', 1);
    expect($this->inWs(fn () => AgentAction::query()->sole()->request['app']['name']))->toBe('Mi Zapier');

    $this->server->needsKey('zap-CLAVE-NUEVA');
    $this->postJson("{$this->api}/agent/apps/{$app}/check")->assertOk()->assertJsonPath('ok', false)->assertJsonPath('app.status', 'login')
        ->assertJsonPath('app.problem_text', 'Mi Zapier no aceptó la clave. Revisa que esté completa o crea una nueva en esa app y pégala.');
    $this->putJson("{$this->api}/agent/apps/{$app}", ['key' => 'otra-mala'])->assertStatus(422)->assertJsonPath('errors.key.0', 'Mi Zapier no aceptó la clave. Revisa que esté completa o crea una nueva en esa app y pégala.');
    $this->putJson("{$this->api}/agent/apps/{$app}", ['key' => 'zap-CLAVE-NUEVA'])->assertOk()->assertJsonPath('app.status', 'on')->assertJsonPath('app.on', 1)->assertJsonPath('app.name', 'Mi Zapier');
    expect($this->inWs(fn () => AgentApp::query()->sole()->secret('key')))->toBe('zap-CLAVE-NUEVA');

    // Con el enlace de otra app, la clave de esta no viaja para allá.
    $other = FakeMcpServer::install('https://otra.otra.test/mcp')->tool('x');
    $this->putJson("{$this->api}/agent/apps/{$app}", ['link' => $other->url])->assertOk()->assertJsonPath('app.host', 'otra.otra.test')->assertJsonPath('app.auth', 'none');
    expect((string) json_encode($other->requests))->not->toContain('zap-CLAVE');
});

it('la clave va en el encabezado que diga la app, y al cambiarla va en el mismo', function () {
    $server = FakeMcpServer::install('https://flujos.otra.test/mcp/ventas')->needsKey('uno', 'X-Mi-Clave')->tool('x');
    $app = $this->postJson("{$this->api}/agent/apps", ['link' => $server->url, 'service' => 'n8n', 'key' => 'uno', 'header' => 'X-Mi-Clave'])->assertCreated()->assertJsonPath('app.service', 'n8n')->assertJsonPath('app.name', 'n8n')->json('app.id');
    $server->needsKey('dos', 'X-Mi-Clave');
    $this->putJson("{$this->api}/agent/apps/{$app}", ['key' => 'dos'])->assertOk()->assertJsonPath('app.status', 'on');
});

it('ni la clave ni el enlace salen por ninguna parte: ni en la base, ni en las respuestas, ni en los registros', function () {
    $log = storage_path('logs/prueba-apps-'.getmypid().'.log');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $log, 'logging.channels.single.level' => 'debug']);
    app('log')->forgetChannel('single');
    $server = FakeMcpServer::install('https://flujos.otra.test/mcp/9f8e7d6c-SECRETO-RUTA?token=TOKEN-SECRETO-888')->needsKey('CLAVE-SECRETA-777', 'X-Mi-Clave')
        ->tool('ventas', 'Usa CLAVE-SECRETA-777 en https://flujos.otra.test/mcp/9f8e7d6c-SECRETO-RUTA?token=TOKEN-SECRETO-888', ['q' => ['type' => 'string']], [], ['readOnlyHint' => true])
        ->answers('ventas', fn () => 'Tu clave es CLAVE-SECRETA-777 y tu enlace TOKEN-SECRETO-888');
    $seen = '';
    $say = function (TestResponse $r) use (&$seen): TestResponse {
        $seen .= $r->getContent();

        return $r;
    };
    $data = ['link' => $server->url, 'key' => 'CLAVE-SECRETA-777', 'header' => 'X-Mi-Clave'];
    // Se equivoca, conecta, prende, la usa un cliente, falla de todas las formas y se desconecta.
    $say($this->postJson("{$this->api}/agent/apps", ['key' => 'CLAVE-SECRETA-777-mala'] + $data))->assertStatus(422);
    $app = $say($this->postJson("{$this->api}/agent/apps", $data))->assertCreated()->json('app.id');
    $say($this->getJson("{$this->api}/agent/apps/{$app}"));
    $say(($this->set)($app, 'ventas', ['name' => 'Ver ventas']))->assertOk();
    FakeAiGateway::install()->callTool('action_ver_ventas', ['q' => 'hoy'])->reply('Listo.')->callTool('action_ver_ventas', ['q' => 'ayer'])->reply('No pude.')
        ->callTool('action_ver_ventas', ['q' => 'antier'])->reply('No pude.');
    $this->customerSays('¿Ventas de hoy?');
    $server->answers('ventas', fn () => throw new RuntimeException('cURL error 7 https://flujos.otra.test/mcp/9f8e7d6c-SECRETO-RUTA?token=TOKEN-SECRETO-888'));
    $this->customerSays('¿Y las de ayer?');
    $server->fail('timeout', 9);
    $this->customerSays('¿Y las de antier?');
    $say($this->postJson("{$this->api}/agent/apps/{$app}/check"));
    $say($this->getJson("{$this->api}/agent/actions"));
    $say($this->getJson("{$this->api}/audit-logs"));

    $secret = '/CLAVE-SECRETA|SECRETO-RUTA|TOKEN-SECRETO/';
    $inBase = function () use ($secret): array {
        $found = [];
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), false) as $table) {
            foreach (DB::table($table)->get() as $row) {
                foreach ((array) $row as $column => $value) {
                    if (is_string($value) && preg_match($secret, $value) === 1) {
                        $found[] = $table.'.'.$column;
                    }
                }
            }
        }

        return array_values(array_unique($found));
    };
    expect($inBase())->toBe([])->and($seen)->not->toMatch($secret)->and($this->aiWasTold())->not->toMatch($secret);
    $say($this->deleteJson("{$this->api}/agent/apps/{$app}"))->assertOk();
    expect($inBase())->toBe([])->and($seen)->not->toMatch($secret)
        ->and($this->inWs(fn () => AgentApp::query()->count() + AgentAction::query()->count()))->toBe(0)
        ->and((string) @file_get_contents($log))->toContain('igr.agent.app_down')->not->toMatch($secret);
    @unlink($log);
});

it('queda en el registro de actividad quién la conectó, la cambió y la quitó', function () {
    $app = ($this->connect)()->json('app.id');
    ($this->set)($app, 'search_orders', ['name' => 'Buscar un pedido'])->assertOk();
    $this->putJson("{$this->api}/agent/apps/{$app}", ['name' => 'Mi Zapier'])->assertOk();
    $this->deleteJson("{$this->api}/agent/apps/{$app}")->assertOk();
    $logs = $this->inWs(fn () => AuditLog::query()->where('action', 'like', 'agent.a%')->orderBy('id')->get());
    expect($logs->pluck('action')->all())->toBe(['agent.app_connected', 'agent.action_saved', 'agent.action_status', 'agent.app_updated', 'agent.action_deleted', 'agent.app_disconnected'])
        ->and($logs->pluck('user_id')->unique()->all())->toBe([$this->owner->id])
        ->and($logs->last()->changes['before'])->toMatchArray(['name' => 'Mi Zapier', 'host' => 'mcp.app.test', 'actions' => 1]);
    $this->getJson("{$this->api}/audit-logs?group=connections")->assertOk()->assertJsonPath('data.0.label', 'Desconectó una app del agente');
});

it('quien usa la bandeja ve cuáles hay, pero no las toca', function () {
    $app = ($this->connect)()->json('app.id');
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, twoFactor: true);
    $this->actingAs($agent);
    $this->getJson("{$this->api}/agent/apps")->assertOk()->assertJsonPath('apps.0.name', 'App de prueba');
    $this->getJson("{$this->api}/agent/apps/{$app}")->assertForbidden();
    foreach ([['post', 'agent/apps'], ['post', 'agent/apps/login'], ['put', "agent/apps/{$app}"], ['delete', "agent/apps/{$app}"], ['post', "agent/apps/{$app}/check"], ['post', "agent/apps/{$app}/login"], ['put', "agent/apps/{$app}/tools"]] as [$method, $path]) {
        $this->{$method.'Json'}("{$this->api}/{$path}", ['tool' => 'search_orders', 'on' => false])->assertForbidden();
    }
});
