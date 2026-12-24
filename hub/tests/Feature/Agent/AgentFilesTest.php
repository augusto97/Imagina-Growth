<?php

use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Actions\SendTurnFiles;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Tools\SendFileTools;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\SendableFiles;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * El agente manda archivos de su biblioteca (0.87.0, docs/diseno/agente-pregunta-equipo.md §4): solo los que el negocio marcó,
 * después de la respuesta, con su nombre, una sola vez aunque el trabajo se repita, y en el chat se ve que los mandó la IA.
 */
beforeEach(function () {
    Storage::fake('local');
    URL::forceScheme('https'); // los proveedores solo bajan archivos de una dirección https
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->graph = [];
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $body = json_decode($r->body(), true);
        if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages') && isset($body['type'])) {
            $this->graph[] = $body;
        }

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
    }]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    fileAgent($this, 'auto');
    $this->list = fileInLibrary($this, 'Lista de precios 2027', ['sendable' => true, 'send_when' => 'cuando pidan la lista de precios']);
});

function fileAgent($test, string $mode, array $more = []): void
{
    ($test->in)(fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $test->ws->id], $more + ['enabled' => true, 'default_mode' => $mode, 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
}

/** Un archivo ya guardado en la biblioteca (`tests/Feature/Agent/AgentFilesLibraryTest.php` prueba cómo se sube). */
function fileInLibrary($test, string $title, array $more = [], ?string $workspaceId = null, string $extension = 'pdf'): KnowledgeSource
{
    $workspaceId ??= $test->ws->id;
    $path = "knowledge/{$workspaceId}/".strtolower((string) Str::ulid()).'.'.$extension;
    Storage::disk('local')->put($path, 'contenido de '.$title);

    return KnowledgeSource::withoutWorkspaceScope()->create($more + ['workspace_id' => $workspaceId, 'kind' => 'file', 'title' => $title, 'file_name' => 'v3_final.'.$extension,
        'file_path' => $path, 'bytes' => 4096, 'status' => 'ready']);
}

function fileInbound($test, string $id, string $text): Conversation
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['id' => $id, 'type' => 'text', 'text' => ['body' => $text], 'from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()]],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body)->assertOk();

    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->latest('created_at')->firstOrFail());
}

/** @return list<Message> */
function fileSent($test, Conversation $c): array
{
    return ($test->in)(fn () => Message::query()->where('conversation_id', $c->id)->where('direction', 'out')->orderBy('id')->get()->all());
}

function fileTurn($test, Conversation $c): AgentTurn
{
    return ($test->in)(fn () => AgentTurn::query()->where('conversation_id', $c->id)->latest('id')->firstOrFail());
}

/** Lo que devolvió `send_file` la última vez que el modelo la usó en el turno. */
function fileAnswer(AgentTurn $turn): array
{
    $calls = array_values(array_filter((array) $turn->tool_calls, fn (array $c) => $c['name'] === SendFileTools::NAME));

    return (array) json_decode((string) ($calls[count($calls) - 1]['output'] ?? '[]'), true);
}

it('el archivo marcado sale después de la respuesta, con su nombre, y el chat muestra que lo mandó la IA', function () {
    $ai = FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId(), 'again' => null])->reply('¡Claro! Aquí te va la lista de precios.');
    $c = fileInbound($this, 'wamid.F1', '¿Me mandas la lista de precios?');

    // Lo que ve el modelo: el nombre y cuándo mandarlo, y la regla que solo va si hay archivos.
    $request = $ai->requests[0]['request'];
    expect($ai->requests[0]['tools'])->toContain('send_file')->and($request->system)->toContain('send_file');

    // Primero el texto y después el documento, con el nombre que lee el cliente.
    expect($this->graph)->toHaveCount(2)
        ->and($this->graph[0]['text']['body'])->toBe('¡Claro! Aquí te va la lista de precios.')
        ->and($this->graph[1]['type'])->toBe('document')
        ->and($this->graph[1]['document']['filename'])->toBe('Lista de precios 2027.pdf')
        ->and($this->graph[1]['document'])->not->toHaveKey('caption')
        ->and((string) parse_url($this->graph[1]['document']['link'], PHP_URL_PATH))->toEndWith('/Lista-de-precios-2027.pdf');
    // WhatsApp lo baja de ese enlace: es el archivo de verdad.
    app('auth')->forgetGuards();
    expect($this->get($this->graph[1]['document']['link'])->assertOk()->streamedContent())->toBe('contenido de Lista de precios 2027');

    $turn = fileTurn($this, $c);
    [$text, $file] = fileSent($this, $c);
    expect($turn->status)->toBe('replied')->and($turn->reply_message_id)->toBe($text->id)
        ->and($turn->validation['files'])->toBe([['source' => $this->list->publicId(), 'name' => 'Lista de precios 2027.pdf', 'status' => 'sent']]);

    $shown = collect($this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk()->json('messages'))->firstWhere('id', $file->publicId());
    expect($shown['author']['kind'])->toBe('ai')
        ->and($shown['attachments'])->toHaveCount(1)
        ->and($shown['attachments'][0])->toMatchArray(['kind' => 'document', 'name' => 'Lista de precios 2027.pdf', 'mime' => 'application/pdf', 'ready' => true])
        ->and($c->fresh()->awaiting_since)->toBeNull();
});

it('sale una sola vez aunque el trabajo se repita', function () {
    FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId()])->reply('Aquí te va.');
    $c = fileInbound($this, 'wamid.F2', 'La lista de precios, por favor');
    $inbound = ($this->in)(fn () => Message::query()->where('provider_message_id', 'wamid.F2')->firstOrFail());
    expect($this->graph)->toHaveCount(2);

    // El trabajo se repite entero.
    ($this->in)(fn () => (new RunConversationAgent($this->ws->id, $c->id, $inbound->id))->handle(app(ConversationAgent::class)));
    // Y aunque el turno creyera que le falta: la clave es del mensaje del cliente y del archivo.
    $turn = fileTurn($this, $c);
    $turn->forceFill(['validation' => ['files' => [['source' => $this->list->publicId(), 'name' => 'Lista de precios 2027.pdf', 'status' => 'pending']]]])->save();
    ($this->in)(fn () => app(SendTurnFiles::class)->handle($turn, $c->fresh()));

    expect($this->graph)->toHaveCount(2)->and(fileSent($this, $c))->toHaveCount(2)
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'message')->where('actor', 'ai')->count()))->toBe(2);
});

it('sin archivos marcados, o con la habilidad apagada, el agente ni sabe que puede mandar archivos', function () {
    $this->list->forceFill(['sendable' => false])->save();
    $ai = FakeAiGateway::install()->reply('Hoy no la tengo a la mano.');
    fileInbound($this, 'wamid.F3', '¿Me mandas la lista?');
    expect($ai->requests[0]['tools'])->not->toContain('send_file')->and($ai->requests[0]['request']->system)->not->toContain('send_file');

    $this->list->forceFill(['sendable' => true])->save();
    fileAgent($this, 'auto', ['skills' => ['files' => false]]);
    $ai = FakeAiGateway::install()->reply('Hoy no la tengo a la mano.');
    fileInbound($this, 'wamid.F4', '¿Me mandas la lista ahora?');
    expect($ai->requests[0]['tools'])->not->toContain('send_file');
});

it('un archivo sin marcar, borrado o de otro negocio no sale ni aunque el modelo pida su id', function (Closure $source) {
    $id = $source($this);
    FakeAiGateway::install()->callTool('send_file', ['file' => $id])->reply('Te cuento los precios por aquí.');
    $c = fileInbound($this, 'wamid.F5', 'Mándame el archivo de costos');

    expect(fileAnswer(fileTurn($this, $c)))->toMatchArray(['ok' => false])
        ->and($this->graph)->toHaveCount(1)->and(fileSent($this, $c))->toHaveCount(1)
        ->and(fileTurn($this, $c)->validation)->not->toHaveKey('files');
})->with([
    'sin marcar' => [fn ($test) => fileInLibrary($test, 'Costos internos')->publicId()],
    'borrado' => [function ($test) {
        $source = fileInLibrary($test, 'Costos internos', ['sendable' => true]);
        $source->delete();

        return $source->publicId();
    }],
    'de otro negocio, marcado allá' => [fn ($test) => fileInLibrary($test, 'Costos internos', ['sendable' => true], $test->workspaceFor($test->userWith2fa())->id)->publicId()],
    'inventado' => [fn () => '../../.env'],
]);

it('quitar la marca o borrarlo se nota de una vez, aunque el agente ya lo hubiera elegido', function (Closure $change) {
    $menu = fileInLibrary($this, 'Menú de almuerzos', ['sendable' => true]);
    FakeAiGateway::install()
        ->callTool('send_file', ['file' => $this->list->publicId()])
        ->callTool('send_file', ['file' => $menu->publicId()])
        ->during(fn () => $change($this->list))
        ->reply('Aquí te van.');
    $c = fileInbound($this, 'wamid.F6', 'La lista de precios y el menú');

    // El que quitaron no sale; el otro sí.
    expect($this->graph)->toHaveCount(2)->and($this->graph[1]['document']['filename'])->toBe('Menú de almuerzos.pdf')
        ->and(array_column(fileTurn($this, $c)->validation['files'], 'status', 'name'))->toBe(['Lista de precios 2027.pdf' => 'skipped', 'Menú de almuerzos.pdf' => 'sent']);
})->with([
    'la marca' => [fn (KnowledgeSource $s) => $s->forceFill(['sendable' => false])->save()],
    'el archivo' => [fn (KnowledgeSource $s) => $s->delete()],
]);

it('si lo reemplazan mientras tanto, sale el último', function () {
    FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId()])->during(function () {
        Storage::disk('local')->put('knowledge/nuevo.pdf', 'precios de diciembre');
        $this->list->forceFill(['file_path' => 'knowledge/nuevo.pdf'])->save();
    })->reply('Aquí te va.');
    fileInbound($this, 'wamid.F7', '¿La lista?');

    app('auth')->forgetGuards();
    expect($this->get($this->graph[1]['document']['link'])->assertOk()->streamedContent())->toBe('precios de diciembre');
});

it('hasta dos por respuesta', function () {
    [$menu, $map] = [fileInLibrary($this, 'Menú', ['sendable' => true]), fileInLibrary($this, 'Cómo llegar', ['sendable' => true])];
    FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId()])->callTool('send_file', ['file' => $menu->publicId()])
        ->callTool('send_file', ['file' => $this->list->publicId()]) // pedir el mismo otra vez no cuenta doble
        ->callTool('send_file', ['file' => $map->publicId()])->reply('Aquí te van la lista y el menú.');
    $c = fileInbound($this, 'wamid.F8', 'Mándame todo');

    expect(fileAnswer(fileTurn($this, $c)))->toMatchArray(['ok' => false])
        ->and(array_map(fn (array $m) => $m['document']['filename'] ?? null, $this->graph))->toBe([null, 'Lista de precios 2027.pdf', 'Menú.pdf']);
});

it('el mismo no se repite en 24 horas, salvo que lo pidan otra vez o lo hayan cambiado', function () {
    $ask = function (string $id, array $input = []) {
        $this->travel(2)->minutes();
        $ai = FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId()] + $input)->reply('Listo.');
        $c = fileInbound($this, $id, 'La lista de precios');

        return [fileAnswer(fileTurn($this, $c)), collect($this->graph)->where('type', 'document')->count(), $ai];
    };
    [$first, $sent] = $ask('wamid.G1');
    expect($first)->toMatchArray(['ok' => true, 'file' => 'Lista de precios 2027.pdf'])->and($sent)->toBe(1);

    // El modelo sabe que ya lo tiene y, si insiste, no sale dos veces.
    [$again, $sent, $ai] = $ask('wamid.G2');
    $messages = $ai->requests[0]['request']->messages;
    expect($again)->toMatchArray(['ok' => false, 'already_sent' => true])->and($sent)->toBe(1)
        ->and(json_encode($messages[count($messages) - 1], JSON_UNESCAPED_UNICODE))->toContain('Lista de precios 2027.pdf');

    // «No me llegó, mándamela otra vez.»
    [$asked, $sent] = $ask('wamid.G3', ['again' => true]);
    expect($asked)->toMatchArray(['ok' => true])->and($sent)->toBe(2);

    // La reemplazaron: la nueva no la tiene.
    Storage::disk('local')->put('knowledge/diciembre.pdf', 'precios de diciembre');
    $this->list->forceFill(['file_path' => 'knowledge/diciembre.pdf'])->save();
    [$new, $sent] = $ask('wamid.G4');
    expect($new)->toMatchArray(['ok' => true])->and($sent)->toBe(3);

    // Al otro día se puede mandar de nuevo.
    $this->travel(25)->hours();
    [$tomorrow, $sent] = $ask('wamid.G5');
    expect($tomorrow)->toMatchArray(['ok' => true])->and($sent)->toBe(4);
});

it('una foto llega como foto, con su nombre de pie', function () {
    $photo = fileInLibrary($this, 'Carta de postres', ['sendable' => true, 'body' => 'Postres: cheesecake y brownie.'], null, 'jpg');
    FakeAiGateway::install()->callTool('send_file', ['file' => $photo->publicId()])->reply('Mira la carta.');
    $c = fileInbound($this, 'wamid.F9', '¿Qué postres hay?');

    expect($this->graph[1]['type'])->toBe('image')->and($this->graph[1]['image']['caption'])->toBe('Carta de postres')
        // Lo que trae es lo que el agente sabe de ella.
        ->and(fileAnswer(fileTurn($this, $c)))->toMatchArray(['file' => 'Carta de postres.jpg', 'about' => 'Postres: cheesecake y brownie.']);
    // Los resúmenes leen que la mandó, no una frase suelta con su nombre.
    expect(SharedContent::describe((array) fileSent($this, $c)[1]->payload))->toBe('[El negocio envió el archivo «Carta de postres.jpg»]');
});

it('la lista de chats dice qué archivo salió y quién lo mandó', function () {
    FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId()])->reply('Aquí va.');
    $c = fileInbound($this, 'wamid.V1', 'La lista');

    $row = collect($this->actingAs($this->owner)->getJson("{$this->api}/conversations?status=open")->assertOk()->json('data'))->firstWhere('id', $c->publicId());
    expect($row['preview'])->toMatchArray(['direction' => 'out', 'type' => 'document', 'file' => 'Lista de precios 2027.pdf', 'by' => 'ai']);
});

it('en un seguimiento no se ofrecen archivos: nadie los pidió', function () {
    $run = new AgentRun($this->ws, ($this->in)(fn () => AgentSettings::current($this->ws->id)), null, null, null, true);
    $names = fn () => array_map(fn (AiTool $t) => $t->name, ($this->in)(fn () => app(SendFileTools::class)->for($run)));

    expect($names())->toBe([]);
    $run->sendsFiles = true;
    expect($names())->toBe(['send_file']);
});

it('reconoce cuándo dice que manda un archivo', function (string $reply, bool $claims) {
    $run = new AgentRun($this->ws, new AgentSettings, null, null, null);
    $run->sendableFiles = SendableFiles::all($this->ws->id);

    expect(SendFileTools::claims($run, $reply))->toBe($claims);
})->with([
    ['¡Claro! Te envío la lista de precios.', true],
    ['Aquí te va la lista de precios 2027. ¿Algo más?', true],
    ['Te adjunto el PDF para que lo revises con calma.', true],
    ['Con gusto. Te la mando ya mismo, es la lista completa.', true],
    // Lo ofrece, lo pregunta, lo hará una persona o da los datos ahí mismo.
    ['¿Quieres que te envíe la lista de precios?', false],
    ['Si te sirve, te envío la lista de precios.', false],
    ['Alguien del equipo te manda la lista de precios.', false],
    ['Te comparto los precios: corte 25 mil y tinte 80 mil.', false],
    ["Te comparto la lista de precios de hoy.\n- Corte: $25.000\n- Tinte: $80.000", false],
    ['Te mando un abrazo.', false],
    ['Te comparto el enlace de la lista: https://tienda.co/lista', false],
    ['La lista de precios la actualizamos cada mes.', false],
]);

it('un canal que no recibe archivos comparte un enlace que abre ese archivo y nada más', function () {
    $c = fileInbound($this, 'wamid.L0', 'Hola');
    ($this->in)(function () use ($c) {
        $zender = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'zender', 'display_name' => 'Zender',
            'status' => 'active', 'is_default' => false, 'external_id' => 'z-1', 'config' => ['url' => 'https://zender.test', 'secret' => 'z', 'account' => '1']]);
        $c->forceFill(['channel_account_id' => $zender->id, 'ai_mode' => 'auto'])->save();
    });
    Http::fake(['zender.test/*' => Http::response(['status' => 200, 'message' => 'ok', 'data' => ['messageId' => 1]])]);
    $inbound = ($this->in)(fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $c->contact_id, 'channel_account_id' => $c->fresh()->channel_account_id, 'channel' => 'whatsapp',
        'provider' => 'zender', 'provider_message_id' => 'z-in-1', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
        'payload' => ['type' => 'text', 'text' => '¿Me pasas la lista de precios?'], 'conversation_id' => $c->id]));
    FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId()])->reply('Aquí te va la lista de precios.');
    ($this->in)(fn () => app(ConversationAgent::class)->onInbound($c->fresh(), $inbound));

    $sent = fileSent($this, $c);
    $text = (string) $sent[count($sent) - 1]->payload['text'];
    expect($text)->toStartWith('Lista de precios 2027: https://go.test/c/')->and($sent[count($sent) - 1]->payload)->not->toHaveKey('media');

    // Como lo abre el cliente: el enlace corto lo lleva al archivo, sin sesión.
    app('auth')->forgetGuards();
    preg_match('#https://go\.test(/c/\S+)#', $text, $link);
    $target = $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14)')->get($link[1])->assertRedirect()->headers->get('Location');
    expect($this->get($target)->assertOk()->streamedContent())->toBe('contenido de Lista de precios 2027');
    // Cambiar la dirección para llegar a otro no abre nada, y al quitarle la marca este tampoco.
    $secret = fileInLibrary($this, 'Costos internos');
    $this->get(str_replace($this->list->publicId(), $secret->publicId(), $target))->assertForbidden();
    $this->list->forceFill(['sendable' => false])->save();
    $this->get($target)->assertNotFound();
});

it('si pasa el chat a una persona, el archivo sale con la despedida', function () {
    FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId()])
        ->callTool('handoff_to_human', ['reason' => 'asked_for_person', 'summary' => 'Quiere hablar con alguien.'])
        ->reply('Te paso con una persona del equipo. Mientras tanto, aquí te va la lista de precios.');
    $c = fileInbound($this, 'wamid.H1', 'Mándame la lista y pásame con alguien');

    expect(array_column($this->graph, 'type'))->toBe(['text', 'document'])->and($c->fresh()->ai_hold)->toBe('handoff')
        ->and(fileTurn($this, $c)->validation['files'][0]['status'])->toBe('sent');
});

it('si el modelo manda el archivo y no escribe nada, sale con una frase y no pasa el chat', function () {
    FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId()])->reply('');
    $c = fileInbound($this, 'wamid.H2', 'La lista');

    expect($this->graph)->toHaveCount(2)->and($this->graph[0]['text']['body'])->toContain('Lista de precios 2027')
        ->and(fileTurn($this, $c)->status)->toBe('replied')->and($c->fresh()->ai_hold)->toBeNull();
});

it('decir que manda un archivo sin mandarlo se corrige antes de que salga', function () {
    $ai = FakeAiGateway::install()->reply('¡Claro! Te envío la lista de precios.')
        ->callTool('send_file', ['file' => $this->list->publicId()])->reply('¡Claro! Aquí te va la lista de precios.');
    fileInbound($this, 'wamid.H3', '¿Me mandas la lista de precios?');

    expect(array_filter($ai->requests, fn (array $r) => $r['request']->feature === 'sales_agent'))->toHaveCount(2)
        ->and(array_column($this->graph, 'type'))->toBe(['text', 'document'])->and($this->graph[0]['text']['body'])->toContain('Aquí te va');
});

it('si el proceso se cayó después del texto, el archivo que faltaba sale y no se repite nada', function () {
    fileAgent($this, 'off');
    $c = fileInbound($this, 'wamid.I1', 'La lista de precios');
    $menu = fileInLibrary($this, 'Menú', ['sendable' => true]);
    ($this->in)(function () use ($c, $menu) {
        $c->forceFill(['ai_mode' => 'auto'])->save();
        fileAgent($this, 'auto');
        $inbound = Message::query()->where('provider_message_id', 'wamid.I1')->firstOrFail();
        // Como lo deja un proceso que muere: el turno con lo que iba a mandar y el texto ya afuera.
        $turn = AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $c->id, 'inbound_message_id' => $inbound->id, 'mode' => 'auto', 'status' => 'failed',
            'validation' => ['files' => [
                ['source' => $this->list->publicId(), 'name' => 'Lista de precios 2027.pdf', 'status' => 'pending'], ['source' => $menu->publicId(), 'name' => 'Menú.pdf', 'status' => 'pending'],
            ]]]);
        Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $c->contact_id, 'channel_account_id' => $c->channel_account_id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'source_id' => $c->id, 'status' => 'sent', 'payload' => ['text' => 'Aquí te van.'], 'idempotency_key' => 'agent:'.$turn->id]);
        $ai = FakeAiGateway::install();
        (new RunConversationAgent($this->ws->id, $c->id, $inbound->id))->handle(app(ConversationAgent::class));
        (new RunConversationAgent($this->ws->id, $c->id, $inbound->id))->handle(app(ConversationAgent::class));
        expect($ai->requests)->toBe([]);
    });

    expect(array_map(fn (array $m) => $m['document']['filename'] ?? null, $this->graph))->toBe(['Lista de precios 2027.pdf', 'Menú.pdf'])
        ->and(fileTurn($this, $c)->status)->toBe('replied');
});

it('con un revisor, los archivos esperan con la respuesta y salen al aprobarla', function () {
    fileAgent($this, 'auto', ['review' => ['enabled' => true, 'topics' => ['complaint' => true, 'refund' => true, 'legal' => true, 'health' => true], 'custom' => [], 'timeout_minutes' => 30, 'on_timeout' => 'handoff', 'hold_message' => false]]);
    FakeAiGateway::install()->callTool('request_review', ['topic' => 'refund', 'why' => 'Pide su dinero.'])
        ->callTool('send_file', ['file' => $this->list->publicId()])->reply('Aquí te va la política de devoluciones.');
    $c = fileInbound($this, 'wamid.R1', 'Quiero la devolución de mi dinero');
    expect($this->graph)->toBe([])->and(fileTurn($this, $c)->approval_status)->toBe('pending');

    // Quien aprueba ve qué archivo va a salir.
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk()->json();
    expect(data_get($detail, 'ai_review.files') ?? data_get($detail, 'data.ai_review.files') ?? data_get($detail, 'conversation.ai_review.files'))->toBe([['id' => $this->list->publicId(), 'name' => 'Lista de precios 2027.pdf']]);

    $this->postJson("{$this->api}/conversations/{$c->publicId()}/ai-review/approve")->assertOk();
    expect(array_column($this->graph, 'type'))->toBe(['text', 'document'])->and(fileTurn($this, $c)->validation['files'][0]['status'])->toBe('sent');
});

it('en una sugerencia no sale nada: la persona ve el archivo y lo manda ella', function () {
    fileAgent($this, 'assist');
    FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId()])->reply('Aquí te va la lista de precios.');
    $c = fileInbound($this, 'wamid.S1', '¿Me mandas la lista?');
    if (($this->in)(fn () => AgentTurn::query()->count()) === 0) {
        ($this->in)(fn () => app(SalesAgent::class)->suggest($c->fresh()));
    }

    expect($this->graph)->toBe([])->and(fileTurn($this, $c)->status)->toBe('suggested');
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk()->json();
    expect(data_get($detail, 'ai_suggestion.files') ?? data_get($detail, 'data.ai_suggestion.files') ?? data_get($detail, 'conversation.ai_suggestion.files'))->toBe([['id' => $this->list->publicId(), 'name' => 'Lista de precios 2027.pdf']]);
});

it('en «Pruébalo» dice qué mandaría y no manda nada', function () {
    FakeAiGateway::install()->callTool('send_file', ['file' => $this->list->publicId()])->reply('Aquí te va la lista de precios.');
    $answer = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => '¿Me mandas la lista?']], 'config' => 'published'])->assertOk()->json();

    expect($answer['files'])->toBe([['id' => $this->list->publicId(), 'name' => 'Lista de precios 2027.pdf']])
        ->and($answer['validation']['files'])->toBe([['source' => $this->list->publicId(), 'name' => 'Lista de precios 2027.pdf', 'status' => 'pending']])
        ->and($this->graph)->toBe([])->and(($this->in)(fn () => Message::query()->where('direction', 'out')->count()))->toBe(0);
});
