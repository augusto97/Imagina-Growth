<?php

declare(strict_types=1);

use App\Domain\Commerce\Support\CartRestoreLink;
use App\Domain\Sites\Actions\RotateSiteSecret;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities as Can;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Http\Controllers\Spa\Concerns\Presenters;
use App\Ingest\Schema\SchemaRegistry;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Qué puede cada web (0.95.0, docs/diseno/en-cualquier-web.md §3 y §5): una sola regla para las pantallas, las estrategias, el agente y los comandos. */
beforeEach(function () {
    $this->ws = $this->workspaceFor($this->userWith2fa());
    [$this->store] = $this->connectedSite($this->ws, 'tienda.co');
    [$this->corporate] = $this->connectedSite($this->ws, 'corporativa.co');
    $this->corporate->forceFill(['platform' => 'wordpress'])->save();
    $this->line = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
});

it('la línea de código da el chat, los formularios, las visitas y los productos del archivo, y nada de lo que necesita el plugin', function () {
    expect(Can::of($this->line))->toEqualCanonicalizing([Can::WIDGETS, Can::VISITS, Can::PRODUCT_FEED])
        ->and($this->line->can(Can::WIDGETS))->toBeTrue();
    foreach ([Can::ORDERS, Can::COUPONS, Can::LOYALTY, Can::PRODUCT_PAGE, Can::PUSH, Can::RESTOCK, Can::LIVE_STOCK, Can::OWN_FORMS, Can::COMMANDS] as $what) {
        expect($this->line->can($what))->toBeFalse($what);
    }
});

it('una web de WordPress sin tienda recibe comandos y lee sus formularios, pero no tiene pedidos ni cupones', function () {
    expect($this->corporate->can(Can::COMMANDS))->toBeTrue()->and($this->corporate->can(Can::OWN_FORMS))->toBeTrue()
        ->and($this->corporate->can(Can::ORDERS))->toBeFalse()->and($this->corporate->can(Can::COUPONS))->toBeFalse()
        ->and($this->corporate->can(Can::PRODUCT_FEED))->toBeTrue();
});

it('WooCommerce puede todo, y sus productos llegan de la tienda, no de un archivo', function () {
    expect(Can::of($this->store))->toEqualCanonicalizing(array_values(array_diff(Can::ALL, [Can::PRODUCT_FEED])));
});

it('manda cómo se conectó, no con qué está hecha: WooCommerce con la línea sigue sin pedidos', function () {
    $this->line->forceFill(['platform' => 'woocommerce'])->save();

    expect($this->line->can(Can::ORDERS))->toBeFalse()->and($this->line->can(Can::COMMANDS))->toBeFalse()->and($this->line->can(Can::WIDGETS))->toBeTrue();
});

it('las busca igual en la base de datos, con el modelo y sin él', function (string $what) {
    app(CurrentWorkspace::class)->run($this->ws, function () use ($what) {
        $all = [$this->store, $this->corporate, $this->line];
        $want = collect($all)->filter(fn (Site $s) => $s->can($what))->pluck('host')->all();

        expect(Site::query()->whereCan($what)->pluck('host')->all())->toEqualCanonicalizing($want);
        $table = DB::table('sites as s')->where('s.workspace_id', $this->ws->id);
        Can::only($table, $what, 's');
        expect($table->pluck('host')->all())->toEqualCanonicalizing($want);
        // El filtro no se come las demás condiciones de la consulta.
        expect(Site::query()->where('host', 'nadie.co')->whereCan($what)->count())->toBe(0);
    });
})->with(fn () => Can::ALL);

it('la tienda responde por el negocio antes que una web con la línea, aunque se haya conectado después', function () {
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $this->line->forceFill(['platform' => 'woocommerce', 'created_at' => now()->subYear()])->save();

        expect(Site::query()->mainSite()->value('host'))->toBe('tienda.co');
    });
});

it('a una web con la línea no se le manda ningún comando ni se le cree una firma', function () {
    Http::fake();
    $this->line->forceFill(['rest_url' => 'https://mitienda.com/wp-json/imagina-growth/v1/'])->save();

    expect(fn () => app(SendSiteCommand::class)->handle($this->line, 'stock.get'))->toThrow(SiteCommandRejected::class, 'mitienda.com');
    Http::assertNothingSent();
    expect($this->line->verificationSecrets())->toBe([]);
    // Ni con una clave que haya quedado guardada de cuando tenía el plugin.
    $this->line->forceFill(['secret' => 'sk_vieja', 'pending_secret' => 'sk_otra'])->save();
    expect($this->line->refresh()->verificationSecrets())->toBe([]);
});

it('sus eventos dicen que vienen de una web sin el plugin, y el contrato los acepta', function () {
    expect(Can::source($this->store))->toBe('woocommerce')->and(Can::source($this->corporate))->toBe('wordpress')->and(Can::source($this->line))->toBe('web');
    $event = $this->envelope($this->line, 'page.viewed', ['url' => 'https://mitienda.com/', 'title' => 'Inicio'], [
        'schema_version' => SchemaRegistry::VERSION, 'identity' => ['anonymous_id' => 'a_01HX0000000000000000000000'],
        'source' => ['type' => 'browser', 'platform' => 'web', 'sdk' => 'tracker/0.1.0'],
    ]);

    expect(app(SchemaRegistry::class)->validateEnvelope(json_decode((string) json_encode($event))))->toBeNull();
});

it('una web que vende habla de productos aunque no nos mande sus pedidos', function () {
    expect(Can::sells($this->line))->toBeTrue()->and(Can::sells($this->store))->toBeTrue()->and(Can::sells($this->corporate))->toBeFalse()
        ->and(Can::sells($this->line->forceFill(['platform' => 'webflow'])))->toBeFalse();
});

it('el panel sabe cómo se conectó y qué puede', function () {
    expect(Presenters::site($this->line))->toMatchArray(['platform' => 'shopify', 'install' => 'script', 'can' => Can::of($this->line)])
        ->and(Presenters::site($this->store))->toMatchArray(['platform' => 'woocommerce', 'install' => 'plugin']);
});

it('no se le cambia una clave que no tiene ni se le arma un carrito', function () {
    Http::fake();

    expect(fn () => app(RotateSiteSecret::class)->handle($this->line))->toThrow(SiteCommandRejected::class);
    expect($this->line->refresh()->pending_secret)->toBeNull()
        ->and(CartRestoreLink::forItems($this->line, [['product_id' => '88']]))->toBeNull()
        ->and(CartRestoreLink::forItems($this->store, [['product_id' => '88']]))->toContain('igr_cart=');
    Http::assertNothingSent();
});

it('si después instala el plugin, es la misma web con su historial y ya puede todo', function () {
    $owner = $this->userWith2fa();
    $this->ws->users()->attach($owner->id, ['role' => 'owner']);
    $code = $this->actingAs($owner)->postJson("/api/w/{$this->ws->publicId()}/sites/connect-codes", [
        'site_url' => 'https://mitienda.com', 'nonce' => str_repeat('a1', 16), 'return_url' => 'https://mitienda.com/wp-admin/', 'platform' => 'woocommerce', 'name' => 'Mi tienda',
    ])->assertCreated()->json('code');
    $keys = $this->postJson('/api/connect/exchange', [
        'code' => $code, 'nonce' => str_repeat('a1', 16), 'site_url' => 'https://mitienda.com', 'rest_url' => 'https://mitienda.com/wp-json/imagina-growth/v1/', 'platform' => 'woocommerce',
        'plugin_version' => '0.1.30', 'wp_version' => '6.8.1', 'wc_version' => '9.5.0', 'php_version' => '8.3.6', 'timezone' => 'America/Bogota', 'currency' => 'COP', 'capabilities' => [],
    ])->assertOk()->json();

    $site = $this->line->refresh();
    expect($keys['site_id'])->toBe($site->publicId())->and($site->install)->toBe('plugin')->and($site->can(Can::ORDERS))->toBeTrue()
        ->and($site->verificationSecrets())->toBe([$keys['secret']]);
});
