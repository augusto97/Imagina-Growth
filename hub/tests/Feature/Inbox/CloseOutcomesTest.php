<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Actions\JoinChats;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\BlockChat;
use App\Domain\Inbox\Actions\CloseIdleChats;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Cerrar un chat con un resultado (0.88.0, docs/diseno/equipo-en-orden.md §4). Lo que más importa: cerrar sin resultado siempre se puede
 * (salvo que el negocio lo pida), «Deshacer» devuelve los dos, la propuesta sale primero de los datos —y entonces a la IA no se le
 * pregunta— y la IA nunca pone uno que no está en la lista.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')); // martes
    Cache::flush();
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->laura->forceFill(['name' => 'Laura Gómez'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open',
        'ai_mode' => 'off', 'assignee_id' => $this->laura->id, 'opened_at' => now()->subHours(3), 'last_inbound_at' => now()->subHours(2), 'last_message_at' => now()->subHours(2)]));
    $this->url = "{$this->api}/conversations/{$this->chat->publicId()}";
});

function outcomeClose($test, array $body, $as = null): TestResponse
{
    return $test->actingAs($as ?? $test->laura)->patchJson($test->url, ['status' => 'closed'] + $body);
}

/** @return array{outcome: string|null, at: string|null, by: string|null} */
function outcomeOf(Conversation $chat): array
{
    $c = Conversation::query()->withoutGlobalScopes()->findOrFail($chat->id);

    return ['outcome' => $c->outcome, 'at' => $c->outcome_at?->toIso8601String(), 'by' => $c->outcome_by];
}

/** @param array<string, mixed> $payload */
function outcomeMessage($test, string $direction, string $text, CarbonImmutable $at, array $payload = [], string $status = 'delivered'): Message
{
    return ($test->in)(function () use ($test, $direction, $text, $at, $payload, $status) {
        $m = Message::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $test->chat->contact_id, 'channel_account_id' => $test->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'provider_message_id' => 'wamid.'.Str::random(12), 'direction' => $direction, 'kind' => MessageKind::Service, 'source_type' => 'inbox', 'status' => $direction === 'in' ? 'received' : $status,
            'payload' => $payload + ['type' => 'text', 'text' => $text]]);
        $m->forceFill(['conversation_id' => $test->chat->id, 'created_at' => $at])->save();

        return $m;
    });
}

function outcomeLink($test, string $status, array $with = []): PaymentLink
{
    return ($test->in)(fn () => PaymentLink::query()->create($with + ['workspace_id' => $test->ws->id, 'provider' => 'mercadopago', 'contact_id' => $test->chat->contact_id, 'conversation_id' => $test->chat->id,
        'kind' => 'payment', 'concept' => 'Asesoría', 'amount' => '80000', 'currency' => 'COP', 'status' => $status, 'paid_at' => $status === 'paid' ? now()->subMinutes(20) : null, 'created_via' => 'inbox']));
}

function outcomeProposal($test): array
{
    return $test->actingAs($test->laura)->getJson("{$test->url}/outcome")->assertOk()->json();
}

function outcomeSettings($test, array $body): TestResponse
{
    return $test->actingAs($test->owner)->putJson("{$test->api}/outcomes", $body);
}

/** @return list<string> las claves de la lista que se ofrece al cerrar, en orden */
function outcomeKeys($test): array
{
    return array_column($test->actingAs($test->laura)->getJson("{$test->api}/settings")->assertOk()->json('close.outcomes'), 'key');
}

it('cierra con el resultado que elige la persona, y queda en el chat, en su historia y en la lista', function () {
    $done = outcomeClose($this, ['outcome' => 'quoted'])->assertOk()->json();
    expect($done['status'])->toBe('closed')->and($done['outcome'])->toBe(['key' => 'quoted', 'name' => 'Cotizado', 'color' => 'blue'])
        ->and(outcomeOf($this->chat))->toBe(['outcome' => 'quoted', 'at' => now()->toIso8601String(), 'by' => $this->laura->id]);
    $event = collect($done['events'])->firstWhere('kind', 'status');
    expect($event['actor']['name'])->toBe('Laura Gómez')->and($event['data'])->toMatchArray(['to' => 'closed', 'result' => 'Cotizado']);
    $row = $this->actingAs($this->laura)->getJson("{$this->api}/conversations?status=closed")->assertOk()->json('data.0');
    expect($row['outcome'])->toBe(['key' => 'quoted', 'name' => 'Cotizado', 'color' => 'blue'])->and($row['outcome_at'])->toBe(now()->toIso8601String());
});

it('cerrar sin resultado siempre se puede: cuenta como cerrado y no inventa nada', function () {
    $done = outcomeClose($this, [])->assertOk()->json();
    expect($done['status'])->toBe('closed')->and($done['outcome'])->toBeNull()
        ->and(outcomeOf($this->chat))->toBe(['outcome' => null, 'at' => now()->toIso8601String(), 'by' => $this->laura->id])
        ->and(collect($done['events'])->firstWhere('kind', 'status')['data'])->not->toHaveKey('result');
});

it('solo se cierra con uno de la lista: ni inventado ni archivado', function () {
    outcomeClose($this, ['outcome' => 'regalado'])->assertStatus(422)->assertJsonValidationErrors('outcome');
    outcomeSettings($this, ['mode' => 'ask', 'outcomes' => array_map(fn (string $key) => ['key' => $key, 'archived' => $key === 'expensive'],
        ['sold', 'quoted', 'resolved', 'expensive', 'unavailable', 'no_reply'])])->assertOk();
    outcomeClose($this, ['outcome' => 'expensive'])->assertStatus(422)->assertJsonValidationErrors('outcome');
    expect($this->chat->refresh()->status)->toBe('open');
});

it('si el negocio lo pide, nadie del equipo cierra sin decir cómo terminó', function () {
    outcomeSettings($this, ['mode' => 'required'])->assertOk();
    outcomeClose($this, [])->assertStatus(422)->assertJsonPath('errors.outcome.0', 'Elige cómo terminó el chat para cerrarlo.');
    expect($this->chat->refresh()->status)->toBe('open');
    outcomeClose($this, ['outcome' => 'resolved'])->assertOk()->assertJsonPath('outcome.key', 'resolved');
    // Poner en espera o reabrir no pregunta nada.
    $this->actingAs($this->laura)->patchJson($this->url, ['status' => 'pending'])->assertOk();
});

it('un chat personal y uno que se bloquea no preguntan ni cuentan, aunque sea obligatorio', function () {
    outcomeSettings($this, ['mode' => 'required'])->assertOk();
    DB::table('contacts')->where('id', $this->contact->id)->update(['relationship' => 'personal']);
    outcomeClose($this, [], $this->owner)->assertOk()->assertJsonPath('outcome', null);
    expect(outcomeOf($this->chat))->toBe(['outcome' => null, 'at' => null, 'by' => null]);

    DB::table('contacts')->where('id', $this->contact->id)->update(['relationship' => null]);
    DB::table('conversations')->where('id', $this->chat->id)->update(['status' => 'open', 'outcome' => 'quoted', 'outcome_at' => now()->subDays(3), 'outcome_by' => $this->laura->id]);
    ($this->in)(fn () => app(BlockChat::class)->block($this->chat->refresh(), $this->laura->id));
    expect($this->chat->refresh()->status)->toBe('closed')
        ->and(outcomeOf($this->chat))->toBe(['outcome' => 'quoted', 'at' => now()->subDays(3)->toIso8601String(), 'by' => $this->laura->id]);
});

it('«Deshacer» devuelve el estado y el resultado, también el que tenía de la vez pasada', function () {
    $undo = fn (string $expect, string $restore) => $this->actingAs($this->laura)->postJson("{$this->url}/undo", ['kind' => 'status', 'expect' => $expect, 'restore' => $restore])->assertOk();
    outcomeClose($this, ['outcome' => 'quoted'])->assertOk();
    expect($undo('closed', 'open')->json('outcome'))->toBeNull()->and(outcomeOf($this->chat))->toBe(['outcome' => null, 'at' => null, 'by' => null]);

    outcomeClose($this, ['outcome' => 'quoted'])->assertOk();
    $first = outcomeOf($this->chat);
    $this->travel(2)->days();
    $this->actingAs($this->owner)->patchJson($this->url, ['status' => 'open'])->assertOk();
    // Abierto otra vez conserva cómo terminó la última vez, hasta que se vuelva a cerrar.
    expect(outcomeOf($this->chat))->toBe($first);
    // Y deshacer el «Reabrir» lo deja cerrado como estaba.
    $undo('open', 'closed');
    expect($this->chat->refresh()->status)->toBe('closed')->and(outcomeOf($this->chat))->toBe($first);

    $this->actingAs($this->owner)->patchJson($this->url, ['status' => 'open'])->assertOk();
    outcomeClose($this, ['outcome' => 'sold'], $this->owner)->assertOk();
    expect(outcomeOf($this->chat)['outcome'])->toBe('sold');
    $undo('closed', 'open');
    expect($this->chat->refresh()->status)->toBe('open')->and(outcomeOf($this->chat))->toBe($first);
});

it('a un chat cerrado se le corrige el resultado sin reabrirlo ni cambiar cuándo ni quién lo cerró', function () {
    outcomeClose($this, [])->assertOk();
    $at = now()->toIso8601String();
    $this->travel(3)->hours();
    $done = outcomeClose($this, ['outcome' => 'expensive'], $this->owner)->assertOk()->json();
    expect($done['status'])->toBe('closed')->and($done['outcome']['key'])->toBe('expensive')->and(outcomeOf($this->chat))->toBe(['outcome' => 'expensive', 'at' => $at, 'by' => $this->laura->id])
        ->and(collect($done['events'])->firstWhere('kind', 'outcome')['data'])->toBe(['result' => 'Muy caro']);
    // Repetirlo no llena la historia, y un cambio que no habla del resultado no lo toca.
    outcomeClose($this, ['outcome' => 'expensive'], $this->owner)->assertOk();
    outcomeClose($this, [], $this->owner)->assertOk();
    expect(($this->in)(fn () => ConversationEvent::query()->where('kind', 'outcome')->count()))->toBe(1)->and(outcomeOf($this->chat)['outcome'])->toBe('expensive');
});

// --- Los ajustes ---

it('de fábrica hay seis y se pregunta; los de fábrica no se borran y su nombre propio se respeta', function () {
    $close = $this->actingAs($this->laura)->getJson("{$this->api}/settings")->assertOk()->json('close');
    expect($close['mode'])->toBe('ask')->and(array_column($close['outcomes'], 'name'))->toBe(['Vendido', 'Cotizado', 'Resuelto', 'Muy caro', 'No lo tenemos', 'No respondió'])->and($close['archived'])->toBe([]);

    // Los reordena, le cambia el nombre a uno, crea uno y quita «No lo tenemos».
    $saved = outcomeSettings($this, ['mode' => 'required', 'outcomes' => [
        ['key' => 'resolved'], ['name' => 'Agendó', 'color' => 'pink'], ['key' => 'sold', 'name' => 'Ganado', 'color' => 'green'], ['key' => 'quoted'], ['key' => 'expensive'], ['key' => 'no_reply']]])->assertOk()->json();
    expect(array_column($saved['outcomes'], 'name'))->toBe(['Resuelto', 'Agendó', 'Ganado', 'Cotizado', 'Muy caro', 'No respondió', 'No lo tenemos'])
        ->and(collect($saved['outcomes'])->firstWhere('key', 'unavailable')['archived'])->toBeTrue()
        ->and(collect($saved['outcomes'])->firstWhere('name', 'Agendó'))->toMatchArray(['color' => 'pink', 'factory' => false, 'used' => false])
        ->and($saved['mode'])->toBe('required')
        ->and(DB::table('audit_logs')->where('action', 'inbox.outcomes_saved')->count())->toBe(1);
    // El nombre de fábrica no se guarda: así cambia con el idioma y con las versiones.
    expect(collect($this->ws->refresh()->setting('inbox.close')['outcomes'])->firstWhere('key', 'resolved'))->not->toHaveKey('name');
    // Cambiar solo cómo se pregunta («No preguntar más») deja la lista igual, y no decir el nombre deja el que tenía.
    outcomeSettings($this, ['mode' => 'skip'])->assertOk()->assertJsonPath('mode', 'skip')->assertJsonPath('outcomes.1.name', 'Agendó');
    expect(outcomeSettings($this, ['mode' => 'ask', 'outcomes' => [['key' => 'sold'], ['key' => 'quoted', 'name' => '']]])->assertOk()->json('outcomes.*.name'))->toBe(['Ganado', 'Cotizado', 'Resuelto', 'Muy caro', 'No respondió', 'No lo tenemos']);
    // Y uno nuevo que se llama como uno que ya no está en la lista es ese mismo: sus cifras siguen juntas.
    $again = outcomeSettings($this, ['mode' => 'ask', 'outcomes' => [['key' => 'sold'], ['name' => 'Muy caro', 'color' => 'red']]])->assertOk()->json('outcomes');
    expect($again[1])->toMatchArray(['key' => 'expensive', 'name' => 'Muy caro', 'color' => 'red', 'archived' => false]);
    // Ponerle a uno el nombre de un archivado no deja dos iguales.
    outcomeSettings($this, ['mode' => 'ask', 'outcomes' => [['key' => 'sold', 'name' => 'Resuelto']]])->assertStatus(422)->assertJsonValidationErrors('outcomes.0.name');
});

it('uno que ya se usó se archiva y conserva sus cifras; uno que nadie usó se borra', function () {
    $list = array_map(fn (string $k) => ['key' => $k], ['sold', 'quoted', 'resolved', 'expensive', 'unavailable', 'no_reply']);
    outcomeSettings($this, ['mode' => 'ask', 'outcomes' => [...$list, ['name' => 'Agendó', 'color' => 'pink'], ['name' => 'Prueba', 'color' => 'red']]])->assertOk();
    [, , , , , , $booked, $trial] = outcomeKeys($this);
    outcomeClose($this, ['outcome' => $booked])->assertOk();
    $saved = outcomeSettings($this, ['mode' => 'ask', 'outcomes' => $list])->assertOk()->json('outcomes');
    expect(collect($saved)->firstWhere('key', $booked))->toMatchArray(['name' => 'Agendó', 'archived' => true, 'used' => true])
        ->and(collect($saved)->firstWhere('key', $trial))->toBeNull()
        ->and(outcomeKeys($this))->toBe(['sold', 'quoted', 'resolved', 'expensive', 'unavailable', 'no_reply'])
        ->and($this->actingAs($this->laura)->getJson($this->url)->json('outcome.name'))->toBe('Agendó');
    // Y se puede volver a usar.
    outcomeSettings($this, ['mode' => 'ask', 'outcomes' => [...$list, ['key' => $booked, 'archived' => false]]])->assertOk();
    expect(outcomeKeys($this))->toContain($booked);
});

it('la lista tiene hasta ocho, sin nombres repetidos ni vacíos, y siempre queda al menos uno', function () {
    $many = array_map(fn (int $i) => ['name' => "Resultado {$i}", 'color' => 'gray'], range(1, 9));
    outcomeSettings($this, ['mode' => 'ask', 'outcomes' => $many])->assertStatus(422)->assertJsonValidationErrors('outcomes');
    outcomeSettings($this, ['mode' => 'ask', 'outcomes' => [['key' => 'sold'], ['name' => 'vendído', 'color' => 'red']]])->assertStatus(422)->assertJsonValidationErrors('outcomes.1.name');
    outcomeSettings($this, ['mode' => 'ask', 'outcomes' => [['name' => '  ', 'color' => 'red']]])->assertStatus(422)->assertJsonValidationErrors('outcomes.0.name');
    outcomeSettings($this, ['mode' => 'ask', 'outcomes' => [['key' => 'sold', 'archived' => true]]])->assertStatus(422)->assertJsonValidationErrors('outcomes');
    outcomeSettings($this, ['mode' => 'nunca'])->assertStatus(422);
    // Una clave que no era de la lista no se respeta: nadie se inventa la de otro.
    $saved = outcomeSettings($this, ['mode' => 'ask', 'outcomes' => [['key' => 'loquesea', 'name' => 'Nuevo', 'color' => 'morado']]])->assertOk()->json('outcomes.0');
    expect($saved['key'])->not->toBe('loquesea')->and($saved['color'])->toBe('gray');
});

it('los ajustes son de quien administra la bandeja; la lista la lee todo el que atiende', function () {
    $this->actingAs($this->laura)->putJson("{$this->api}/outcomes", ['mode' => 'skip'])->assertForbidden();
    $this->actingAs($this->laura)->getJson("{$this->api}/outcomes")->assertForbidden();
    $this->actingAs($this->owner)->getJson("{$this->api}/outcomes")->assertOk()->assertJsonPath('limits.active', 8);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("{$this->url}/outcome")->assertForbidden();
    $this->actingAs($viewer)->getJson("{$this->api}/outcomes/stats")->assertForbidden();
});

// --- La propuesta: primero los datos, después la IA ---

it('pagó desde este chat: propone Vendido y no le pregunta a la IA', function () {
    $ai = FakeAiGateway::install();
    outcomeMessage($this, 'in', 'Listo, ya pagué', CarbonImmutable::now()->subMinutes(10));
    outcomeLink($this, 'paid');
    expect(outcomeProposal($this))->toBe(['proposed' => 'sold', 'why' => 'paid', 'ai' => false]);
    $this->actingAs($this->laura)->postJson("{$this->url}/outcome/ai")->assertOk()->assertExactJson(['proposed' => 'sold', 'why' => 'paid']);
    expect($ai->requests)->toBe([]);
});

it('un pedido pagado cuenta si salió de este chat, no cualquiera de la persona', function () {
    $order = fn (array $with) => ($this->in)(fn () => Order::query()->create($with + ['workspace_id' => $this->ws->id, 'site_id' => str_repeat('0', 26), 'external_id' => (string) random_int(1, 999999), 'number' => '1042',
        'contact_id' => $this->contact->id, 'status' => 'processing', 'is_paid' => true, 'paid_at' => now()->subHour(), 'currency' => 'COP', 'total' => '90000', 'total_ws' => '90000', 'created_at' => now()->subHour()]));
    $own = $order([]);
    expect(outcomeProposal($this)['why'])->not->toBe('paid');
    $sent = outcomeMessage($this, 'out', 'Aquí puedes pagarlo', CarbonImmutable::now()->subHours(2));
    $own->forceFill(['attributed_message_id' => $sent->id])->save();
    expect(outcomeProposal($this))->toMatchArray(['proposed' => 'sold', 'why' => 'paid']);
    // Uno devuelto ya no es una venta.
    $own->forceFill(['status' => 'refunded'])->save();
    expect(outcomeProposal($this)['why'])->not->toBe('paid');
});

it('el enlace de un pedido pendiente que mandamos por aquí y ya pagó también es Vendido', function () {
    $order = ($this->in)(fn () => Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => str_repeat('0', 26), 'external_id' => '77', 'number' => '77', 'contact_id' => $this->contact->id, 'status' => 'pending',
        'is_paid' => false, 'currency' => 'COP', 'total' => '90000', 'total_ws' => '90000', 'created_at' => now()->subDay()]));
    outcomeMessage($this, 'out', 'Te dejo el enlace', CarbonImmutable::now()->subHours(2), ['sell' => ['kind' => 'pending_payment', 'order' => $order->id]]);
    expect(outcomeProposal($this))->toMatchArray(['proposed' => 'quoted', 'why' => 'quoted']);
    $order->forceFill(['is_paid' => true, 'status' => 'processing', 'paid_at' => now()->subMinutes(5)])->save();
    expect(outcomeProposal($this))->toMatchArray(['proposed' => 'sold', 'why' => 'paid']);
});

it('le mandaron un enlace, un carrito o una cotización y no ha pagado: propone Cotizado', function () {
    outcomeLink($this, 'pending');
    expect(outcomeProposal($this))->toBe(['proposed' => 'quoted', 'why' => 'quoted', 'ai' => false]);
    DB::table('payment_links')->delete();
    outcomeMessage($this, 'out', 'Tu carrito', CarbonImmutable::now()->subHour(), ['sell' => ['kind' => 'cart']]);
    expect(outcomeProposal($this))->toMatchArray(['proposed' => 'quoted', 'why' => 'quoted']);
});

it('lo de una vez anterior no cuenta: solo lo que pasó desde que se cerró por última vez', function () {
    outcomeLink($this, 'paid', ['paid_at' => now()->subDays(5)]);
    DB::table('conversations')->where('id', $this->chat->id)->update(['outcome' => 'sold', 'outcome_at' => now()->subDays(4), 'outcome_by' => 'ai', 'opened_at' => now()->subHour()]);
    expect(outcomeProposal($this)['proposed'])->toBeNull();
    // Pagó después de cerrado, con el chat todavía cerrado, y escribió para contarlo: eso sí es de esta vez.
    outcomeLink($this, 'paid', ['paid_at' => now()->subDays(2)]);
    expect(outcomeProposal($this)['proposed'])->toBe('sold');
});

it('lo último es nuestro y lleva un día sin responder: propone No respondió', function () {
    outcomeMessage($this, 'in', '¿Tienen de 20 litros?', CarbonImmutable::now()->subDays(3));
    outcomeMessage($this, 'out', 'Sí, ¿te la aparto?', CarbonImmutable::now()->subHours(26));
    expect(outcomeProposal($this))->toBe(['proposed' => 'no_reply', 'why' => 'silent', 'ai' => false]);
    // Si espera respuesta nuestra, el silencio es de nosotros.
    DB::table('conversations')->where('id', $this->chat->id)->update(['awaiting_since' => now()->subDay()]);
    expect(outcomeProposal($this)['proposed'])->toBeNull();
    DB::table('conversations')->where('id', $this->chat->id)->update(['awaiting_since' => null]);
    // Lo que no salió no le llegó: tampoco es que no haya respondido.
    outcomeMessage($this, 'out', '¿Sigues ahí?', CarbonImmutable::now()->subHours(25), [], 'failed');
    expect(outcomeProposal($this)['proposed'])->toBe('no_reply');
    outcomeMessage($this, 'in', 'No, gracias', CarbonImmutable::now()->subHour());
    expect(outcomeProposal($this)['proposed'])->toBeNull();
});

it('si los datos no lo dicen, la IA lee el chat y elige uno de la lista; una sola vez por mensaje', function () {
    $ai = FakeAiGateway::install()->replyJson(['resultado' => 'Muy caro']);
    outcomeMessage($this, 'in', '¿Cuánto vale?', CarbonImmutable::now()->subMinutes(20));
    outcomeMessage($this, 'out', 'Vale $95.000', CarbonImmutable::now()->subMinutes(18));
    outcomeMessage($this, 'in', 'Uy, se me sale del presupuesto. Escríbeme a ana@ejemplo.com', CarbonImmutable::now()->subMinutes(5));
    // Abrir el menú no gasta: dice que se le puede preguntar.
    expect(outcomeProposal($this))->toBe(['proposed' => null, 'why' => null, 'ai' => true])->and($ai->requests)->toBe([]);
    $this->actingAs($this->laura)->postJson("{$this->url}/outcome/ai")->assertOk()->assertExactJson(['proposed' => 'expensive', 'why' => 'ai']);
    $this->actingAs($this->laura)->postJson("{$this->url}/outcome/ai")->assertOk()->assertExactJson(['proposed' => 'expensive', 'why' => 'ai']);
    expect($ai->requests)->toHaveCount(1)->and($ai->requests[0]['request']->feature)->toBe('close_outcome')->and((string) json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('Uy, se me sale del presupuesto')->not->toContain('ana@ejemplo.com');
    // Lo que ya respondió sale de una vez al volver a abrirlo.
    expect(outcomeProposal($this))->toBe(['proposed' => 'expensive', 'why' => 'ai', 'ai' => false]);
    // Un mensaje nuevo puede cambiar cómo terminó: se vuelve a leer.
    $ai->replyJson(['resultado' => 'Cotizado']);
    outcomeMessage($this, 'in', 'Bueno, mándame la cotización', CarbonImmutable::now()->subMinute());
    $this->actingAs($this->laura)->postJson("{$this->url}/outcome/ai")->assertOk()->assertJsonPath('proposed', 'quoted');
});

it('la IA nunca pone uno que no está en la lista, y si no puede, la lista se usa igual', function () {
    $ai = FakeAiGateway::install()->replyJson(['resultado' => 'Fue a pensarlo']);
    outcomeMessage($this, 'in', 'Lo voy a pensar', CarbonImmutable::now()->subMinutes(20));
    $this->actingAs($this->laura)->postJson("{$this->url}/outcome/ai")->assertOk()->assertExactJson(['proposed' => null, 'why' => null]);
    // Sin cupo o caída: responde vacío, sin error, y no lo vuelve a intentar en cada apertura.
    outcomeMessage($this, 'in', '¿Y a crédito?', CarbonImmutable::now()->subMinutes(10));
    $ai->failWith('budget');
    $this->actingAs($this->laura)->postJson("{$this->url}/outcome/ai")->assertOk()->assertExactJson(['proposed' => null, 'why' => null]);
    $this->actingAs($this->laura)->postJson("{$this->url}/outcome/ai")->assertOk();
    expect($ai->requests)->toHaveCount(2);
    // Apagada, ni se ofrece preguntarle.
    Cache::flush();
    $ai->enabled = false;
    expect(outcomeProposal($this))->toBe(['proposed' => null, 'why' => null, 'ai' => false]);
});

it('no propone uno archivado ni pregunta por un chat sin mensajes del cliente', function () {
    FakeAiGateway::install();
    outcomeLink($this, 'pending');
    outcomeSettings($this, ['mode' => 'ask', 'outcomes' => [['key' => 'sold'], ['key' => 'resolved']]])->assertOk();
    expect(outcomeProposal($this))->toBe(['proposed' => null, 'why' => null, 'ai' => false]);
});

// --- Cuando no cierra una persona ---

it('el cierre por inactividad deja «No respondió», o «Vendido» si pagó', function () {
    ($this->in)(function () {
        $settings = (array) $this->ws->settings;
        $settings['inbox']['service'] = ServiceLevel::normalize(['idle' => ['enabled' => true, 'remind' => false, 'close_hours' => 12]]);
        $this->ws->forceFill(['settings' => $settings])->save();
        $this->chat->forceFill(['awaiting_since' => null, 'last_outbound_at' => now()->subHours(20), 'last_inbound_at' => now()->subHours(21)])->save();
    });
    $paid = ($this->in)(function () {
        $contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Beto', 'country' => 'CO']);
        $chat = Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open', 'ai_mode' => 'off', 'opened_at' => now()->subDays(2),
            'last_outbound_at' => now()->subHours(20), 'last_inbound_at' => now()->subHours(21), 'last_message_at' => now()->subHours(20)]);
        PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'contact_id' => $contact->id, 'conversation_id' => $chat->id, 'kind' => 'payment', 'concept' => 'Asesoría', 'amount' => '80000',
            'currency' => 'COP', 'status' => 'paid', 'paid_at' => now()->subHours(20), 'created_via' => 'inbox']);

        return $chat;
    });
    ($this->in)(fn () => app(CloseIdleChats::class)->handle($this->ws->refresh()));
    expect($this->chat->refresh()->status)->toBe('closed')->and(outcomeOf($this->chat))->toMatchArray(['outcome' => 'no_reply', 'by' => 'system'])
        ->and($paid->refresh()->status)->toBe('closed')->and(outcomeOf($paid))->toMatchArray(['outcome' => 'sold', 'by' => 'system']);
    // La historia lo dice.
    expect(collect($this->actingAs($this->laura)->getJson($this->url)->json('events'))->firstWhere('kind', 'status')['data'])->toMatchArray(['reason' => 'idle', 'result' => 'No respondió']);
});

it('al unir dos chats de la misma persona queda cómo terminó el que se cerró de último', function () {
    [$other, $kept] = ($this->in)(function () {
        $web = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Otro', 'status' => 'active', 'external_id' => '3333', 'config' => []]);
        $other = Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $web->id, 'status' => 'closed', 'last_message_at' => now()->subDays(9)]);
        $other->forceFill(['outcome' => 'expensive', 'outcome_at' => now()->subDay(), 'outcome_by' => $this->laura->id])->save();
        $this->chat->forceFill(['outcome' => 'quoted', 'outcome_at' => now()->subDays(6), 'outcome_by' => 'ai'])->save();
        $row = fn (Conversation $c) => DB::table('conversations')->where('id', $c->id)->first();

        return [$other, DB::transaction(fn () => JoinChats::handle($this->ws->id, $row($this->chat), $row($other), []))['kept']];
    });
    expect($kept)->toBe($this->chat->id)->and(outcomeOf($this->chat))->toBe(['outcome' => 'expensive', 'at' => now()->subDay()->toIso8601String(), 'by' => $this->laura->id]);
});

it('la puerta de siempre cierra con un resultado para quien la llame', function () {
    ($this->in)(fn () => app(UpdateConversation::class)->status($this->chat, 'closed', $this->laura->id, outcome: 'sold'));
    expect(outcomeOf($this->chat))->toMatchArray(['outcome' => 'sold', 'by' => $this->laura->id]);
    // Un chat que ya estaba cerrado se queda como estaba: cerrar varios a la vez no pisa resultados.
    ($this->in)(fn () => app(UpdateConversation::class)->status($this->chat->refresh(), 'closed', $this->owner->id, outcome: 'quoted'));
    expect(outcomeOf($this->chat))->toMatchArray(['outcome' => 'sold', 'by' => $this->laura->id]);
});
