<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\Product;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Sites\Mail\SiteAlertMail;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
 * S36 (0.84.0): una copia de prueba de la tienda sale con las claves de la real y sigue enviando. Lo que llega desde otra
 * dirección (el `User-Agent` del plugin la trae desde la 0.1.0) no se aplica: se guarda aparte y se le pregunta al dueño.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.29', 'last_seen_at' => now()->subHours(2)])->save();
});

/** Un lote firmado desde esa dirección, como lo manda el plugin. */
function fromAddress($test, ?string $url, array $events, string $version = '0.1.29')
{
    $agent = $url === null ? 'WordPress/6.8; https://proxy.local' : "ImaginaGrowthConnector/{$version}; {$url}";

    return $test->withHeader('User-Agent', $agent)->postSigned($test->site->fresh(), $test->secret, $events);
}

function addressProduct($test, string $id, string $price, string $host = 'tienda.co'): array
{
    return $test->envelope($test->site, 'catalog.product_upserted', [
        'product_id' => $id, 'type' => 'simple', 'name' => 'Pintura '.$id, 'permalink' => "https://{$host}/p/{$id}", 'price' => $price,
        'stock_status' => 'instock', 'status' => 'publish', 'category_ids' => [], 'hash' => substr(hash('sha256', $host.$id.$price), 0, 16),
    ]);
}

function addressInWs($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

it('una copia de prueba no cambia el catálogo ni los pedidos de la tienda real', function () {
    fromAddress($this, 'https://tienda.co', [
        addressProduct($this, '88', '150000.00'), addressProduct($this, '91', '30000.00'),
        $this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot()]),
    ])->assertStatus(202)->assertJsonPath('accepted', 3)->assertJsonMissingPath('address');
    $this->runWorker();
    $seen = Site::withoutWorkspaceScope()->whereKey($this->site->id)->value('last_seen_at');

    $this->travel(1)->hours();
    fromAddress($this, 'https://staging.tienda.co', [
        addressProduct($this, '88', '1000.00', 'staging.tienda.co'),
        $this->envelope($this->site, 'catalog.product_deleted', ['product_id' => '91']),
        $this->envelope($this->site, 'order.status_changed', ['order_id' => '1234', 'from' => 'processing', 'to' => 'trash']),
    ])->assertStatus(202)->assertJsonPath('address', 'pending');
    $this->runWorker();

    addressInWs($this, function () {
        expect((string) Product::query()->where('external_id', '88')->value('price'))->toBe('150000.00')
            ->and(Product::query()->where('external_id', '88')->value('permalink'))->toBe('https://tienda.co/p/88')
            ->and(Product::query()->where('external_id', '91')->value('deleted_at'))->toBeNull()
            ->and(Order::query()->where('external_id', '1234')->firstOrFail()->is_paid)->toBeTrue();
    });
    // La tienda real no «dio señales de vida» porque la copia haya enviado.
    expect((string) Site::withoutWorkspaceScope()->whereKey($this->site->id)->value('last_seen_at'))->toBe((string) $seen);
    // Lo de la copia queda aparte, sin leerse a simple vista.
    $held = DB::table('site_held_batches')->where('site_id', $this->site->id)->get();
    expect($held)->toHaveCount(1)->and((int) $held[0]->events)->toBe(3)->and((string) $held[0]->payload)->not->toContain('staging');
});

it('no confunde a la tienda con una copia', function (string $url) {
    fromAddress($this, $url, [addressProduct($this, '88', '150000.00')])->assertStatus(202)->assertJsonPath('accepted', 1)->assertJsonMissingPath('address');
    $this->runWorker();
    expect(addressInWs($this, fn () => Product::query()->count()))->toBe(1)
        ->and(DB::table('site_addresses')->count())->toBe(0);
})->with([
    'la misma' => ['https://tienda.co'], 'con www' => ['https://www.tienda.co'], 'sin candado' => ['http://tienda.co/'],
    'con el puerto de siempre' => ['https://tienda.co:443'], 'en mayúsculas' => ['https://Tienda.CO'],
    'un idioma en la carpeta' => ['https://tienda.co/en'], 'un idioma con país' => ['https://tienda.co/pt-br/'],
    'un idioma en el subdominio' => ['https://en.tienda.co'], 'un idioma en la consulta' => ['https://tienda.co/?lang=en'],
]);

it('si un cortafuegos quita o cambia la dirección, sigue como siempre', function (?string $agent) {
    $this->withHeader('User-Agent', (string) $agent)->postSigned($this->site, $this->secret, [addressProduct($this, '88', '150000.00')])
        ->assertStatus(202)->assertJsonMissingPath('address');
    $this->runWorker();
    expect(addressInWs($this, fn () => Product::query()->count()))->toBe(1);
})->with(['vacía' => [''], 'la del cortafuegos' => ['Mozilla/5.0 (compatible; WAF)'], 'sin dirección' => ['ImaginaGrowthConnector/0.1.29; '], 'dañada' => ['ImaginaGrowthConnector/0.1.29; https://']]);

it('otra carpeta, otro subdominio, otro dominio u otro puerto se preguntan', function (string $url) {
    fromAddress($this, $url, [addressProduct($this, '88', '1000.00')])->assertStatus(202)->assertJsonPath('address', 'pending');
    $this->runWorker();
    expect(addressInWs($this, fn () => Product::query()->count()))->toBe(0);
})->with([['https://tienda.co/staging'], ['https://staging.tienda.co'], ['https://nuevatienda.co'], ['http://localhost:8080'], ['http://192.168.1.20/tienda'], ['https://tienda.co:8443']]);

/** Lo que el plugin responde a cada orden, y a qué dirección se la mandó el hub. */
function addressCommands(): array
{
    return Http::recorded(fn ($request) => str_contains($request->url(), '/wp-json/'))->map(fn ($pair) => [($pair[0]->data()['command'] ?? null), $pair[0]->url(), $pair[0]->data()['args'] ?? []])->values()->all();
}

function addressRow($test, ?string $address = null): SiteAddress
{
    return addressInWs($test, fn () => SiteAddress::query()->when($address !== null, fn ($q) => $q->where('address', $address))->firstOrFail());
}

function decideAddress($test, string $answer, ?SiteAddress $row = null)
{
    $row ??= addressRow($test);

    return $test->actingAs($test->owner)->putJson("/api/w/{$test->ws->publicId()}/sites/{$test->site->publicId()}/addresses/{$row->publicId()}", ['answer' => $answer]);
}

it('le pregunta al dueño una sola vez, en la app y por correo', function () {
    Mail::fake();
    fromAddress($this, 'https://staging.tienda.co', [addressProduct($this, '88', '1000.00')]);
    fromAddress($this, 'https://staging.tienda.co', [addressProduct($this, '91', '1000.00')]);

    Mail::assertSentCount(1);
    Mail::assertSent(SiteAlertMail::class, function (SiteAlertMail $mail) {
        $html = $mail->render();

        return $mail->hasTo($this->owner->email) && str_contains($html, 'staging.tienda.co') && str_contains($html, 'copia de prueba')
            && str_contains($html, '/sitios/'.$this->site->publicId());
    });
    $notices = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/notices")->assertOk()->json('data');
    expect(collect($notices)->where('kind', 'connection.alert'))->toHaveCount(1);

    $row = addressRow($this);
    expect($row->held_events)->toBe(2)->and($row->held_bytes)->toBeGreaterThan(0)->and($row->alerted_at)->not->toBeNull();
    $site = $this->getJson("/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}")->assertOk()
        ->assertJsonPath('site.addresses.0.address', 'staging.tienda.co')->assertJsonPath('site.addresses.0.status', 'pending')
        ->assertJsonPath('site.addresses.0.held_events', 2)->assertJsonPath('site.addresses.0.suggestion', 'copy');
    expect(collect($site->json('site.health_status.causes'))->pluck('key'))->toContain('address_pending');
});

it('no dice que parece una copia si la tienda ya dejó de enviar', function () {
    $hint = fn () => $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}")->assertOk();
    fromAddress($this, 'https://pinturas-nuevas.co', [addressProduct($this, '88', '1000.00')]);
    $this->travel(4)->hours();
    fromAddress($this, 'https://tienda.co', [addressProduct($this, '88', '1000.00')]);
    fromAddress($this, 'https://pinturas-nuevas.co', [addressProduct($this, '91', '1000.00')]);
    $hint()->assertJsonPath('site.addresses.0.suggestion', 'copy')->assertJsonPath('site.addresses.0.reason', 'store_sends');

    // La salud ya dice «Tu sitio envía sus datos desde otra dirección»: la pregunta no puede decir a la vez que sigue enviando.
    $this->travel(4)->hours();
    fromAddress($this, 'https://pinturas-nuevas.co', [addressProduct($this, '92', '1000.00')]);
    $after = $hint()->assertJsonPath('site.addresses.0.suggestion', null)->assertJsonPath('site.addresses.0.reason', null);
    expect(collect($after->json('site.health_status.causes'))->pluck('key')->all())->toBe(['address_instead']);
});

it('tampoco justo después de actualizar, cuando «vista por última vez» empieza en hoy', function () {
    fromAddress($this, 'https://pinturas-nuevas.co', [addressProduct($this, '88', '1000.00')]);
    // Lo que deja la migración en un sitio que ya existía: su dirección «vista» ahora, aunque lleve un día sin enviar nada.
    $this->site->fresh()->forceFill(['last_seen_at' => now()->subDay(), 'address_seen_at' => now()->addHours(3)])->save();
    $this->travel(4)->hours();
    fromAddress($this, 'https://pinturas-nuevas.co', [addressProduct($this, '91', '1000.00')]);
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}")->assertOk()
        ->assertJsonPath('site.addresses.0.reason', 'store_stopped')->assertJsonPath('site.addresses.0.suggestion', 'moved');
});

it('desde otra dirección no se leen los ajustes como propios ni se cambia nada más', function () {
    $from = fn (string $url) => $this->withHeader('User-Agent', "ImaginaGrowthConnector/0.1.30; {$url}");
    $from('https://tienda.co')->signedJson('GET', '/v1/s/config?plugin_version=0.1.29', $this->site, $this->secret)->assertOk()->assertJsonPath('address.status', 'ok');

    $from('https://staging.tienda.co')->signedJson('GET', '/v1/s/config?plugin_version=0.1.30', $this->site, $this->secret)->assertOk()
        ->assertJsonPath('address.status', 'pending')->assertJsonPath('address.url', 'https://tienda.co')
        ->assertJsonPath('address.answer_url', rtrim((string) config('app.url'), '/').'/w/'.$this->ws->publicId().'/sitios/'.$this->site->publicId());
    expect($this->site->fresh()->getAttribute('plugin_version'))->toBe('0.1.29');

    // Nada que escriba: ni el avance de la importación, ni un borrado de datos personales, ni el saldo de un cliente.
    foreach ([['PUT', '/v1/s/backfill', ['status' => 'running']], ['POST', '/v1/s/privacy/requests', ['kind' => 'delete', 'email' => 'ana@ejemplo.com']],
        ['POST', '/v1/s/wallet/redeem', ['customer_ref' => 'wc:7', 'cart_total' => '1000.00', 'currency' => 'COP']], ['GET', '/v1/s/catalog/hashes?type=product', null]] as [$method, $path, $body]) {
        $from('https://staging.tienda.co')->signedJson($method, $path, $this->site, $this->secret, $body)
            ->assertStatus(503)->assertHeader('Retry-After')->assertJsonPath('error', 'address_pending');
    }
    expect($this->site->fresh()->backfill_state)->toBeNull()->and(addressInWs($this, fn () => DataRequest::query()->count()))->toBe(0);
    // La pregunta queda hecha aunque todavía no haya mandado datos.
    expect(addressRow($this)->status)->toBe('pending');
});

it('«Es una copia de prueba»: se borra lo de la copia y no entra nada más de ahí', function () {
    fromAddress($this, 'https://staging.tienda.co', [addressProduct($this, '88', '1000.00')]);
    decideAddress($this, 'copy')->assertOk()->assertJsonPath('site.addresses.0.status', 'copy');
    expect(DB::table('site_held_batches')->count())->toBe(0)->and(addressRow($this)->lost_events)->toBe(1);

    fromAddress($this, 'https://staging.tienda.co', [addressProduct($this, '88', '1000.00')])->assertStatus(403)->assertJsonPath('error', 'site_copy');
    $this->withHeader('User-Agent', 'ImaginaGrowthConnector/0.1.30; https://staging.tienda.co')->signedJson('GET', '/v1/s/config', $this->site, $this->secret)
        ->assertOk()->assertJsonPath('address.status', 'copy');
    $this->withHeader('User-Agent', 'ImaginaGrowthConnector/0.1.30; https://staging.tienda.co')->signedJson('PUT', '/v1/s/backfill', $this->site, $this->secret, ['status' => 'running'])
        ->assertStatus(403)->assertJsonPath('error', 'site_copy');

    // La tienda real sigue igual.
    fromAddress($this, 'https://tienda.co', [addressProduct($this, '88', '150000.00')])->assertStatus(202)->assertJsonMissingPath('address');
    $this->runWorker();
    expect((string) addressInWs($this, fn () => Product::query()->value('price')))->toBe('150000.00');
});

it('«Cambié de dirección»: el mismo sitio sigue en la dirección nueva y entra lo guardado', function () {
    Http::fake(['*/wp-json/*' => Http::response(['ok' => true, 'data' => ['refreshed' => true]])]);
    fromAddress($this, 'https://tienda.co', [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot()])]);
    $this->runWorker();
    fromAddress($this, 'https://nuevatienda.co', [
        addressProduct($this, '88', '150000.00', 'nuevatienda.co'),
        $this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot(['order_id' => '1235', 'number' => '1235'])]),
    ])->assertJsonPath('address', 'pending');

    decideAddress($this, 'moved')->assertOk()->assertJsonPath('site.host', 'nuevatienda.co');
    $this->runWorker();

    $site = $this->site->fresh();
    expect($site->url)->toBe('https://nuevatienda.co')->and($site->host)->toBe('nuevatienda.co')
        ->and($site->rest_url)->toBe('https://nuevatienda.co/wp-json/imagina-growth/v1/')
        ->and($site->domains)->toBe(['nuevatienda.co', 'www.nuevatienda.co'])
        ->and(Site::withoutWorkspaceScope()->count())->toBe(1);
    // El pedido de antes y el guardado, sin repetir ninguno.
    addressInWs($this, function () {
        expect(Order::query()->orderBy('external_id')->pluck('external_id')->all())->toBe(['1234', '1235'])
            ->and((string) Order::query()->where('is_paid', true)->sum('total'))->toBe('564000.00')
            ->and(Product::query()->value('permalink'))->toBe('https://nuevatienda.co/p/88');
    });
    // Las órdenes ya van a la dirección nueva, y no se pide la historia otra vez.
    $commands = collect(addressCommands());
    expect($commands->pluck(0)->all())->toBe(['config.refresh', 'catalog.resync'])
        ->and($commands->every(fn ($c) => str_starts_with($c[1], 'https://nuevatienda.co/wp-json/imagina-growth/v1/')))->toBeTrue();
    // Lo siguiente entra directo; lo de la dirección vieja se vuelve a preguntar.
    fromAddress($this, 'https://www.nuevatienda.co', [addressProduct($this, '91', '10.00')])->assertJsonMissingPath('address');
    fromAddress($this, 'https://tienda.co', [addressProduct($this, '91', '99.00')])->assertJsonPath('address', 'pending');
    expect(addressRow($this, 'tienda.co')->former_at)->not->toBeNull();
});

it('«Las dos son mi tienda» (otro dominio por idioma o país) deja entrar las dos', function () {
    Http::fake(['*/wp-json/*' => Http::response(['ok' => true, 'data' => []])]);
    fromAddress($this, 'https://tienda.mx', [addressProduct($this, '88', '150000.00')])->assertJsonPath('address', 'pending');
    decideAddress($this, 'both')->assertOk()->assertJsonPath('site.host', 'tienda.co')->assertJsonPath('site.addresses.0.status', 'allowed');
    $this->runWorker();
    expect(addressInWs($this, fn () => Product::query()->count()))->toBe(1)
        ->and($this->site->fresh()->domains)->toBe(['tienda.co', 'www.tienda.co', 'tienda.mx', 'www.tienda.mx']);
    fromAddress($this, 'https://tienda.mx/en', [addressProduct($this, '91', '10.00')])->assertJsonMissingPath('address');
    fromAddress($this, 'https://tienda.co', [addressProduct($this, '95', '10.00')])->assertJsonMissingPath('address');
    // El navegador de esa otra dirección también puede cargar los widgets.
    $this->withHeaders(['Origin' => 'https://tienda.mx'])->get("/p/{$this->site->public_key}/widgets.json")->assertHeader('Access-Control-Allow-Origin', 'https://tienda.mx');
});

it('una respuesta equivocada se corrige y lo borrado se vuelve a pedir a la tienda', function () {
    Http::fake(['*/wp-json/*' => Http::response(['ok' => true, 'data' => []])]);
    $this->travelTo(now()->setTime(15, 0));
    fromAddress($this, 'https://nuevatienda.co', [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot()])]);
    decideAddress($this, 'copy')->assertOk();
    $this->travel(2)->days();
    decideAddress($this, 'moved')->assertOk()->assertJsonPath('site.host', 'nuevatienda.co');

    $backfill = collect(addressCommands())->firstWhere(0, 'backfill.start');
    expect($backfill)->not->toBeNull()->and($backfill[2])->toBe(['from' => now()->subDays(2)->toDateString()]);
    fromAddress($this, 'https://nuevatienda.co', [addressProduct($this, '88', '150000.00')])->assertStatus(202)->assertJsonMissingPath('address');
});

it('no se muda a la dirección de otra tienda del mismo negocio', function () {
    [$other] = $this->connectedSite($this->ws, 'nuevatienda.co');
    fromAddress($this, 'https://nuevatienda.co', [addressProduct($this, '88', '150000.00')]);
    decideAddress($this, 'moved')->assertUnprocessable()->assertJsonValidationErrors('answer');
    expect($this->site->fresh()->host)->toBe('tienda.co')->and(addressRow($this)->status)->toBe('pending')->and(DB::table('site_held_batches')->count())->toBe(1);
});

it('sin respuesta, lo guardado vence y con demasiado guardado el plugin lo conserva', function () {
    $this->travelTo(now()->setTime(9, 0));
    fromAddress($this, 'https://staging.tienda.co', [addressProduct($this, '88', '1000.00')])->assertStatus(202);
    config(['igr.ingest.held_max_bytes' => addressRow($this)->held_bytes + 10]);
    fromAddress($this, 'https://staging.tienda.co', [addressProduct($this, '91', '1000.00')])->assertStatus(503)->assertHeader('Retry-After')->assertJsonPath('error', 'address_pending');
    expect(DB::table('site_held_batches')->count())->toBe(1);

    $this->travel(31)->days();
    $this->artisan('igr:sites:purge-held')->assertSuccessful();
    $row = addressRow($this);
    expect(DB::table('site_held_batches')->count())->toBe(0)->and($row->held_events)->toBe(0)->and($row->held_bytes)->toBe(0)
        ->and($row->lost_events)->toBe(1)->and($row->lost_from?->toDateString())->toBe(now()->subDays(31)->toDateString())->and($row->status)->toBe('pending');
});

it('un sitio que cambia de dirección en cada visita no llena la lista de preguntas', function () {
    Mail::fake();
    foreach (range(1, 12) as $i) {
        $status = fromAddress($this, "https://bot{$i}.example.net", [addressProduct($this, '88', '1000.00')])->status();
    }
    expect($status)->toBe(503)->and(DB::table('site_addresses')->count())->toBe(10);
});

it('solo quien administra los sitios responde', function () {
    fromAddress($this, 'https://staging.tienda.co', [addressProduct($this, '88', '1000.00')]);
    $url = "/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}/addresses/".addressRow($this)->publicId();
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing))->putJson($url, ['answer' => 'copy'])->assertForbidden();
    $this->actingAs($this->owner)->putJson($url, ['answer' => 'otra'])->assertUnprocessable();
    expect(addressRow($this)->status)->toBe('pending');
});
