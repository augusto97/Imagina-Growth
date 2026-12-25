<?php

use App\Domain\Sites\Actions\DisconnectSite;
use App\Domain\Sites\Actions\RemoveSite;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Sales\SiteSales;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Web\ConnectWeb;
use App\Domain\Sites\Web\WebAddress;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Net\HostResolver;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\WebPages;

/*
 * Conectar una web que no es de WordPress (0.95.0, docs/diseno/en-cualquier-web.md §2): la dirección, con qué está hecha y la línea de código. Las
 * páginas son las de `tests/fixtures/webs` (`Tests\Support\WebPages`).
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Ropa Demo');
    $this->actingAs($this->owner);
    $this->base = '/api/w/'.$this->ws->publicId();
    $this->look = fn (string $text) => $this->postJson($this->base.'/sites/web/look', ['address' => $text]);
    $this->connect = fn (string $url, string $platform = 'other', array $more = []) => $this->postJson($this->base.'/sites/web', ['address' => $url, 'platform' => $platform] + $more);
});

it('de la dirección saca con qué está hecha, sin pedir nada más', function () {
    Http::fake(['https://mitienda.com' => WebPages::fake('shopify')]);

    ($this->look)('MiTienda.com/products/camiseta?x=1')->assertOk()
        ->assertJsonPath('web.address', 'mitienda.com')->assertJsonPath('web.url', 'https://mitienda.com')->assertJsonPath('web.platform', 'shopify')
        ->assertJsonPath('web.reading', null)->assertJsonPath('web.problem', null)->assertJsonPath('web.known', null);
    // Mirar no conecta nada.
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => Site::query()->count()))->toBe(0);
});

it('dice por qué una red social o una tienda ajena no se puede y no abre nada', function () {
    Http::fake();
    ($this->look)('https://www.instagram.com/mitienda')->assertOk()->assertJsonPath('web.problem', 'social')->assertJsonPath('web.where', 'Instagram')->assertJsonPath('web.url', null);
    ($this->look)('ventas@mitienda.com')->assertJsonPath('web.problem', 'email')->assertJsonPath('web.suggestion', 'mitienda.com');
    ($this->look)('')->assertStatus(422);
    Http::assertNothingSent();
});

it('si lleva a otra dirección usa esa y lo dice; si lleva a una red social, lo explica', function () {
    Http::fake([
        'https://corta.co' => Http::response('', 301, ['Location' => 'https://www.mitienda.com/inicio']),
        'https://www.mitienda.com/inicio' => WebPages::fake('shopify'),
        'https://mimarca.co' => Http::response('', 302, ['Location' => 'https://www.instagram.com/mimarca']),
    ]);

    ($this->look)('corta.co')->assertOk()->assertJsonPath('web.url', 'https://www.mitienda.com')->assertJsonPath('web.redirected_from', 'corta.co')->assertJsonPath('web.platform', 'shopify');
    // Con `www` o sin él es la misma: no se cuenta como otra.
    Http::fake(['https://otra.com' => Http::response('', 301, ['Location' => 'https://www.otra.com/']), 'https://www.otra.com/' => WebPages::fake('wix')]);
    ($this->look)('otra.com')->assertJsonPath('web.url', 'https://www.otra.com')->assertJsonPath('web.redirected_from', null);
    ($this->look)('mimarca.co')->assertJsonPath('web.problem', 'social')->assertJsonPath('web.where', 'Instagram')->assertJsonPath('web.redirected_from', 'mimarca.co');
});

it('lo que no se puede leer se dice y se sigue eligiendo de la lista', function (Closure $fake, string $reading, ?string $platform = null) {
    Http::fake(['*' => $fake()]);

    ($this->look)('mitienda.com')->assertOk()->assertJsonPath('web.reading', $reading)->assertJsonPath('web.platform', $platform)->assertJsonPath('web.url', 'https://mitienda.com');
})->with([
    'un firewall' => [fn () => WebPages::fake('firewall'), 'blocked'],
    'no responde a tiempo' => [fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out'), 'timeout'],
    'no abre' => [fn () => fn () => throw new ConnectionException('cURL error 7: Failed to connect'), 'unreachable'],
    'el servidor falla' => [fn () => Http::response('Error', 500), 'http_error'],
    'da vueltas' => [fn () => Http::response('', 302, ['Location' => 'https://mitienda.com/otra-vez']), 'http_error'],
    'una tienda de Shopify que no ha abierto' => [fn () => WebPages::fake('shopify-sin-abrir'), 'password', 'shopify'],
]);

it('si no abre sin www, prueba con www y al revés, y con http si no tiene candado', function () {
    Http::fake([
        'https://soloconwww.com' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host'),
        'https://www.soloconwww.com' => WebPages::fake('webflow'),
    ]);
    ($this->look)('soloconwww.com')->assertJsonPath('web.url', 'https://www.soloconwww.com')->assertJsonPath('web.platform', 'webflow')->assertJsonPath('web.redirected_from', null);

    Http::fake([
        'https://*sincandado.com' => fn () => throw new ConnectionException('cURL error 60: SSL certificate problem'),
        'http://sincandado.com' => WebPages::fake('a-la-medida'),
    ]);
    ($this->look)('sincandado.com')->assertJsonPath('web.url', 'http://sincandado.com')->assertJsonPath('web.platform', null)->assertJsonPath('web.reading', null);
});

it('no abre direcciones internas, aunque el dominio apunte a una', function () {
    config(['igr.webhooks.allow_private_urls' => false]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return str_ends_with($host, 'interna.com') ? ['10.0.0.8'] : (str_ends_with($host, 'publica.com') ? ['93.184.216.34'] : []);
        }
    });
    Http::fake(['https://publica.com*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data'])]);

    ($this->look)('interna.com')->assertOk()->assertJsonPath('web.reading', 'unreachable')->assertJsonPath('web.platform', null);
    ($this->look)('noexiste.com')->assertJsonPath('web.reading', 'not_found');
    ($this->look)('publica.com')->assertJsonPath('web.reading', 'http_error');
    Http::assertSent(fn (ClientRequest $r) => ! str_contains($r->url(), '169.254'));
});

it('la crea pendiente, con sus direcciones con y sin www, y sin una clave que no usa', function () {
    ($this->connect)('https://www.MiTienda.com/inicio', 'shopify')->assertCreated()
        ->assertJsonPath('site.platform', 'shopify')->assertJsonPath('site.install', 'script')->assertJsonPath('site.status', 'pending')->assertJsonPath('site.web.via', 'code');

    $site = app(CurrentWorkspace::class)->run($this->ws, fn () => Site::query()->sole());
    expect($site->url)->toBe('https://www.mitienda.com')->and($site->host)->toBe('mitienda.com')->and($site->domains)->toBe(['mitienda.com', 'www.mitienda.com'])
        ->and($site->secret)->toBeNull()->and($site->connected_at)->toBeNull()->and($site->public_key)->toStartWith('pk_')
        ->and($site->timezone)->toBe($this->ws->timezone)->and($site->currency)->toBe($this->ws->currency)
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'site.web_added')->count())->toBe(1);
});

it('dos veces la misma, aunque sea a la vez, es una sola', function () {
    $first = ($this->connect)('mitienda.com', 'wix')->assertCreated()->json('site.id');
    $again = ($this->connect)('https://www.mitienda.com/contacto', 'webflow')->assertOk()->json('site');

    // La segunda lleva a la que ya está y no le cambia nada.
    expect($again['id'])->toBe($first)->and($again['platform'])->toBe('wix')
        ->and(DB::table('sites')->where('workspace_id', $this->ws->id)->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'site.web_added')->count())->toBe(1);
    ($this->look)('mitienda.com')->assertJsonPath('web.known.id', $first)->assertJsonPath('web.known.status', 'pending');

    // Con el candado en la fila del negocio, la otra petición la encuentra.
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        app(ConnectWeb::class)->handle($this->ws, WebAddress::read('nueva.com'), 'other');
        expect(implode("\n", $queries))->toMatch('/from `workspaces`.*for update/');
    });
});

it('la misma dirección en otro negocio ni se dice ni se impide', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $this->scriptSite($other, 'mitienda.com', 'shopify');
    Http::fake(['*' => WebPages::fake('shopify')]);

    ($this->look)('mitienda.com')->assertJsonPath('web.known', null);
    ($this->connect)('mitienda.com', 'shopify')->assertCreated();
    expect(DB::table('sites')->where('host', 'mitienda.com')->count())->toBe(2);
});

it('la que se quitó vuelve con la misma clave y su historial', function () {
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    app(CurrentWorkspace::class)->run($this->ws, function () use ($site) {
        app(RemoveSite::class)->handle($site, SiteSales::ALL);
        expect($site->refresh()->secret)->toBeNull();
    });
    Http::fake(['*' => WebPages::fake('shopify')]);
    ($this->look)('mitienda.com')->assertJsonPath('web.known.id', $site->publicId())->assertJsonPath('web.known.removed', true);

    ($this->connect)('mitienda.com', 'webflow')->assertOk()->assertJsonPath('site.id', $site->publicId())->assertJsonPath('site.status', 'pending')->assertJsonPath('site.platform', 'webflow');
    $back = $site->refresh();
    expect($back->removed_at)->toBeNull()->and($back->public_key)->toBe($site->public_key)->and($back->sales_excluded)->toBeNull()->and($back->status)->toBe(Site::STATUS_PENDING)
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'site.web_restored')->count())->toBe(1);
});

it('la desconectada también se vuelve a conectar desde su dirección', function () {
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'wix');
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(DisconnectSite::class)->handle($site));

    ($this->connect)('mitienda.com', 'wix')->assertOk()->assertJsonPath('site.status', 'pending');
    expect($site->refresh()->script_seen_at)->toBeNull();
});

it('una tienda de WordPress que ahora está en Shopify sigue siendo la misma, con sus pedidos', function () {
    [$store] = $this->connectedSite($this->ws, 'mitienda.com');
    $store->forceFill(['last_seen_at' => now()->subHours(30), 'health' => ['outbox_dead' => 3], 'alerts' => ['silent' => ['at' => now()->toIso8601String()]], 'backfill_state' => ['status' => 'running'], 'status' => Site::STATUS_DEGRADED])->save();
    Http::fake(['*' => WebPages::fake('shopify')]);
    ($this->look)('mitienda.com')->assertJsonPath('web.known.install', 'plugin')->assertJsonPath('web.known.can_switch', true);

    ($this->connect)('mitienda.com', 'shopify')->assertOk()->assertJsonPath('site.id', $store->publicId())->assertJsonPath('site.install', 'script');
    $store->refresh();
    expect($store->can(SiteCapabilities::ORDERS))->toBeFalse()->and($store->secret)->toBeNull()->and($store->rest_url)->toBeNull()->and($store->health)->toBeNull()
        ->and($store->alerts)->toBeNull()->and($store->backfill_state)->toBeNull()->and($store->status)->toBe(Site::STATUS_PENDING)
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'site.web_switched')->count())->toBe(1);
});

it('una que tiene el plugin funcionando no se cambia por la línea', function () {
    [$store, $secret] = $this->connectedSite($this->ws, 'mitienda.com');
    $store->forceFill(['last_seen_at' => now()->subHour()])->save();
    Http::fake(['*' => WebPages::fake('woocommerce')]);
    ($this->look)('mitienda.com')->assertJsonPath('web.known.can_switch', false);

    ($this->connect)('mitienda.com', 'woocommerce')->assertOk()->assertJsonPath('site.install', 'plugin')->assertJsonPath('site.status', 'connected');
    expect($store->refresh()->secret)->toBe($secret);
});

it('no se conecta una dirección que no es una web ni una plataforma que no existe', function () {
    ($this->connect)('instagram.com/mitienda', 'other')->assertStatus(422)->assertJsonValidationErrors('address');
    ($this->connect)('mitienda.com', 'inventada')->assertStatus(422)->assertJsonValidationErrors('platform');
    ($this->connect)('mitienda.com', 'other', ['via' => 'paloma'])->assertStatus(422)->assertJsonValidationErrors('via');
    expect(DB::table('sites')->count())->toBe(0);
});

it('un WordPress donde no se pueden instalar plugins entra con la línea y sigue siendo WordPress', function () {
    ($this->connect)('pinturas.com', 'woocommerce', ['via' => 'tag_manager'])->assertCreated()->assertJsonPath('site.platform', 'woocommerce')->assertJsonPath('site.install', 'script')
        ->assertJsonPath('site.web.via', 'tag_manager')->assertJsonPath('site.can', ['widgets', 'visits', 'product_feed']);
});

it('la plataforma se puede cambiar cuando se quiera, y solo en las que tienen la línea', function () {
    $id = ($this->connect)('mitienda.com', 'wix')->json('site.id');

    $this->putJson($this->base.'/sites/'.$id.'/web', ['platform' => 'shopify', 'via' => 'tag_manager'])->assertOk()->assertJsonPath('site.platform', 'shopify')->assertJsonPath('site.web.via', 'tag_manager');
    $this->putJson($this->base.'/sites/'.$id.'/web', ['platform' => 'shopify', 'via' => 'tag_manager'])->assertOk();
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'site.web_changed')->count())->toBe(1);

    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    $this->putJson($this->base.'/sites/'.$store->publicId().'/web', ['platform' => 'shopify'])->assertNotFound();
});

it('quien no administra la web ve cuál es, y no conecta ni cambia nada', function () {
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'wix');
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent));
    Http::fake();

    ($this->look)('otra.com')->assertForbidden();
    ($this->connect)('otra.com')->assertForbidden();
    $this->putJson($this->base.'/sites/'.$site->publicId().'/web', ['platform' => 'shopify'])->assertForbidden();
    Http::assertNothingSent();
});

it('la pantalla trae el código, los pasos y lo que funciona', function () {
    $id = ($this->connect)('consultorio.com', 'wix')->json('site.id');
    $web = $this->getJson($this->base.'/sites/'.$id)->assertOk()->json('site.web');

    $site = app(CurrentWorkspace::class)->run($this->ws, fn () => Site::query()->sole());
    expect($web['code'])->toContain('/p/'.$site->public_key.'/web.js')
        ->and($web['guides'])->toHaveKeys(['wix', 'shopify', 'tiendanube', 'webflow', 'squarespace', 'other', 'tag_manager'])
        ->and($web['guides']['wix']['before'][0])->toContain('dominio')
        ->and($web['guides']['wix']['steps'])->toHaveCount(4)
        ->and($web['line'])->toMatchArray(['state' => 'pending', 'visit_at' => null, 'checked_at' => null, 'check' => null])
        ->and($web['works'])->toContain('widgets', 'visits')
        ->and($web['works'])->not->toContain('commands')
        ->and($web['missing'])->not->toContain('commands')
        ->and($web['link'])->toBeNull()
        // La salud de una web sin pegar el código: falta pegarlo, y nada de versiones ni de pedidos.
        ->and($this->getJson($this->base.'/sites/'.$id)->json('site.health_status.causes.0.key'))->toBe('line_missing');
});

it('guarda una sola ficha de la línea por web, y se va con ella', function () {
    $id = ($this->connect)('mitienda.com', 'wix')->json('site.id');
    $this->getJson($this->base.'/sites/'.$id)->assertOk();
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $site = Site::query()->sole();
        expect(WebInstall::for($site)->id)->toBe(WebInstall::for($site)->id)->and(WebInstall::query()->count())->toBe(1);
        $site->delete();
        expect(WebInstall::query()->count())->toBe(0);
    });
});
