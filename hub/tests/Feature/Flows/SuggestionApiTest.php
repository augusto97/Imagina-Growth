<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\WaTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Flows\Support\SuggestionFixtures;

uses(SuggestionFixtures::class);

/*
 * La mejora de la semana en el panel (0.89.0, docs/diseno/se-mantiene-solo.md §4): la tarjeta, el antes y después con su costo, y lo que pasó
 * con las que ya se decidieron.
 */
beforeEach(function () {
    $this->suggestionWorld();
    Http::preventStrayRequests();
    $this->api = fn (string $method, string $path, array $body = []) => $this->actingAs($this->owner)->json($method, "/api/w/{$this->ws->publicId()}/flows/{$path}", $body);
});

it('sin nada que proponer no trae nada', function () {
    ($this->api)('GET', 'suggestion')->assertOk()->assertExactJson(['suggestion' => null, 'notes' => []]);
});

it('trae la de la semana con su cifra y lo que cambia, sin los recorridos', function () {
    $flow = $this->emailCart(25);
    $suggestion = $this->suggest();

    ($this->api)('GET', 'suggestion')->assertOk()->assertExactJson(['suggestion' => [
        'id' => $suggestion->publicId(), 'rule' => 'missing_channel', 'status' => 'open', 'flow' => ['id' => $flow->publicId(), 'name' => 'Carrito'],
        'title' => 'Escribe también por WhatsApp',
        'why' => 'En los últimos 30 días entraron 25 personas y 25 aceptaron que les escribas por WhatsApp. Hoy les llegan correos.',
        'change' => 'Con el cambio, el primer mensaje sale por WhatsApp. A quien no lo acepta le llega el correo de siempre: nadie recibe más mensajes que hoy.',
    ], 'notes' => []]);
});

it('no sale mientras no se pueda aplicar', function (Closure $change) {
    $flow = $this->emailCart();
    $suggestion = $this->suggest();
    $this->in(fn () => $change($this, $flow));

    ($this->api)('GET', 'suggestion')->assertOk()->assertJsonPath('suggestion', null);
    // Quien llega con el enlace de un aviso ve por qué.
    expect(($this->api)('GET', "suggestions/{$suggestion->publicId()}")->assertOk()->json())->toMatchArray(['graph' => null, 'title' => 'Escribe también por WhatsApp'])->note->not->toBeNull();
})->with([
    'con cambios sin publicar' => [fn ($t, Flow $flow) => app(SaveFlow::class)->saveDraft($flow, $flow->currentVersion()->graph)],
    'en pausa' => [fn ($t, Flow $flow) => app(ChangeFlowStatus::class)->handle($flow, Flow::PAUSED)],
]);

it('el antes y después trae el mensaje nuevo como llega, lo que cobraría Meta y que falta su aprobación', function () {
    $this->emailCart(25);
    $suggestion = $this->suggest();
    $creating = $this->in(fn () => [DB::table('templates')->count(), DB::table('wa_templates')->count()]);

    $detail = ($this->api)('GET', "suggestions/{$suggestion->publicId()}")->assertOk()->json();

    expect($detail['note'])->toBeNull()
        ->and(array_column($detail['graph']['before']['nodes'], 'id'))->toBe(['trigger', 'w1', 'em1', 'w2', 'em2'])
        ->and($detail['marks'])->toEqual(['added' => ['wa1'], 'changed' => [], 'removed' => []])
        ->and(array_column($detail['graph']['after']['nodes'], 'id'))->toContain('wa1')
        ->and($detail['trigger'])->toMatchArray(['type' => 'event', 'event' => 'cart.abandoned'])
        ->and($detail['goal']['event'])->toBe('order.paid')
        ->and($detail['subjects'])->toBeNull()
        ->and($detail['approval'])->toContain('Meta tiene que aprobar')
        // El recorrido puede nombrarlo aunque todavía no exista en el negocio.
        ->and(array_column($detail['templates'], 'library_key', 'id'))->toBe(['lib:wa_abandoned_cart_1' => 'wa_abandoned_cart_1'])
        ->and($detail['messages']['wa1'])->toMatchArray(['channel' => 'whatsapp', 'html' => null])
        ->and($detail['messages']['wa1']['text'])->not->toContain('{{')
        ->and($detail['messages']['wa1']['buttons'])->not->toBe([])
        ->and($detail['cost'])->toMatchArray(['people' => 25, 'currency' => 'COP'])
        ->and($detail['cost']['unit']['usd'])->toBeGreaterThan(0.0)
        ->and($detail['cost']['month']['usd'])->toEqualWithDelta($detail['cost']['unit']['usd'] * 25, 0.01)
        // Mirarla no crea nada ni habla con Meta.
        ->and($this->in(fn () => [DB::table('templates')->count(), DB::table('wa_templates')->count()]))->toBe($creating);
    Http::assertNothingSent();
});

it('con el mensaje ya aprobado no habla de la revisión, y con un número que no cobra por mensaje no hay costo', function () {
    $this->libraryTemplate('wa_abandoned_cart_1');
    $this->emailCart(25);
    $detail = ($this->api)('GET', "suggestions/{$this->suggest()->publicId()}")->assertOk()->json();
    expect($detail['approval'])->toBeNull()->and($detail['templates'])->toBe([])->and($detail['messages'])->toHaveKey('wa1')->and($detail['cost'])->not->toBeNull();

    $this->whatsappNumber('demo');
    expect(($this->api)('GET', 'suggestions/'.$this->in(fn () => FlowSuggestion::query()->first())->publicId())->assertOk()->json('cost'))->toBeNull();
});

it('un correo nuevo se ve entero, y otro asunto, al lado del de siempre', function () {
    $this->whatsappNumber(null);
    $this->libraryTemplate('abandoned_cart_1');
    $flow = $this->handmade('cart.abandoned', ['w1' => ['wait', ['mode' => 'duration', 'duration' => ['value' => 1, 'unit' => 'hours']]], 'em1' => ['send_email', ['template_key' => 'abandoned_cart_1', 'kind' => 'marketing']]]);
    $this->people($flow, 40, ['em1' => 'opened']);
    $suggestion = $this->suggest();
    expect($suggestion?->rule)->toBe('single_try');
    $detail = ($this->api)('GET', "suggestions/{$suggestion->publicId()}")->assertOk()->json();
    expect($detail['messages'])->toHaveCount(1)
        ->and(array_values($detail['messages'])[0])->toMatchArray(['channel' => 'email', 'buttons' => []])
        ->and(array_values($detail['messages'])[0]['html'])->toContain('</html>')->not->toContain('{{')
        ->and($detail['templates'][0]['id'])->toBe('new:1')
        ->and($detail['cost'])->toBeNull();

    $this->travelTo($this->bogota('2026-11-30 05:50'));
    $this->libraryTemplate('post_purchase');
    $thanks = $this->handmade('order.completed', ['em1' => ['send_email', ['template_key' => 'post_purchase', 'kind' => 'marketing']]]);
    $this->people($thanks, 995, ['em1' => ''], ['ago' => 15]);
    $this->people($thanks, 5, ['em1' => 'opened'], ['ago' => 15]);
    FakeAiGateway::install()->replyJson(['variants' => ['Tenemos algo para ti']]);
    $second = $this->suggest();
    expect($second?->rule)->toBe('no_opens')
        ->and(($this->api)('GET', "suggestions/{$second->publicId()}")->assertOk()->json())->toMatchArray(['messages' => []])->subjects->toMatchArray(['after' => 'Tenemos algo para ti']);
});

it('aplicarla la publica y la quita de la lista', function () {
    $this->libraryTemplate('wa_abandoned_cart_1');
    $flow = $this->emailCart();
    $before = $flow->current_version_id;
    $suggestion = $this->suggest();

    ($this->api)('POST', "suggestions/{$suggestion->publicId()}/apply")->assertOk()->assertExactJson(['status' => 'applied', 'suggestion' => null, 'notes' => []]);

    expect($flow->refresh()->current_version_id)->not->toBe($before)
        ->and($suggestion->refresh()->decided_by)->toBe($this->owner->id);
    ($this->api)('POST', "suggestions/{$suggestion->publicId()}/apply")->assertUnprocessable()->assertJsonValidationErrors(['suggestion' => 'Alguien de tu equipo ya decidió sobre esta mejora.']);
    ($this->api)('GET', "suggestions/{$suggestion->publicId()}")->assertOk()->assertJsonPath('note', 'Esta mejora ya está aplicada.')->assertJsonPath('graph', null);
});

it('la que espera a Meta lo dice, y si la rechaza, por qué', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '777', 'status' => 'PENDING'])]);
    $flow = $this->emailCart();
    $suggestion = $this->suggest();

    $note = ($this->api)('POST', "suggestions/{$suggestion->publicId()}/apply")->assertOk()->assertJsonPath('status', 'waiting')->json('notes.0');
    expect($note)->toMatchArray(['id' => $suggestion->publicId(), 'status' => 'waiting', 'verdict' => null, 'actions' => ['dismiss'],
        'text' => 'Meta está revisando el mensaje de WhatsApp. El cambio se publica solo cuando lo apruebe.', 'flow' => ['id' => $flow->publicId(), 'name' => 'Carrito']]);

    $this->in(fn () => WaTemplate::query()->first()->forceFill(['status' => 'REJECTED', 'rejected_reason' => 'INVALID_FORMAT'])->save());
    expect(($this->api)('GET', 'suggestion')->assertOk()->json('notes.0'))->toMatchArray(['verdict' => 'problem', 'actions' => ['dismiss']])->text->toContain('Meta');

    ($this->api)('POST', "suggestions/{$suggestion->publicId()}/dismiss")->assertOk()->assertJsonPath('notes', []);
});

it('cuando se mide lo cuenta, ofrece volver a como estaba y se puede cerrar', function () {
    $this->libraryTemplate('wa_abandoned_cart_1');
    $flow = $this->emailCart();
    $suggestion = $this->suggest();
    ($this->api)('POST', "suggestions/{$suggestion->publicId()}/apply")->assertOk();
    $told = fn (string $verdict, array $more = []) => $suggestion->refresh()->forceFill(['result' => ['kind' => 'goal', 'days' => 14, 'before' => ['people' => 60, 'reached' => 18], 'after' => ['people' => 60, 'reached' => 5], 'event' => 'order.paid', 'verdict' => $verdict], 'result_at' => now()] + $more)->save();
    $told('worse');

    expect(($this->api)('GET', 'suggestion')->assertOk()->json('notes'))->toBe([[
        'verdict' => 'worse', 'actions' => ['revert'], 'text' => 'Desde el cambio compran 8,3 de cada 100 personas; antes, 30.', 'advice' => 'Te conviene volver a como estaba.', 'span' => 'Comparamos los 14 días de antes con los 14 de después.',
        'id' => $suggestion->publicId(), 'status' => 'applied', 'flow' => ['id' => $flow->publicId(), 'name' => 'Carrito'], 'title' => 'Escribe también por WhatsApp',
    ]]);

    // Si funcionó no hay nada que deshacer.
    $told('better');
    expect(($this->api)('GET', 'suggestion')->json('notes.0'))->toMatchArray(['verdict' => 'better', 'actions' => []]);

    // Si alguien la está cambiando, ya no se ofrece: pisaría ese trabajo.
    $told('worse');
    $this->in(fn () => app(SaveFlow::class)->saveDraft($flow->refresh(), $flow->currentVersion()->graph));
    expect(($this->api)('GET', 'suggestion')->json('notes.0.actions'))->toBe([]);

    ($this->api)('POST', "suggestions/{$suggestion->publicId()}/close")->assertOk()->assertJsonPath('notes', []);
});

it('pide el permiso de quien administra las automatizaciones', function () {
    $this->emailCart();
    $suggestion = $this->suggest();
    $viewer = $this->userWith2fa();
    $this->ws->users()->attach($viewer->id, ['role' => 'viewer', 'created_at' => now(), 'updated_at' => now()]);
    $base = "/api/w/{$this->ws->publicId()}/flows";

    $this->actingAs($viewer)->getJson("{$base}/suggestion")->assertForbidden();
    $this->actingAs($viewer)->getJson("{$base}/suggestions/{$suggestion->publicId()}")->assertForbidden();
    $this->actingAs($viewer)->postJson("{$base}/suggestions/{$suggestion->publicId()}/apply")->assertForbidden();
});
