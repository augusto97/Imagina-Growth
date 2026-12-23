<?php

/**
 * Reconectar una tienda que cambió de dirección (0.84.0, S37 de la auditoría; docs/api-connector.md §3.3): antes el dominio
 * nuevo creaba otra tienda, importaba la historia otra vez y las ventas salían dobles. Ahora se pregunta si es la misma y el
 * mismo sitio sigue en la dirección nueva.
 */

use App\Domain\Commerce\Models\Order;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->useIngestInfrastructure();
    Http::fake(['*/wp-json/*' => Http::response(['ok' => true, 'data' => []]), 'https://*' => Http::response('', 404)]);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->url = "/api/w/{$this->ws->publicId()}/sites";
});

/** El canje que hace el plugin desde `$url`. */
function movedExchange($test, string $code, string $url, array $extra = [])
{
    return $test->postJson('/api/connect/exchange', $extra + [
        'code' => $code, 'site_url' => $url, 'rest_url' => $url.'/wp-json/imagina-growth/v1/', 'platform' => 'woocommerce', 'name' => 'Pinturas La 14',
        'plugin_version' => '0.1.29', 'wp_version' => '6.8.1', 'wc_version' => '9.5.0', 'php_version' => '8.3.6', 'timezone' => 'America/Bogota', 'currency' => 'COP', 'capabilities' => ['hpos' => true],
    ]);
}

function movedCode($test, array $body = []): string
{
    return (string) $test->actingAs($test->owner)->postJson("{$test->url}/connect-codes", $body)->assertCreated()->json('code');
}

function movedIn($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

it('con la misma tienda en otra dirección sigue el mismo sitio, sin ventas dobles', function () {
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot()])])->assertStatus(202);
    $this->runWorker();

    // La pantalla pregunta: hay otra tienda en este negocio y no es esta dirección.
    $this->actingAs($this->owner)->getJson("{$this->url}/connect-options?site_url=".urlencode('https://nuevatienda.co'))->assertOk()
        ->assertJsonPath('known', false)->assertJsonPath('candidates.0.id', $this->site->publicId())->assertJsonPath('candidates.0.address', 'tienda.co')
        ->assertJsonPath('candidates.0.orders', 1);

    $code = movedCode($this, ['site_url' => 'https://nuevatienda.co', 'same_as' => $this->site->publicId()]);
    $keys = movedExchange($this, $code, 'https://nuevatienda.co')->assertOk()->json();
    expect($keys['site_id'])->toBe($this->site->publicId())->and(Site::withoutWorkspaceScope()->count())->toBe(1);
    $site = $this->site->fresh();
    expect($site->host)->toBe('nuevatienda.co')->and($site->domains)->toBe(['nuevatienda.co', 'www.nuevatienda.co'])->and($site->public_key)->toBe($this->site->public_key)
        ->and(movedIn($this, fn () => SiteAddress::query()->where('address', 'tienda.co')->value('status')))->toBe('former');

    // El plugin importa la historia desde la dirección nueva: el mismo pedido, una sola venta.
    $this->withHeader('User-Agent', 'ImaginaGrowthConnector/0.1.30; https://nuevatienda.co')
        ->postSigned($site, $keys['secret'], [$this->envelope($site, 'order.paid', ['order' => $this->orderSnapshot()])])->assertStatus(202)->assertJsonMissingPath('address');
    $this->runWorker();
    expect(movedIn($this, fn () => Order::query()->count()))->toBe(1);
    $this->actingAs($this->owner)->getJson('/api/w/'.$this->ws->publicId().'/audit-logs')->assertOk()->assertJsonPath('data.0.label', 'Cambió la dirección de una tienda');
});

it('si es otra tienda, se crea aparte, aunque esté en una carpeta del mismo dominio', function () {
    $code = movedCode($this, ['site_url' => 'https://tienda.co/staging', 'same_as' => 'new']);
    $keys = movedExchange($this, $code, 'https://tienda.co/staging')->assertOk()->json();
    expect($keys['site_id'])->not->toBe($this->site->publicId())
        ->and(Site::withoutWorkspaceScope()->count())->toBe(2)
        ->and($this->site->fresh()->secret)->toBe($this->secret)->and($this->site->fresh()->url)->toBe('https://tienda.co');

    // La otra se puede volver a conectar sin tocar la primera.
    $again = movedExchange($this, movedCode($this), 'https://tienda.co/staging')->assertOk()->json('site_id');
    expect($again)->toBe($keys['site_id'])->and(Site::withoutWorkspaceScope()->count())->toBe(2);
});

it('la misma dirección se reconecta sin preguntar, también con www, http o el idioma', function (string $url) {
    $this->actingAs($this->owner)->getJson("{$this->url}/connect-options?site_url=".urlencode($url))->assertOk()->assertJsonPath('known', true)->assertJsonPath('candidates', []);
    // Aunque el código diga otra cosa: la dirección ya es de esa tienda.
    [$other] = $this->connectedSite($this->ws, 'otra.co');
    $code = movedCode($this, ['same_as' => $other->publicId()]);
    expect(movedExchange($this, $code, $url)->assertOk()->json('site_id'))->toBe($this->site->publicId())
        ->and($other->fresh()->host)->toBe('otra.co');
})->with(['https://tienda.co', 'https://www.tienda.co', 'https://tienda.co/en']);

it('al conectar con un código también se pregunta y se ofrecen las tiendas que quitaste', function () {
    $this->actingAs($this->owner)->deleteJson("{$this->url}/{$this->site->publicId()}")->assertOk();
    $this->getJson("{$this->url}/connect-options")->assertOk()->assertJsonPath('known', false)
        ->assertJsonPath('candidates.0.id', $this->site->publicId())->assertJsonPath('candidates.0.removed', true);

    $keys = movedExchange($this, movedCode($this, ['same_as' => $this->site->publicId()]), 'https://nuevatienda.co')->assertOk()->json();
    expect($keys['site_id'])->toBe($this->site->publicId())->and($this->site->fresh()->getAttribute('removed_at'))->toBeNull()->and($this->site->fresh()->status)->toBe('connected');
});

it('lo que había llegado desde la dirección nueva se aplica al reconectar', function () {
    $this->withHeader('User-Agent', 'ImaginaGrowthConnector/0.1.29; https://nuevatienda.co')
        ->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot()])])->assertJsonPath('address', 'pending');
    movedExchange($this, movedCode($this, ['same_as' => $this->site->publicId()]), 'https://nuevatienda.co')->assertOk();
    $this->runWorker();
    expect(movedIn($this, fn () => Order::query()->count()))->toBe(1)->and(DB::table('site_held_batches')->count())->toBe(0)
        ->and(movedIn($this, fn () => SiteAddress::query()->where('address', 'nuevatienda.co')->value('status')))->toBe('current');
});

it('si se conecta como otra tienda, lo que esperaba con las claves de la primera se borra', function () {
    $this->withHeader('User-Agent', 'ImaginaGrowthConnector/0.1.29; https://otra.co')
        ->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot()])])->assertJsonPath('address', 'pending');
    movedExchange($this, movedCode($this, ['same_as' => 'new']), 'https://otra.co')->assertOk();
    expect(DB::table('site_held_batches')->count())->toBe(0)->and(movedIn($this, fn () => SiteAddress::query()->value('status')))->toBe('copy')
        ->and(movedIn($this, fn () => Order::query()->count()))->toBe(0);
});

it('no se puede reemplazar una tienda de otro negocio ni una que no existe', function () {
    $stranger = $this->userWith2fa();
    [$foreign] = $this->connectedSite($this->workspaceFor($stranger, name: 'Ajeno'), 'ajena.co');
    $this->actingAs($this->owner)->postJson("{$this->url}/connect-codes", ['same_as' => $foreign->publicId()])->assertUnprocessable()->assertJsonValidationErrors('same_as');
    $this->actingAs($this->owner)->postJson("{$this->url}/connect-codes", ['same_as' => 'cualquiera'])->assertUnprocessable();
});
