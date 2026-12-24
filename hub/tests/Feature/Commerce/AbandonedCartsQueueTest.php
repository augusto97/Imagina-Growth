<?php

use App\Domain\Commerce\Actions\DetectAbandonedCarts;
use App\Domain\Commerce\Models\Cart;
use App\Domain\Commerce\Support\CartRestoreLink;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Flows\Support\TemplateContext;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * La fila de carritos por revisar (0.84.0, K1 y K11): un carrito que falla o los de visitantes sin nombre no hacen
 * esperar a los demás. Antes, uno con 25 productos cortaba la revisión de toda la tienda durante 72 horas.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->userWith2fa());
    [$this->site] = $this->connectedSite($this->ws);
    $this->ws->refresh();
    $this->start = CarbonImmutable::parse('2026-11-18 15:00:00', 'UTC');
    $this->in = fn (Closure $do) => app(CurrentWorkspace::class)->run($this->ws, $do);
    $this->person = fn (string $name) => ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => $name]));
    $this->cart = fn (string $token, array $data = []) => ($this->in)(fn () => Cart::query()->create($data + [
        'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'token' => $token, 'status' => 'active', 'subtotal' => '100', 'subtotal_ws' => '100', 'currency' => 'COP',
        'items' => [['product_id' => '1', 'qty' => 1]], 'items_count' => 1, 'last_activity_at' => $this->start,
    ]));
    $this->lines = fn (int $n) => array_map(fn (int $i) => ['product_id' => (string) (10000 + $i), 'variation_id' => (string) (20000 + $i), 'qty' => 2, 'price' => '15000.00'], range(1, $n));
    $this->events = fn () => array_map(fn (array $r) => json_decode($r['p'], true), $this->chRows($this->ws,
        "SELECT toJSONString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'cart.abandoned' ORDER BY JSONExtractInt(p, 'items_count')"));
});

it('un carrito con muchos productos también recibe su recordatorio y no frena a los que vienen detrás', function (int $lines) {
    $this->freezeSecond(); // el enlace lleva su vencimiento al segundo: con el reloj andando, el del evento y el de la prueba a veces no eran el mismo
    $luis = ($this->person)('Luis');
    $big = ($this->cart)('c_token_luis', ['contact_id' => $luis->id, 'items' => ($this->lines)($lines), 'items_count' => $lines * 2, 'last_activity_at' => $this->start->subMinutes(10)]);
    $ana = ($this->cart)('c_token_ana_1', ['contact_id' => ($this->person)('Ana')->id]);

    expect(app(DetectAbandonedCarts::class)->handle($this->start->addMinutes(46))['abandoned'])->toBe(2);
    expect($big->refresh()->status)->toBe('abandoned')->and($ana->refresh()->status)->toBe('abandoned');

    [$small, $large] = ($this->events)();
    expect($small['restore_url'])->toStartWith('https://tienda.co/?igr_cart=')->and($large['items'])->toHaveCount($lines);
    // El enlace que no cabe en el evento no va cortado (no serviría): el recordatorio lo arma otra vez con el carrito.
    $link = ($this->in)(fn () => CartRestoreLink::for($big));
    expect(isset($large['restore_url']))->toBe(strlen((string) $link) <= 2000);
    $vars = ($this->in)(fn () => (new ReflectionMethod(TemplateContext::class, 'cart'))->invoke(null, $large, null, null));
    expect($vars['url_restaurar'])->toBe($link);
})->with([10, 25, 60]);

it('si un carrito falla, se anota sin datos personales y los demás salen en la misma vuelta', function () {
    Log::spy();
    // Un identificador que el esquema del evento no acepta: ese carrito nunca podrá salir.
    $broken = ($this->cart)('corto', ['contact_id' => ($this->person)('Luis')->id, 'last_activity_at' => $this->start->subMinutes(10)]);
    $fine = ($this->cart)('c_token_ana_1', ['contact_id' => ($this->person)('Ana')->id]);

    expect(app(DetectAbandonedCarts::class)->handle($this->start->addMinutes(46))['abandoned'])->toBe(1);
    expect($broken->refresh()->status)->toBe('active')->and($fine->refresh()->status)->toBe('abandoned');
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $message === KeepGoing::LOG && $context['task'] === 'carts.abandon'
        && $context['workspace'] === $this->ws->id && $context['cart'] === $broken->id && ! str_contains((string) json_encode($context), 'Luis'));
});

it('los carritos de visitantes sin nombre no ocupan la fila de los que tienen a quién escribirle', function () {
    $rows = [];
    for ($i = 0; $i < 700; $i++) {
        $at = $this->start->subHours(20)->addMinutes($i);
        $rows[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'token' => 'anon'.$i, 'anonymous_id' => 'a'.$i, 'status' => 'active', 'items_count' => 1,
            'items' => json_encode([['product_id' => '1', 'qty' => 1]]), 'subtotal' => 100, 'subtotal_ws' => 100, 'currency' => 'COP', 'last_activity_at' => $at, 'created_at' => $at, 'updated_at' => $at];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('carts')->insert($chunk);
    }
    $ana = ($this->cart)('c_token_ana_1', ['contact_id' => ($this->person)('Ana')->id]);
    // Luis dejó su navegador vinculado con un pedido anterior: su carrito no trae el contacto, pero se sabe de quién es.
    $luis = ($this->person)('Luis');
    ($this->in)(fn () => ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $luis->id, 'type' => 'anonymous_id', 'value' => 'navegador-de-luis']));
    $known = ($this->cart)('c_token_luis', ['anonymous_id' => 'navegador-de-luis', 'last_activity_at' => $this->start->addMinute()]);

    expect(app(DetectAbandonedCarts::class)->handle($this->start->addMinutes(47))['abandoned'])->toBe(2);
    expect($ana->refresh()->status)->toBe('abandoned')->and($known->refresh()->status)->toBe('abandoned')->and($known->contact_id)->toBe($luis->id);
    expect(($this->in)(fn () => Cart::query()->where('status', 'active')->count()))->toBe(700);
});

it('el navegador vinculado en otro negocio no da a quién escribirle en este', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra tienda');
    app(CurrentWorkspace::class)->run($other, function () use ($other) {
        $person = Contact::query()->create(['workspace_id' => $other->id, 'first_name' => 'Luis']);
        ContactIdentity::query()->create(['workspace_id' => $other->id, 'contact_id' => $person->id, 'type' => 'anonymous_id', 'value' => 'navegador-de-luis']);
    });
    $cart = ($this->cart)('c_token_luis', ['anonymous_id' => 'navegador-de-luis']);
    expect(app(DetectAbandonedCarts::class)->handle($this->start->addMinutes(47))['abandoned'])->toBe(0)->and($cart->refresh()->status)->toBe('active');
});
