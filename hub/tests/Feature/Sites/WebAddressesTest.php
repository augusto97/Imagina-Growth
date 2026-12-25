<?php

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

/*
 * En qué direcciones funciona una web con la línea (0.95.0, docs/diseno/en-cualquier-web.md §5): las suyas, con `www` y sin él. Desde otra no conversa y
 * la pantalla pregunta si también es suya, sin que nadie pueda llenarla de direcciones inventadas. Prefijo: «wad».
 */

const WAD_BROWSER = 'Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Mobile/15E148 Safari/604.1';

beforeEach(function () {
    $this->ws = $this->workspaceFor($this->userWith2fa(), 'Ropa Demo');
    $this->actingAs($this->ws->users()->firstOrFail());
    $this->web = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $this->base = '/api/w/'.$this->ws->publicId().'/sites/'.$this->web->publicId();
});

/** Alguien abre la web: el navegador pide sus widgets. */
function wadOpen(object $test, string $origin, string $agent = WAD_BROWSER, ?Site $site = null): TestResponse
{
    return $test->withHeaders(['Origin' => $origin, 'User-Agent' => $agent])->getJson('/p/'.($site ?? $test->web)->public_key.'/widgets.json');
}

/** @return list<string> las direcciones que esperan respuesta */
function wadAsked(object $test): array
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => SiteAddress::query()->where('site_id', $test->web->id)->where('status', SiteAddress::PENDING)->orderBy('created_at')->orderBy('id')->pluck('address')->all());
}

it('pedir los widgets ya es una visita: conecta la web y anota cuándo', function () {
    $this->web->forceFill(['status' => Site::STATUS_PENDING, 'connected_at' => null, 'script_seen_at' => null])->save();
    // Un robot y una petición sin página no cuentan.
    wadOpen($this, 'https://mitienda.com', 'Googlebot/2.1 (+http://www.google.com/bot.html)');
    $this->flushHeaders()->withHeaders(['User-Agent' => WAD_BROWSER])->getJson('/p/'.$this->web->public_key.'/widgets.json');
    expect($this->web->refresh()->status)->toBe(Site::STATUS_PENDING);

    wadOpen($this, 'https://www.mitienda.com')->assertOk();
    expect($this->web->refresh()->status)->toBe(Site::STATUS_CONNECTED)->and($this->web->script_seen_at)->not->toBeNull();
});

it('desde otra dirección no conecta nada y pregunta si es suya, una sola vez', function () {
    Mail::fake();
    wadOpen($this, 'https://otra.com');
    wadOpen($this, 'https://www.otra.com');
    $this->withHeaders(['Origin' => 'https://otra.com', 'User-Agent' => WAD_BROWSER])->postJson('/v1/b?k='.$this->web->public_key, ['sent_at' => now()->toIso8601String(), 'events' => []]);
    expect(wadAsked($this))->toBe(['otra.com'])->and($this->web->refresh()->domains)->not->toContain('otra.com');
    $this->getJson($this->base)->assertJsonPath('site.web.addresses.0.address', 'otra.com')->assertJsonPath('site.web.addresses.0.status', 'pending')
        // No es un problema de la web: solo una pregunta.
        ->assertJsonPath('site.health_status.state', 'ok');
    Mail::assertNothingOutgoing();
});

it('nadie llena la pantalla de direcciones inventadas', function () {
    foreach (range(1, 8) as $i) {
        wadOpen($this, "https://inventada{$i}.com");
    }
    expect(wadAsked($this))->toHaveCount(3);

    // Decir que no a esas deja preguntar por otras, hasta un tope.
    foreach (range(1, 12) as $round) {
        foreach ($this->getJson($this->base)->json('site.web.addresses') as $address) {
            $this->putJson($this->base.'/web/addresses/'.$address['id'], ['answer' => 'no'])->assertOk();
        }
        foreach (range(1, 4) as $i) {
            wadOpen($this, "https://otra{$round}x{$i}.com");
        }
    }
    expect(DB::table('site_addresses')->where('site_id', $this->web->id)->count())->toBe(20);
});

it('no pregunta por un traductor, una copia guardada, un robot, tu computador ni un texto cualquiera', function (string $origin) {
    wadOpen($this, $origin);
    expect(wadAsked($this))->toBe([]);
})->with(['https://mitienda-com.translate.goog', 'https://webcache.googleusercontent.com', 'http://localhost:3000', 'http://192.168.1.20', 'null', 'file://', 'chrome-extension://abcdef', 'https://', 'https://x', 'https://otra.com:99999',
    'https://www.instagram.com']);

it('decir que sí la suma y ahí ya conversa; decir que no, no', function () {
    wadOpen($this, 'https://otra.com');
    wadOpen($this, 'https://ajena.com');
    [$mine, $foreign] = $this->getJson($this->base)->json('site.web.addresses');
    $this->putJson($this->base.'/web/addresses/'.$mine['id'], ['answer' => 'yes'])->assertOk()->assertJsonPath('site.web.addresses.0.address', 'ajena.com')->assertJsonPath('site.web.addresses.1.status', 'allowed');
    $this->putJson($this->base.'/web/addresses/'.$foreign['id'], ['answer' => 'no'])->assertOk()->assertJsonCount(1, 'site.web.addresses');
    expect($this->web->refresh()->domains)->toContain('otra.com')->toContain('www.otra.com')->not->toContain('ajena.com');

    // Ya se respondió: no se pregunta otra vez.
    $this->travel(2)->days();
    wadOpen($this, 'https://ajena.com');
    expect(wadAsked($this))->toBe([]);
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->orderBy('created_at')->orderBy('id')->pluck('action')->all())->toContain('site.web_address_added', 'site.web_address_refused');
});

it('se puede sumar otra a mano, quitarla y usarla como la principal', function () {
    $this->postJson($this->base.'/web/addresses', ['address' => 'MiTienda.myshopify.com/collections'])->assertOk()->assertJsonPath('site.web.addresses.0.address', 'mitienda.myshopify.com')->assertJsonPath('site.web.addresses.0.status', 'allowed');
    expect($this->web->refresh()->domains)->toContain('mitienda.myshopify.com')->toContain('mitienda.com');
    $this->postJson($this->base.'/web/addresses', ['address' => 'mitienda.com'])->assertStatus(422)->assertJsonValidationErrors('address');
    $this->postJson($this->base.'/web/addresses', ['address' => 'https://instagram.com/mitienda'])->assertStatus(422)->assertJsonValidationErrors('address');

    $id = $this->getJson($this->base)->json('site.web.addresses.0.id');
    $this->putJson($this->base.'/web/addresses/'.$id, ['answer' => 'main'])->assertOk()->assertJsonPath('site.host', 'mitienda.myshopify.com')->assertJsonPath('site.web.addresses.0.address', 'mitienda.com');
    expect($this->web->refresh()->url)->toBe('https://mitienda.myshopify.com')->and($this->web->domains)->toContain('mitienda.com');

    $old = $this->getJson($this->base)->json('site.web.addresses.0.id');
    $this->deleteJson($this->base.'/web/addresses/'.$old)->assertOk()->assertJsonPath('site.web.addresses', []);
    expect($this->web->refresh()->domains)->not->toContain('mitienda.com');
    // Si alguien vuelve a abrirla ahí, se pregunta.
    wadOpen($this, 'https://mitienda.com');
    expect(wadAsked($this))->toBe(['mitienda.com']);
});

it('no la cambia quien no administra las webs, ni la de otra web', function () {
    $other = $this->scriptSite($this->ws, 'segunda.com', 'wix');
    wadOpen($this, 'https://otra.com');
    $id = $this->getJson($this->base)->json('site.web.addresses.0.id');
    $this->putJson('/api/w/'.$this->ws->publicId().'/sites/'.$other->publicId().'/web/addresses/'.$id, ['answer' => 'yes'])->assertNotFound();
    $this->deleteJson('/api/w/'.$this->ws->publicId().'/sites/'.$other->publicId().'/web/addresses/'.$id)->assertNotFound();
    // La pregunta de siempre, la del plugin, no aplica aquí.
    $this->putJson($this->base.'/addresses/'.$id, ['answer' => 'moved'])->assertNotFound();
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent));
    $this->putJson($this->base.'/web/addresses/'.$id, ['answer' => 'yes'])->assertForbidden();
    $this->postJson($this->base.'/web/addresses', ['address' => 'otra.com'])->assertForbidden();
});

it('un sitio con el plugin no aprende direcciones de una visita', function () {
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    wadOpen($this, 'https://otra.com', site: $store);
    expect(DB::table('site_addresses')->count())->toBe(0);
});
