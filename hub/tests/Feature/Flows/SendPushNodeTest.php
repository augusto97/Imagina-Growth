<?php

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\GraphValidator;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Push\Models\ShopperPushSubscription;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Push\ShopperPushAccounts;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Minishlink\WebPush\VAPID;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * «Aviso del navegador» (`send_push`, 0.57.0, modulos.md M09): manda un push web a la suscripción de la persona, nunca
 * frena el flujo (sin suscripción o con el tope propio sigue), y el carrito y el pago abandonados lo suman al instalarse
 * con los avisos encendidos.
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->inWs = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ShopperPush::save($this->ws, ['enabled' => true]);
});

/** El navegador de Ana suscrito en la tienda (por el endpoint público, como lo hace el plugin). */
function flowPushSubscription($test): ShopperPushSubscription
{
    ($test->inWs)(fn () => ContactIdentity::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'type' => 'anonymous_id', 'value' => 'anon-ana-12345']));
    $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    $res = $test->call('POST', "/p/{$test->site->public_key}/push/subscribe", [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://tienda.co'], json_encode([
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/ana-1', 'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => $b64(random_bytes(16))],
        'aid' => 'anon-ana-12345', 'source' => 'cart',
    ]))->assertCreated();

    return ($test->inWs)(fn () => ShopperPush::find($test->ws->id, $res->json('id')));
}

/** Carrito abandonado → aviso del navegador → correo. */
function pushFlow($test, array $config = [], int $holdout = 0): Flow
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($config, $holdout) {
        $graph = ['nodes' => [
            ['id' => 'trigger', 'type' => 'trigger', 'config' => []],
            ['id' => 'p1', 'type' => 'send_push', 'config' => $config + ['title' => '¿Olvidaste algo, {{ contacto.nombre }}?', 'body' => 'Tu carrito te espera en {{ tienda.nombre }}.', 'link' => 'cart']],
            ['id' => 'em', 'type' => 'send_email', 'config' => ['template_key' => 'abandoned_cart_1']],
        ], 'edges' => [['from' => 'trigger', 'to' => 'p1'], ['from' => 'p1', 'to' => 'em'], ['from' => 'p1', 'to' => 'em', 'branch' => 'failed']]];
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Carrito con aviso', 'holdout_pct' => $holdout,
            'trigger' => ['type' => 'event', 'event' => 'cart.abandoned', 'filters' => []], 'reentry_policy' => ['mode' => 'always'], 'graph' => $graph])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
}

function pushSteps($test): array
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => FlowRunStep::query()->orderBy('id')->get()->keyBy('node_id')->all());
}

it('manda el aviso a la suscripción de la persona con el enlace al carrito, como marketing, y sigue al correo', function () {
    $fake = FakeMessageDispatcher::install();
    $sub = flowPushSubscription($this);
    $flow = pushFlow($this);
    $this->flowEvent('cart.abandoned', $this->cartProps());

    $run = ($this->inWs)(fn () => FlowRun::query()->sole());
    expect($fake->dispatched)->toHaveCount(2);
    $push = $fake->dispatched[0];
    expect($push->channel->value)->toBe('push')->and($push->kind->value)->toBe('marketing')
        ->and($push->to)->toBe($sub->publicId())
        ->and($push->contactId)->toBe($this->contact->id)
        ->and($push->channelAccountId)->toBe(ShopperPushAccounts::find($this->site)->id)
        ->and($push->flowId)->toBe($flow->id)
        ->and($push->idempotencyKey)->toBe("run:{$run->id}:p1:1")
        ->and($push->context['push'])->toMatchArray([
            'title' => '¿Olvidaste algo, Ana?',
            'body' => 'Tu carrito te espera en Pinturas La 14.',
            'url' => 'https://tienda.co/?igr_cart=abc.def',
            'ttl' => ShopperPush::CART_TTL,
            'topic' => 'cart-zzzzzzzz',
        ]);
    expect($fake->dispatched[1]->channel->value)->toBe('email');
    $steps = pushSteps($this);
    expect($steps['p1']->outcome)->toBe('sent')->and($steps['p1']->details['channel'])->toBe('push')->and($steps['em']->outcome)->toBe('sent');
});

it('sin suscripción sigue por la salida normal sin fallar ni mandar nada por push', function () {
    $fake = FakeMessageDispatcher::install();
    pushFlow($this);
    $this->flowEvent('cart.abandoned', $this->cartProps());

    expect(collect($fake->dispatched)->map(fn ($m) => $m->channel->value)->all())->toBe(['email']);
    $steps = pushSteps($this);
    expect($steps['p1']->outcome)->toBe('skipped')->and($steps['p1']->details['reason'])->toBe('no_push')
        ->and($steps['em']->outcome)->toBe('sent')
        ->and(($this->inWs)(fn () => FlowRun::query()->sole()->status))->toBe('completed');

    // Con el push apagado, igual.
    flowPushSubscription($this);
    ShopperPush::save($this->ws, ['enabled' => false]);
    $this->flowEvent('cart.abandoned', $this->cartProps());
    expect(collect($fake->dispatched)->filter(fn ($m) => $m->channel->value === 'push'))->toHaveCount(0);
});

it('con el tope propio del push lo salta y sigue; el horario legal sí lo aplaza', function () {
    flowPushSubscription($this);
    $fake = FakeMessageDispatcher::install()->respondWith(fn ($m) => $m->channel->value === 'push' ? DispatchResult::deferred(now()->addDay()->toImmutable(), PolicyDecision::FREQUENCY_DAY) : null);
    pushFlow($this);
    $this->flowEvent('cart.abandoned', $this->cartProps());
    $steps = pushSteps($this);
    expect($steps['p1']->outcome)->toBe('skipped')->and($steps['p1']->details['reason'])->toBe('push_cap')->and($steps['em']->outcome)->toBe('sent');

    $fake->respondWith(fn ($m) => DispatchResult::deferred(now()->addHours(20)->toImmutable(), PolicyDecision::OUTSIDE_HOURS));
    $this->flowEvent('cart.abandoned', $this->cartProps());
    $run = ($this->inWs)(fn () => FlowRun::query()->latest('id')->first());
    expect($run->status)->toBe('waiting')->and(($this->inWs)(fn () => FlowRunStep::query()->where('run_id', $run->id)->pluck('outcome', 'node_id')->all()))->toBe(['p1' => 'deferred']);
});

it('el grupo de control no manda nada', function () {
    flowPushSubscription($this);
    $fake = FakeMessageDispatcher::install();
    $flow = pushFlow($this, holdout: 50);
    ($this->inWs)(fn () => $flow->forceFill(['holdout_pct' => 100])->save());
    $this->flowEvent('cart.abandoned', $this->cartProps());
    expect($fake->dispatched)->toBe([])->and(pushSteps($this)['p1']->outcome)->toBe('skipped_holdout');
});

it('si la persona se dio de baja del push en el despachador, lo salta sin fallar', function () {
    flowPushSubscription($this);
    $fake = FakeMessageDispatcher::install()->respondWith(fn ($m) => $m->channel->value === 'push' ? DispatchResult::denied(PolicyDecision::PUSH_NOT_SUBSCRIBED) : null);
    pushFlow($this);
    $this->flowEvent('cart.abandoned', $this->cartProps());
    $steps = pushSteps($this);
    expect($steps['p1']->outcome)->toBe('skipped')->and($steps['p1']->details['reason'])->toBe('no_push')->and($steps['em']->outcome)->toBe('sent');
});

it('valida el título, el texto, las variables y el enlace', function () {
    $issues = function (array $config) {
        $graph = Graph::fromArray(['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'p1', 'type' => 'send_push', 'config' => $config]],
            'edges' => [['from' => 'trigger', 'to' => 'p1']]]);

        return ($this->inWs)(fn () => app(GraphValidator::class)->validate($graph, $this->ws->id)['p1'] ?? []);
    };
    expect($issues(['title' => 'Hola {{ contacto.nombre }}', 'body' => 'Tu carrito', 'link' => 'cart']))->toBe([])
        ->and($issues(['title' => '', 'body' => 'Tu carrito', 'link' => 'cart']))->not->toBe([])
        ->and($issues(['title' => str_repeat('a', 61), 'body' => 'Tu carrito', 'link' => 'cart']))->not->toBe([])
        ->and($issues(['title' => 'Hola', 'body' => str_repeat('a', 141), 'link' => 'cart']))->not->toBe([])
        // De la persona solo el nombre: el aviso se ve en la pantalla bloqueada.
        ->and($issues(['title' => 'Hola {{ contacto.correo }}', 'body' => 'Tu carrito', 'link' => 'cart']))->not->toBe([])
        ->and($issues(['title' => 'Hola {{ cliente.nombre }}', 'body' => 'Tu carrito', 'link' => 'cart']))->not->toBe([])
        ->and($issues(['title' => 'Hola {% if %}', 'body' => 'Tu carrito', 'link' => 'cart']))->not->toBe([])
        ->and($issues(['title' => 'Hola', 'body' => 'Tu carrito', 'link' => 'otro']))->not->toBe([])
        ->and($issues(['title' => 'Hola', 'body' => 'Mira', 'link' => 'url', 'url' => 'http://tienda.co/oferta']))->not->toBe([])
        ->and($issues(['title' => 'Hola', 'body' => 'Mira', 'link' => 'url', 'url' => 'https://tienda.co/oferta']))->toBe([]);
});

it('el carrito y el pago abandonados suman el aviso al instalarse con los avisos encendidos, y no sin ellos', function () {
    $definition = collect(FlowLibrary::all())->firstWhere('key', 'abandoned_cart');
    $with = LibraryAdapter::forWorkspace($definition, $this->ws->id, hasPush: true);
    $push = collect($with['graph']['nodes'])->firstWhere('type', 'send_push');
    expect($push['id'])->toBe('push1')->and($push['config']['link'])->toBe('cart')->and($push)->toHaveKey('position')
        ->and(collect($with['graph']['edges'])->where('to', 'push1')->pluck('from')->all())->toBe(['w1'])
        ->and(collect($with['graph']['edges'])->where('from', 'push1')->pluck('to')->all())->toBe(['wa1']);
    // Idempotente.
    expect(collect(LibraryAdapter::withPush($with)['graph']['nodes'])->where('type', 'send_push'))->toHaveCount(1);
    $checkout = LibraryAdapter::forWorkspace(collect(FlowLibrary::all())->firstWhere('key', 'abandoned_checkout'), $this->ws->id, hasPush: true);
    expect(collect($checkout['graph']['edges'])->where('to', 'push1')->values()->all())->toBe([['from' => 'we', 'to' => 'push1', 'branch' => 'timeout']]);
    expect(collect(LibraryAdapter::forWorkspace($definition, $this->ws->id, hasPush: false)['graph']['nodes'])->where('type', 'send_push'))->toHaveCount(0);

    // Instalado de verdad: el flujo queda activo con el aviso y sin problemas de canal.
    $created = ($this->inWs)(fn () => app(CreateFlowFromLibrary::class)->handle('abandoned_cart', true));
    expect($created['activated'])->toBeTrue()->and($created['issues'])->toBe([])
        ->and(collect(($this->inWs)(fn () => $created['flow']->currentVersion()?->graph['nodes'] ?? []))->where('type', 'send_push'))->toHaveCount(1);
});

it('las opciones del constructor y la biblioteca muestran el aviso del navegador', function () {
    $api = '/api/w/'.$this->ws->publicId();
    $options = $this->actingAs($this->owner)->getJson("{$api}/flows/options")->assertOk()->json();
    $node = collect($options['nodes'] ?? $options['data']['nodes'] ?? [])->firstWhere('type', 'send_push');
    expect($node)->toMatchArray(['limits' => ['title' => 60, 'body' => 140], 'links' => ['cart', 'product', 'store', 'url']]);

    $library = collect($this->actingAs($this->owner)->getJson("{$api}/flows/library")->assertOk()->json('data'))->keyBy('key');
    expect($library['abandoned_cart']['channels'])->toContain('push');
});
