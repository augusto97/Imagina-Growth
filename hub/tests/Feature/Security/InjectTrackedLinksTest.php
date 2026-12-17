<?php

use App\Domain\Messaging\Models\TrackedLink;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;

/*
 * Los enlaces rastreados `/c/…` (0.67.0, seguridad E12): el dominio de los enlaces es de todos los clientes, así que
 * solo salta directo a un destino registrado (los sitios del negocio, sus dominios y los servicios conocidos). A
 * cualquier otro, una página dice a qué sitio lleva y la persona sigue con un toque; el clic cuenta igual.
 * Prefijo de las ayudas: «itl».
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
    $this->connectedSite($this->ws, 'tienda.co');
});

function itlLink($test, string $url, $ws = null): TrackedLink
{
    $ws ??= $test->ws;

    return app(CurrentWorkspace::class)->run($ws, fn () => TrackedLink::query()->create([
        'code' => 'T'.Str::random(9), 'workspace_id' => $ws->id, 'message_id' => strtoupper((string) Str::ulid()), 'contact_id' => null, 'url' => $url,
    ]));
}

it('salta directo al sitio del negocio, a sus subdominios y a los servicios conocidos', function (string $url) {
    $link = itlLink($this, $url);
    $this->get('/c/'.$link->code, ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14)'])->assertStatus(302)
        ->assertHeader('Cache-Control', 'no-store, private');
})->with([
    'https://tienda.co/carrito',
    'https://www.tienda.co/p/88',
    'https://blog.tienda.co/nota',
    'https://wa.me/573001234567',
    'https://checkout.wompi.co/l/abc',
]);

it('a cualquier otro destino muestra a dónde lleva y no redirige; el clic cuenta', function () {
    $link = itlLink($this, 'https://pago-rapido.xyz/pagar?x="><script>alert(1)</script>');
    $response = $this->get('/c/'.$link->code, ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14)']);

    $response->assertOk()->assertHeaderMissing('Location')->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertSee('Este enlace abre otro sitio')->assertSee('Continuar a pago-rapido.xyz')->assertSee('Pinturas La 14')
        ->assertDontSee('<script>alert(1)</script>', false);
    expect($response->getContent())->toContain('href="https://pago-rapido.xyz/pagar?')->toContain('rel="noopener noreferrer nofollow"')
        ->and(TrackedLink::withoutWorkspaceScope()->find($link->code)->clicks)->toBe(1);

    // Un dominio que solo empieza o termina parecido no es el del negocio.
    foreach (['https://tienda.co.pago-rapido.xyz/x', 'https://mitienda.co/x', 'https://wa.me.evil.xyz/x'] as $url) {
        $this->get('/c/'.itlLink($this, $url)->code, ['User-Agent' => 'Mozilla/5.0'])->assertOk()->assertHeaderMissing('Location');
    }
});

it('un servicio conocido se agrega con la variable de entorno', function () {
    $link = itlLink($this, 'https://reservas.example.org/agenda');
    $this->get('/c/'.$link->code, ['User-Agent' => 'Mozilla/5.0'])->assertOk();

    config(['igr-messaging.links_trusted_hosts' => ['example.org']]);
    $this->get('/c/'.$link->code, ['User-Agent' => 'Mozilla/5.0'])->assertStatus(302);
});
