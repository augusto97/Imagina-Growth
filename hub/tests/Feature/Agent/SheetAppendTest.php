<?php

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSheetRow;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Testing\FakeSheets;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * El agente anota en una hoja del negocio (0.90.0, docs/diseno/conexiones-abiertas.md §2.4): pide los datos, el cliente confirma y queda una
 * fila con lo que dijo y lo que pone la app. Una sola vez, aunque lo repita o Google no conteste.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class, RememberConversation::class, LearnFromTeam::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->graph = [];
    Http::fake(['graph.test/*' => function (HttpRequest $request) {
        $this->graph[] = json_decode($request->body(), true);

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
    }]);
    $this->sheets = FakeSheets::install()->connect($this->ws->id);
    $this->file = $this->sheets->file('Pedidos', ['Hoja 1' => [['PEDIDOS 2026', '', '', '', ''], ['Fecha', 'Cliente', 'Celular', 'Producto', 'Cantidad', 'Estado'], ['01/12/2026', 'Luis', '3001112233', 'Arena', '3', 'Entregado']]]);
    $this->travelTo('2026-12-24 15:30:00');
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

function sapAction($test, array $overrides = [], array $sheet = []): AgentAction
{
    return ($test->in)(function () use ($test, $overrides, $sheet): AgentAction {
        $field = fn (string $key, string $label, string $type): array => ['key' => $key, 'label' => $label, 'type' => $type, 'required' => true, 'description' => null, 'options' => [], 'from_customer' => false];
        $action = AgentAction::query()->create($overrides + ['workspace_id' => $test->ws->id, 'key' => 'pedido', 'type' => 'sheet_append', 'name' => 'Anotar un pedido', 'kind' => 'write',
            'when' => 'Cuando la persona quiera pedir algo.', 'fields' => [$field('producto', 'Producto', 'string'), $field('cantidad', 'Cantidad', 'integer')], 'request' => [],
            'done_template' => 'Listo, quedó anotado. Tu código es {{respuesta.Código}}.', 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0]);
        SheetLink::query()->create($sheet + ['workspace_id' => $test->ws->id, 'use' => 'append', 'subject' => 'action', 'subject_id' => $action->id, 'file_id' => $test->file, 'file_name' => 'Pedidos',
            'tab_id' => 0, 'tab_name' => 'Hoja 1', 'options' => ['header_row' => 1, 'code' => 'Código de registro'], 'columns' => array_map(fn (array $c): array => ['title' => $c[0], 'n' => 1, 'of' => 1, 'source' => $c[1]], [
                ['Fecha', 'date'], ['Cliente', 'name'], ['Celular', 'phone'], ['Producto', 'field:producto'], ['Cantidad', 'field:cantidad'],
            ])]);

        return $action;
    });
}

/** @param array<string, mixed> $message */
function sapWebhook($test, array $message, string $from = '573001234567'): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp()] + $message],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret')], $body)->assertOk();
}

function sapSays($test, string $text, string $from = '573001234567'): void
{
    sapWebhook($test, ['type' => 'text', 'text' => ['body' => $text]], $from);
}

/** El cliente toca «Sí, confirmar» de la última espera. */
function sapConfirms($test, string $from = '573001234567'): void
{
    $run = ($test->in)(fn () => AgentActionRun::query()->where('status', 'awaiting_confirmation')->orderByDesc('id')->first());
    sapWebhook($test, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => ActionConfirmationIds::yes($run->id), 'title' => 'Sí, confirmar']]], $from);
}

function sapLast($test): string
{
    $out = end($test->graph) ?: [];

    return (string) ($out['text']['body'] ?? $out['interactive']['body']['text'] ?? '');
}

/** Las filas escritas por la app: las que llevan código. */
function sapRows($test, string|int $tab = 0): array
{
    $rows = $test->sheets->read($test->file, $tab);
    $header = collect($rows)->first(fn (array $r): bool => in_array('Código de registro', $r, true)) ?? [];
    $at = array_search('Código de registro', $header, true);

    return $at === false ? [] : array_values(array_filter($rows, fn (array $r): bool => ($r[$at] ?? '') !== '' && $r !== $header));
}

/** Directo, sin chat: como lo hace la app cuando el cliente ya confirmó. */
function sapRun($test, AgentAction $action, array $values): ActionOutcome
{
    return ($test->in)(function () use ($test, $action, $values): ActionOutcome {
        $chat = Conversation::query()->first();

        return app(ActionRunners::class)->for($action)->run(ActionCall::for($action->fresh(), $values, $test->contact, $chat, strtoupper((string) Str::ulid())));
    });
}

it('pide los datos, el cliente confirma y queda la fila con lo que puso la app', function () {
    sapAction($this);
    FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'Cemento gris', 'cantidad' => 2, 'otro_igual' => false])->reply('Voy a anotar tu pedido. ¿Lo confirmas?');
    sapSays($this, 'Quiero 2 cementos grises');

    // Antes de confirmar no se escribe nada.
    expect($this->sheets->written)->toBe([])->and(sapLast($this))->toContain('Voy a anotar');
    expect(($this->in)(fn () => AgentActionRun::query()->sole()->input))->toBe(['producto' => 'Cemento gris', 'cantidad' => 2]);
    sapConfirms($this);

    $code = ($this->in)(fn () => AgentSheetRow::query()->sole()->code);
    expect($code)->toMatch('/^[0-9A-Z]{4}-[0-9A-Z]{4}$/')->and(sapLast($this))->toBe("Listo, quedó anotado. Tu código es $code.")
        // La fecha en la hora del negocio, el nombre y el teléfono de la persona; «Estado» es del negocio y no se toca. El código va al final.
        ->and($this->sheets->read($this->file)[3])->toBe(['24/12/2026 10:30', 'Ana', '+573001234567', 'Cemento gris', '2', '', $code])
        ->and($this->sheets->read($this->file)[1])->toBe(['Fecha', 'Cliente', 'Celular', 'Producto', 'Cantidad', 'Estado', 'Código de registro'])
        ->and(($this->in)(fn () => AgentSheetRow::query()->sole()->status))->toBe('written');
});

it('el resumen que confirma el cliente trae lo que va a quedar, sin nada técnico', function () {
    sapAction($this);
    FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'Cemento gris', 'cantidad' => 2, 'otro_igual' => false])->reply('Listo.');
    sapSays($this, 'Quiero 2 cementos grises');
    $call = ($this->in)(fn () => AgentTurn::query()->sole()->tool_calls)[0];

    expect(json_decode($call['output'], true)['summary'])->toBe("Voy a anotar esto:\n• Producto: Cemento gris\n• Cantidad: 2\n\n¿Está bien?");
});

it('lo mismo de la misma persona no se anota dos veces, y ni siquiera se le pregunta otra vez', function () {
    sapAction($this);
    FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'Cemento gris', 'cantidad' => 2, 'otro_igual' => false])->reply('¿Lo confirmas?');
    sapSays($this, 'Quiero 2 cementos grises');
    sapConfirms($this);
    $code = ($this->in)(fn () => AgentSheetRow::query()->sole()->code);

    // Escrito de otra forma es lo mismo.
    $this->travel(2)->hours();
    FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'cementos  GRISES', 'cantidad' => 2, 'otro_igual' => false])->reply("Eso ya quedó anotado con el código $code.");
    sapSays($this, '¿me anotas 2 cementos grises?');
    $told = json_decode(($this->in)(fn () => AgentTurn::query()->orderByDesc('id')->first()->tool_calls)[0]['output'], true);
    expect(sapRows($this))->toHaveCount(1)->and(sapLast($this))->toBe("Eso ya quedó anotado con el código $code.")
        ->and($told)->toMatchArray(['ok' => true, 'already_done' => true, 'values' => ['Código' => $code]])->and($told['note'])->toContain('hace 2 horas')->toContain('otro_igual')
        ->and(($this->in)(fn () => AgentActionRun::query()->where('status', 'awaiting_confirmation')->count()))->toBe(0);

    // Dos pedidos distintos sí son dos.
    FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'Arena', 'cantidad' => 1, 'otro_igual' => false])->reply('¿Lo confirmas?');
    sapSays($this, 'y una arena');
    sapConfirms($this);
    // Y otro igual, cuando dice que quiere otro.
    FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'Cemento gris', 'cantidad' => 2, 'otro_igual' => true])->reply('¿Lo confirmas?');
    sapSays($this, 'y otros 2 cementos grises además de los de ahora');
    expect(($this->in)(fn () => AgentActionRun::query()->orderByDesc('id')->first()->input))->toBe(['producto' => 'Cemento gris', 'cantidad' => 2, 'otro_igual' => true]);
    sapConfirms($this);
    expect(array_column(sapRows($this), 3))->toBe(['Cemento gris', 'Arena', 'Cemento gris'])->and(count(array_unique(array_column(sapRows($this), 6))))->toBe(3);
});

it('si la autoriza el equipo, ve los datos y que pide otro igual al que ya estaba; se anota como la dejó', function () {
    sapAction($this);
    FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'Arena', 'cantidad' => 2, 'otro_igual' => false])->reply('¿Lo confirmas?');
    sapSays($this, 'Quiero 2 arenas');
    sapConfirms($this);
    ($this->in)(fn () => AgentAction::query()->sole()->update(['permission' => 'team']));
    // Lo mismo, sin decir que quiere otro: ya está, y no se le pregunta a nadie.
    FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'Arena', 'cantidad' => 2, 'otro_igual' => false])->reply('Eso ya quedó anotado.');
    sapSays($this, '¿me anotas 2 arenas?');
    expect(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(0);

    FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'Arena', 'cantidad' => 2, 'otro_igual' => true])->reply('Lo confirmo con el equipo y te cuento.');
    sapSays($this, 'otras 2 arenas además de esas');
    [$q, $chat] = ($this->in)(fn () => [TeamQuestion::query()->sole(), Conversation::query()->sole()]);
    expect(sapRows($this))->toHaveCount(1)->and($q->question)->toBe('Anotar un pedido. Producto: Arena, Cantidad: 2, Otro igual: Sí, ya había uno anotado')
        ->and(array_map(fn (array $f): array => [$f['key'], $f['editable']], $q->proposal['fields']))->toBe([['producto', true], ['cantidad', true], ['otro_igual', false]]);

    FakeAiGateway::install()->reply('Quedó anotado.');
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$chat->publicId()}/ai-question/{$q->publicId()}/allow", ['changes' => ['cantidad' => 3]])->assertOk();
    expect(array_map(fn (array $row): array => [$row[3], (string) $row[4]], sapRows($this)))->toBe([['Arena', '2'], ['Arena', '3']]);
});

it('la misma cosa pedida por otra persona, o un día después, es otra', function () {
    $action = sapAction($this);
    FakeAiGateway::install()->reply('Hola')->reply('Hola');
    sapSays($this, 'hola');
    expect(sapRun($this, $action, ['producto' => 'Arena', 'cantidad' => 1])->ok)->toBeTrue();
    $this->travel(25)->hours();
    expect(sapRun($this, $action, ['producto' => 'Arena', 'cantidad' => 1])->ok)->toBeTrue()->and(sapRows($this))->toHaveCount(2);
});

it('si el negocio quitó la fila de la hoja, ya no está anotado y se puede anotar otra vez', function () {
    sapAction($this);
    $ask = function (): void {
        FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'Arena', 'cantidad' => 1, 'otro_igual' => false])->reply('¿Lo confirmas?');
        sapSays($this, 'una arena');
    };
    $ask();
    sapConfirms($this);
    $this->sheets->edit($this->file, 0, fn (array $rows): array => array_slice($rows, 0, 3));
    $ask();
    expect(($this->in)(fn () => AgentActionRun::query()->where('status', 'awaiting_confirmation')->count()))->toBe(1);
    sapConfirms($this);
    expect(sapRows($this))->toHaveCount(1);
});

it('una pestaña vacía queda con sus títulos y la primera fila, de una vez', function () {
    $this->file = $this->sheets->file('Reclamos', ['Hoja 1' => []]);
    $out = sapRun($this, sapAction($this, sheet: ['options' => ['header_row' => 0, 'code' => 'Código de registro']]), ['producto' => 'Arena', 'cantidad' => 1]);

    expect($out->ok)->toBeTrue()->and($this->sheets->written)->toHaveCount(1)->and($this->sheets->read($this->file))->toBe([
        ['Fecha', 'Cliente', 'Celular', 'Producto', 'Cantidad', 'Código de registro'], ['24/12/2026 10:30', 'Ana', '+573001234567', 'Arena', '1', $out->values['Código']],
    ]);
});

it('si la persona movió las columnas o puso filas encima, cada dato va a la suya', function () {
    $action = sapAction($this);
    $this->sheets->edit($this->file, 0, fn (array $rows): array => [['Actualizado hoy'], ['Producto', 'Notas', 'Cantidad', 'Cliente', 'Fecha', 'Celular'], ['Arena', '', '3', 'Luis', '01/12/2026', '3001112233']]);
    $code = sapRun($this, $action, ['producto' => 'Grava', 'cantidad' => 4])->values['Código'];

    expect($this->sheets->read($this->file)[3])->toBe(['Grava', '', '4', 'Ana', '24/12/2026 10:30', '+573001234567', $code]);
});

it('un texto que empieza por «=» o por «+» queda como texto', function () {
    $code = sapRun($this, sapAction($this), ['producto' => '=IMPORTRANGE("otra";"A1")', 'cantidad' => 1])->values['Código'];
    $row = end($this->sheets->written)['changes']->rows[0];

    // Al escribirlo va como texto (`GoogleSheetsApi` nunca manda una fórmula), también el teléfono con su «+».
    expect($row[3])->toBe('=IMPORTRANGE("otra";"A1")')->and($row[2])->toBe('+573001234567')->and($row[4])->toBe(1)->and($row[6])->toBe($code);
});

it('si Google no contesta pero sí quedó, lo encuentra por su código y no lo repite', function () {
    $action = sapAction($this);
    // La fila quedó escrita y la respuesta se perdió.
    $this->sheets->loseAnswer();
    $out = sapRun($this, $action, ['producto' => 'Arena', 'cantidad' => 1]);

    expect($out->ok)->toBeTrue()->and(sapRows($this))->toHaveCount(1)->and(sapRows($this)[0][6])->toBe($out->values['Código']);
});

it('si Google no contesta y no quedó, lo intenta una vez más con el mismo código', function () {
    $action = sapAction($this);
    $this->sheets->failOn('change', 'connection');
    $out = sapRun($this, $action, ['producto' => 'Arena', 'cantidad' => 1]);

    expect($out->ok)->toBeTrue()->and(sapRows($this))->toHaveCount(1);
});

it('si no se pudo comprobar, no dice que quedó; al pedirlo otra vez, primero mira la hoja', function () {
    $action = sapAction($this);
    $this->sheets->loseAnswer()->failOn('rows', 'connection', after: 1);
    $out = sapRun($this, $action, ['producto' => 'Arena', 'cantidad' => 1]);
    expect($out->ok)->toBeFalse()->and($out->error)->toBe('no_result')->and($out->hint)->toBe('unknown')->and(($this->in)(fn () => AgentSheetRow::query()->sole()->status))->toBe('unknown');

    // Sí había quedado: no la escribe otra vez.
    $again = sapRun($this, $action, ['producto' => 'Arena', 'cantidad' => 1]);
    expect($again->ok)->toBeTrue()->and(sapRows($this))->toHaveCount(1)->and($again->values['Código'])->toBe(sapRows($this)[0][6])->and(($this->in)(fn () => AgentSheetRow::query()->sole()->status))->toBe('written');
});

it('una columna que ya no está pausa la acción a la primera y no escribe a medias', function () {
    $action = sapAction($this);
    $this->sheets->edit($this->file, 0, fn (array $rows): array => array_replace($rows, [1 => ['Fecha', 'Cliente', 'Celular', 'Artículo', 'Cantidad', 'Estado']]));
    $out = sapRun($this, $action, ['producto' => 'Arena', 'cantidad' => 1]);
    ($this->in)(fn () => app(ActionHealth::class)->record($action->fresh(), $out));

    $row = ($this->in)(fn () => AgentAction::query()->sole());
    expect($out->ok)->toBeFalse()->and($this->sheets->written)->toBe([])->and(($this->in)(fn () => AgentSheetRow::query()->count()))->toBe(0)
        ->and($row->down_since)->not->toBeNull()->and(($this->in)(fn () => ActionHealth::check($row)))->toContain('ya no está la columna «Producto»');
});

it('si no cabe la columna del código, lo dice', function () {
    $action = sapAction($this);
    $this->sheets->failOn('change', 'rejected');
    $out = sapRun($this, $action, ['producto' => 'Arena', 'cantidad' => 1]);

    expect($out->hint)->toBe('room')->and($out->error)->toBe('changed')->and($out->preview)->toContain('Agrega una columna vacía al final');
});

it('en «Pruébalo» enseña cómo quedaría la fila sin escribirla', function () {
    sapAction($this, ['permission' => 'alone']);
    FakeAiGateway::install()->callTool('action_pedido', ['producto' => 'Arena', 'cantidad' => 1, 'otro_igual' => false])->reply('Listo, es una prueba.');
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'una arena']]])->assertOk();

    $run = ($this->in)(fn () => AgentActionRun::query()->sole());
    expect($this->sheets->written)->toBe([])->and($run->status)->toBe('simulated')->and($run->output['would_send'])->toBe(['en' => 'Pedidos · Hoja 1', 'fila' => [
        'Fecha' => '24/12/2026 10:30', 'Cliente' => 'Cliente de prueba', 'Celular' => '+573000000000', 'Producto' => 'Arena', 'Cantidad' => '1', 'Código de registro' => 'Lo pone la app',
    ]]);
});
