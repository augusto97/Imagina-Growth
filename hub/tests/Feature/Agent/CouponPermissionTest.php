<?php

use App\Domain\Commerce\Models\Cart;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Message;
use App\Domain\Sites\Models\Site;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Agent\Support\TeamApprovalFixtures;

/*
 * El cupón que da el agente, con su permiso (0.90.0, docs/diseno/conexiones-abiertas.md §5): sin tocar nada lo da como siempre; si se
 * eligió, antes lo confirma el cliente o lo autoriza el equipo, con los precios de ese momento. Comprar sin descuento no se pregunta nunca.
 */
uses(TeamApprovalFixtures::class);

const CPN_ITEMS = [['product_id' => '88', 'variation_id' => null, 'qty' => 2]];

beforeEach(function () {
    $this->setUpTeamApprovals(['discount_rules' => ['enabled' => true, 'coupon_code' => 'BIENVENIDA10', 'description' => '10 % en tu primera compra', 'min_subtotal' => '200000']]);
    [$this->site] = $this->connectedSite($this->ws);
    $this->price = '141000.00';
    $this->stock = 'instock';
    $this->storeUp = true;
    Http::fake(['tienda.co/*' => fn () => $this->storeUp ? Http::response(['ok' => true, 'data' => ['products' => [
        ['id' => '88', 'name' => 'Pintura Azul Galón', 'price' => $this->price, 'stock_status' => $this->stock, 'stock_qty' => 12, 'url' => 'https://tienda.co/p/88', 'variations' => []],
    ]]]) : Http::response('mantenimiento', 503)]);
    $this->is = fn (array $attrs) => ($this->in)(fn () => AgentSettings::query()->sole()->forceFill($attrs)->save());
    $this->permit = fn (string $mode) => ($this->is)(['permissions' => ['coupon' => $mode]]);
    $this->carts = fn (): array => ($this->in)(fn () => Cart::query()->where('status', 'agent')->orderBy('id')->get()->all());
    $this->asks = function (string $reply, bool $discount = true, string $says = 'Quiero 2 galones, ¿me mandas el enlace con el descuento?'): FakeAiGateway {
        $ai = FakeAiGateway::install()->callTool('create_checkout_link', ['items' => CPN_ITEMS, 'apply_discount' => $discount])->reply($reply);
        $this->says($says);

        return $ai;
    };
    $this->pending = fn (): ?TeamQuestion => ($this->in)(fn () => TeamQuestion::query()->where('status', 'pending')->first());
    $this->lastOut = fn (): Message => ($this->in)(fn () => Message::query()->where('direction', 'out')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());
});

it('sin tocar nada da el cupón como siempre: el enlace va en la respuesta y nadie tiene que decidir', function () {
    ($this->asks)('¡Listo! Aquí tienes tus 2 galones con el 10 % en tu primera compra: suman $282.000.');
    expect(($this->carts)())->toHaveCount(1)->and(($this->carts)()[0]->coupons)->toBe(['BIENVENIDA10'])->and(($this->pending)())->toBeNull()->and($this->runs())->toBe([])
        ->and($this->lastTurn()->status)->toBe('replied')->and(($this->lastOut)()->payload['sell']['kind'] ?? null)->toBe('cart');
});

it('si lo confirma el cliente, ve qué lleva y con cuál descuento; con su «Sí» recibe el enlace', function () {
    ($this->permit)('customer');
    ($this->asks)('Te mando el enlace con el descuento cuando me confirmes.');
    $out = end($this->graph);
    expect(($this->carts)())->toBe([])->and(array_column($out['interactive']['action']['buttons'], 'reply'))->toHaveCount(2)
        // Lo que tiene que mostrarle: la IA lo recibe escrito, no lo arma ella.
        ->and($this->told())->toContain('Te mando el enlace para comprar 2 × Pintura Azul Galón con este descuento: 10 % en tu primera compra. ¿Confirmas?');
    FakeAiGateway::install();
    $this->says('Sí');
    $carts = ($this->carts)();
    expect($carts)->toHaveCount(1)->and($carts[0]->coupons)->toBe(['BIENVENIDA10'])->and(last($this->received()))->toContain('2 × Pintura Azul Galón')->toContain('$282.000')->toContain('http')
        ->and(($this->lastOut)()->payload['sell']['kind'] ?? null)->toBe('cart')->and($this->runs()[0]->status)->toBe('succeeded');
    // Si lo pide otra vez, es el mismo enlace: no se vuelve a confirmar.
    ($this->asks)('Claro, aquí va otra vez: son $282.000.', says: '¿Me lo mandas otra vez?');
    expect(($this->carts)())->toHaveCount(1)->and($this->runs())->toHaveCount(1)->and($this->lastTurn()->status)->toBe('replied');
});

it('si lo autoriza el equipo, ve los productos y el total, y al hacerlo la IA manda el enlace', function () {
    ($this->permit)('team');
    $ai = ($this->asks)('Déjame confirmar ese descuento con el equipo y te cuento por aquí.');
    $q = $this->question();
    expect($ai->requests[0]['request']->system)->toContain('lo autoriza')->and(($this->carts)())->toBe([])
        ->and($q->proposal['name'])->toBe('Dar un cupón')->and(array_column($q->proposal['fields'], 'text', 'label'))->toBe(['Productos' => '2 × Pintura Azul Galón',
            'Descuento' => '10 % en tu primera compra', 'Cupón' => 'BIENVENIDA10', 'Total sin el descuento' => '$282.000'])
        // Nada de eso se puede reescribir: se autoriza lo que pidió el cliente o se dice que no.
        ->and(array_filter(array_column($q->proposal['fields'], 'editable')))->toBe([]);
    FakeAiGateway::install()->reply('¡Listo! El equipo aprobó tu descuento. Aquí tienes tu compra por $282.000.');
    $this->allow($q)->assertOk();
    expect(($this->carts)())->toHaveCount(1)->and(($this->carts)()[0]->coupons)->toBe(['BIENVENIDA10'])->and(($this->carts)()[0]->contact_id)->toBe($this->contact->id)
        ->and(last($this->received()))->toContain('El equipo aprobó tu descuento')->toContain('http')->and(($this->lastOut)()->payload['sell']['kind'] ?? null)->toBe('cart')
        ->and($this->runs()[0]->action_key)->toBe('own:coupon')->and($this->runs()[0]->decided_by)->toBe($this->owner->id);
});

it('comprar sin descuento no se confirma ni se autoriza', function (string $mode) {
    ($this->permit)($mode);
    ($this->asks)('Aquí tienes tus 2 galones: $282.000.', discount: false, says: 'Quiero 2 galones, mándame el enlace');
    expect(($this->carts)())->toHaveCount(1)->and(($this->carts)()[0]->coupons)->toBe([])->and(($this->pending)())->toBeNull()->and($this->runs())->toBe([]);
    // Y si no llega al mínimo, tampoco: no hay descuento que dar.
    $this->price = '50000.00';
    ($this->asks)('Aquí tienes: $100.000.', says: 'Mejor estos dos con el descuento');
    expect(($this->carts)())->toHaveCount(2)->and(($this->carts)()[1]->coupons)->toBe([])->and(($this->pending)())->toBeNull();
})->with(['customer', 'team']);

it('apagado no hay descuento que prometer y el enlace va sin cupón', function () {
    ($this->is)(['discount_rules' => ['enabled' => false, 'coupon_code' => 'BIENVENIDA10', 'description' => '10 %'], 'permissions' => ['coupon' => 'team']]);
    $ai = ($this->asks)('Aquí tienes tus 2 galones: $282.000.');
    expect(($this->carts)()[0]->coupons)->toBe([])->and(($this->pending)())->toBeNull()->and($ai->requests[0]['request']->system)->not->toContain('BIENVENIDA10');
});

it('si ya no se puede dar, quien toca «Hacerlo» lee por qué y no se manda nada', function (Closure $change, string $why) {
    ($this->permit)('team');
    ($this->asks)('Déjame confirmar ese descuento con el equipo y te cuento por aquí.');
    $q = $this->question();
    $change->call($this);
    FakeAiGateway::install();
    $r = $this->allow($q)->assertStatus(409);
    expect($r->json('message'))->toContain($why)->and(($this->carts)())->toBe([]);
    // Sigue esperando: se puede decir que no, o arreglarlo y tocar otra vez.
    expect($this->fresh($q)->status)->toBe('pending');
})->with([
    'ya se usó' => [fn () => ($this->in)(fn () => CouponIssued::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'kind' => 'percent', 'amount' => '10', 'source_type' => 'manual', 'code' => 'BIENVENIDA10', 'expires_at' => now()->addDay(), 'redeemed_at' => now()])), 'ya se usó'],
    'ya venció' => [fn () => ($this->in)(fn () => CouponIssued::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'kind' => 'percent', 'amount' => '10', 'source_type' => 'manual', 'code' => 'BIENVENIDA10', 'expires_at' => now()->subHour()])), 'ya venció'],
    'ahora dan otro' => [fn () => ($this->is)(['discount_rules' => ['enabled' => true, 'coupon_code' => 'NUEVO5', 'description' => '5 %', 'min_subtotal' => null]]), 'ahora es NUEVO5'],
    'lo apagaron' => [fn () => ($this->is)(['discount_rules' => ['enabled' => false, 'coupon_code' => 'BIENVENIDA10', 'description' => '10 %']]), 'apag'],
    'el producto se agotó' => [function () {
        $this->stock = 'outofstock';
    }, '«Pintura Azul Galón» ya no está disponible en tu tienda.'],
    'bajó de precio y ya no llega al mínimo' => [function () {
        $this->price = '90000.00';
    }, 'suma $180.000 y el descuento es desde $200.000'],
    'la tienda no contesta' => [function () {
        $this->storeUp = false;
    }, 'Tu tienda no contestó'],
    'la tienda se desconectó' => [fn () => ($this->in)(fn () => Site::query()->update(['status' => 'disconnected'])), 'Tu tienda no está conectada'],
]);

it('si el precio cambió mientras lo autorizaban, el enlace y lo que se le dice van con el de ahora', function () {
    ($this->permit)('team');
    ($this->asks)('Déjame confirmar ese descuento con el equipo y te cuento por aquí.');
    $this->price = '150000.00';
    $ai = FakeAiGateway::install()->reply('¡Listo! Tu compra con el descuento suma $300.000.');
    $this->allow($this->question())->assertOk();
    expect(($this->carts)()[0]->subtotal)->toBe('300000.00')->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('$300.000')
        ->and($this->lastTurn()->status)->toBe('replied');
});

it('en «Pruébalo» se ve qué pediría y a quién, sin crear nada', function (string $mode, string $key) {
    ($this->permit)($mode);
    FakeAiGateway::install()->callTool('create_checkout_link', ['items' => CPN_ITEMS, 'apply_discount' => true])->reply('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $r = $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'Quiero 2 galones con el descuento']]])->assertOk();
    expect(json_encode($r->json(), JSON_UNESCAPED_UNICODE))->toContain($key)->and(($this->carts)())->toBe([])->and(($this->pending)())->toBeNull();
})->with(['lo confirma el cliente' => ['customer', 'needs_confirmation'], 'lo autoriza el equipo' => ['team', 'approval']]);
