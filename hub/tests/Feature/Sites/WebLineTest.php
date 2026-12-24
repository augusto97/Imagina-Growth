<?php

use App\Domain\Sites\Actions\DisconnectSite;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Web\SeeWebLine;
use App\Domain\Sites\Web\WebLine;
use App\Domain\Workspaces\Jobs\DetectBrandKitJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * La línea de código de una web que no es de WordPress (0.95.0): la misma para siempre, con la clave pública de esa web.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->userWith2fa(), 'Ropa Demo');
    $this->shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
});

it('es una sola línea que carga sin detener la página', function () {
    config(['app.url' => 'https://panel.test/']);

    expect(WebLine::code($this->shop))->toBe('<script async src="https://panel.test/p/'.$this->shop->public_key.'/web.js"></script>')
        ->and(WebLine::code($this->shop))->not->toContain("\n");
});

it('con la marca de la agencia sale de su dominio', function () {
    DB::table('custom_domains')->insert(['id' => (string) str()->ulid(), 'account_id' => $this->ws->account_id, 'workspace_id' => null, 'host' => 'app.agencia.test', 'purpose' => 'booking', 'verification_token' => 'x',
        'status' => 'verified', 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    expect(WebLine::url($this->shop))->toBe('https://app.agencia.test/p/'.$this->shop->public_key.'/web.js');
});

it('se reconoce en la página aunque la plataforma le cambie los atributos o la cargue la dirección de antes, y no la de otra web', function () {
    $path = '/p/'.$this->shop->public_key.'/web.js';
    $other = $this->scriptSite($this->ws, 'otra.com', 'wix');

    expect(WebLine::in('<body><script async="" src="https://panel.test'.$path.'" data-x="1"></script></body>', $this->shop))->toBeTrue()
        ->and(WebLine::in('<script>loadLater("https:&#x2F;&#x2F;antes.test'.str_replace('/', '&#x2F;', $path).'")</script>', $this->shop))->toBeTrue()
        ->and(WebLine::in('<body>'.WebLine::code($other).'</body>', $this->shop))->toBeFalse()
        ->and(WebLine::in('<body>Hola</body>', $this->shop))->toBeFalse();
});

/** Una visita de esa web, como la manda el script. */
function lineVisit(object $test, Site $site, string $origin = 'https://mitienda.com', string $agent = 'Mozilla/5.0 (Windows NT 10.0) Chrome/143.0'): TestResponse
{
    $view = $test->envelope($site, 'page.viewed', ['page_type' => 'home'], ['schema_version' => 28, 'source' => ['type' => 'browser', 'platform' => 'web', 'sdk' => 'tracker/1.0.0'], 'identity' => ['anonymous_id' => (string) str()->uuid()]]);

    return $test->call('POST', '/v1/b', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => $origin, 'HTTP_USER_AGENT' => $agent, 'REMOTE_ADDR' => '181.50.3.4'], json_encode(['k' => $site->public_key, 'events' => [$view]]));
}

it('la primera visita la conecta sola, una sola vez, y lee la marca del negocio de su portada', function () {
    config(['igr.brand_kit.detect_on_connect' => true]);
    Queue::fake([DetectBrandKitJob::class]);
    $this->shop->forceFill(['status' => Site::STATUS_PENDING, 'connected_at' => null, 'script_seen_at' => null])->save();

    lineVisit($this, $this->shop)->assertStatus(202)->assertJsonPath('accepted', 1);
    lineVisit($this, $this->shop)->assertStatus(202);

    $shop = $this->shop->refresh();
    expect($shop->status)->toBe(Site::STATUS_CONNECTED)->and($shop->connected_at)->not->toBeNull()->and($shop->script_seen_at)->not->toBeNull()
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'site.connected')->count())->toBe(1);
    Queue::assertPushed(DetectBrandKitJob::class, 1);
});

it('mientras no se ha visto ya contesta sus widgets: así puede verse por primera vez', function () {
    $this->shop->forceFill(['status' => Site::STATUS_PENDING, 'connected_at' => null, 'script_seen_at' => null])->save();
    $this->withHeaders(['Origin' => 'https://mitienda.com'])->getJson('/p/'.$this->shop->public_key.'/widgets.json?page_type=home&path=/')
        ->assertOk()->assertHeader('Access-Control-Allow-Origin', 'https://mitienda.com');

    // Una web con el plugin a medio conectar no contesta: a esa la conecta el plugin.
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    $store->forceFill(['status' => Site::STATUS_PENDING])->save();
    $this->getJson('/p/'.$store->public_key.'/widgets.json')->assertNotFound();
});

it('no la conectan un robot, otra dirección ni un envío que no se entiende', function () {
    $this->shop->forceFill(['status' => Site::STATUS_PENDING, 'connected_at' => null, 'script_seen_at' => null])->save();

    lineVisit($this, $this->shop, agent: 'curl/8.5.0')->assertStatus(202);
    lineVisit($this, $this->shop, 'https://otra.com')->assertStatus(403);
    $this->call('POST', '/v1/b', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://mitienda.com', 'HTTP_USER_AGENT' => 'Mozilla/5.0'],
        json_encode(['k' => $this->shop->public_key, 'events' => [['event' => 'inventado']]]));

    expect($this->shop->refresh()->status)->toBe(Site::STATUS_PENDING)->and($this->shop->script_seen_at)->toBeNull();
});

it('si alguien la desconecta no vuelve sola porque el código siga en la página', function () {
    app(DisconnectSite::class)->handle($this->shop);
    lineVisit($this, $this->shop)->assertStatus(403);

    expect(app(SeeWebLine::class)->handle($this->shop->refresh()))->toBeFalse()->and($this->shop->refresh()->status)->toBe(Site::STATUS_DISCONNECTED);
});

it('anota que la vio, sin escribir en cada visita', function () {
    $see = app(SeeWebLine::class);
    $this->travel(20)->minutes();
    $see->handle($this->shop->refresh());
    $first = $this->shop->refresh()->script_seen_at;
    $this->travel(3)->minutes();
    $see->handle($this->shop);
    expect($this->shop->refresh()->script_seen_at?->equalTo($first))->toBeTrue();

    $this->travel(8)->minutes();
    $see->handle($this->shop);
    expect($this->shop->refresh()->script_seen_at?->greaterThan($first))->toBeTrue();

    // La que tiene el plugin no usa esto.
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    expect($see->handle($store))->toBeFalse()->and($store->refresh()->script_seen_at)->toBeNull();
});
