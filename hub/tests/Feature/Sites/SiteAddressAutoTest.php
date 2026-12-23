<?php

use App\Analytics\Ch;
use App\Domain\Commerce\Models\Product;
use App\Domain\Sites\Mail\SiteAlertMail;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
 * 0.84.0 (api-connector.md §4.3): una tienda que ya había cambiado de dirección no puede quedar con sus automatizaciones
 * detenidas hasta que el dueño vea la pregunta. Si la de siempre no da señales y la otra es de verdad, se cambia sola y se
 * avisa; si la de siempre vuelve, el cambio se deshace. Una copia de prueba nunca pasa.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Mail::fake();
    $this->travelTo(now()->setTime(15, 0));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    // Como queda un sitio que ya existía al actualizar: no se sabe desde dónde enviaba y se empieza a mirar hoy.
    $this->site->forceFill(['plugin_version' => '0.1.29', 'last_seen_at' => now()->subMinutes(5), 'connected_at' => now()->subYear(), 'address_seen_at' => now()])->save();
    Cache::put('igr:sites:health:ran', 1, 40 * 86400);
    autoWeb($this);
});

/**
 * La dirección nueva responde sus órdenes; en la de siempre ya no hay un WordPress, salvo que `$plugin` conteste. `$home` dice
 * qué se ve en la portada de la de siempre.
 */
function autoWeb($test, ?callable $home = null, ?callable $plugin = null): void
{
    Http::swap(new HttpFactory);
    Http::fake(function ($request) use ($home, $plugin) {
        if (str_contains($request->url(), '/wp-json/')) {
            $old = parse_url($request->url(), PHP_URL_HOST) === 'tienda.co';

            return $old ? ($plugin !== null ? $plugin() : Http::response('Not found', 404)) : Http::response(['ok' => true, 'data' => []]);
        }
        if (in_array(parse_url($request->url(), PHP_URL_HOST), ['tienda.co', 'www.tienda.co', 'nuevatienda.co', 'www.nuevatienda.co'], true)) {
            return $home !== null ? $home($request->url()) : Http::response('<html>Tienda</html>');
        }

        return null; // ClickHouse pasa de verdad
    });
}

function autoFrom($test, string $url, array $events, string $tail = '')
{
    return $test->withHeader('User-Agent', "ImaginaGrowthConnector/0.1.30; {$url}{$tail}")->postSigned($test->site->fresh(), $test->secret, $events);
}

function autoProduct($test, string $id, string $price = '150000.00', string $host = 'nuevatienda.co'): array
{
    return $test->envelope($test->site, 'catalog.product_upserted', [
        'product_id' => $id, 'type' => 'simple', 'name' => 'Pintura '.$id, 'permalink' => "https://{$host}/p/{$id}", 'price' => $price,
        'stock_status' => 'instock', 'status' => 'publish', 'category_ids' => [], 'hash' => substr(hash('sha256', $host.$id.$price), 0, 16),
    ]);
}

/** Esa dirección envía cada hora durante esas horas, y la revisión corre como en producción. */
function autoHours($test, int $hours, string $url, string $tail = '', ?callable $each = null): void
{
    foreach (range(1, $hours) as $h) {
        $test->travel(1)->hours();
        autoFrom($test, $url, [autoProduct($test, 'h'.$h.'-'.substr(md5($url), 0, 4))], $tail);
        if ($each !== null) {
            $each($h);
        }
        $test->artisan('igr:sites:settle-addresses')->assertSuccessful();
    }
}

/** Visitas al sitio en esos días (hace N días). */
function autoVisits($test, array $daysAgo): void
{
    $siteId = (int) DB::table('sites')->where('id', $test->site->id)->value('ch_id');
    app(Ch::class)->insert('events', array_map(fn (float $d): array => [
        'workspace_id' => (int) $test->ws->refresh()->ch_id, 'site_id' => $siteId, 'event_id' => (string) Str::uuid7(), 'event' => 'page.viewed',
        'occurred_at' => now()->subMinutes((int) ($d * 1440))->utc()->format('Y-m-d H:i:s'), 'received_at' => now()->subMinutes((int) ($d * 1440))->utc()->format('Y-m-d H:i:s'),
        'source_type' => 'browser', 'anonymous_id' => 'a'.$d,
    ], $daysAgo));
}

function autoRow($test, string $address = 'nuevatienda.co'): SiteAddress
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => SiteAddress::query()->where('address', $address)->firstOrFail());
}

function autoProducts($test): int
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Product::query()->count());
}

/** @return list<string> los avisos que salieron por correo, en orden */
function autoMails(): array
{
    return Mail::sent(SiteAlertMail::class)->map(fn (SiteAlertMail $m) => $m->state)->values()->all();
}

it('tienda movida antes de actualizar, con la dirección vieja llevando a la nueva: sigue enseguida, sin preguntar', function () {
    autoWeb($this, fn (string $url) => str_contains($url, 'nuevatienda') ? Http::response('ok') : Http::response('', 301, ['Location' => str_starts_with($url, 'https://www.') ? 'https://nuevatienda.co/' : 'https://www.tienda.co/']));
    $this->travel(3)->minutes();
    autoFrom($this, 'https://nuevatienda.co', [autoProduct($this, '88'), autoProduct($this, '91')])->assertStatus(202);
    $this->runWorker();

    $site = $this->site->fresh();
    expect($site->host)->toBe('nuevatienda.co')->and($site->url)->toBe('https://nuevatienda.co')->and($site->rest_url)->toBe('https://nuevatienda.co/wp-json/imagina-growth/v1/')
        ->and(autoProducts($this))->toBe(2)->and(autoRow($this)->status)->toBe('current')->and(autoMails())->toBe(['moved']);
    Mail::assertSent(SiteAlertMail::class, function (SiteAlertMail $mail) {
        $html = $mail->render();

        return $mail->hasTo($this->owner->email) && str_contains($html, 'nuevatienda.co') && str_contains($html, 'copia de prueba') && str_contains($html, '/sitios/'.$this->site->publicId());
    });
    // Lo siguiente entra directo.
    autoFrom($this, 'https://nuevatienda.co', [autoProduct($this, '95')])->assertJsonMissingPath('address');
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'site.address_auto_moved')->count())->toBe(1);
});

it('tienda movida antes de actualizar, sin redirección: las visitas que se cortaron lo dicen en dos horas', function () {
    autoVisits($this, array_map(fn (int $d): float => 5.0 + $d, range(0, 12)));
    autoHours($this, 1, 'https://nuevatienda.co');
    expect($this->site->fresh()->host)->toBe('tienda.co')->and(autoMails())->toBe(['address']);
    autoHours($this, 2, 'https://nuevatienda.co');
    $this->runWorker();
    expect($this->site->fresh()->host)->toBe('nuevatienda.co')->and(autoMails())->toBe(['address', 'moved'])->and(autoProducts($this))->toBeGreaterThan(0)
        ->and(autoRow($this)->held_events)->toBe(0);
});

it('sin ningún dato de antes, espera un día entero y aplica lo guardado en orden', function () {
    autoFrom($this, 'https://nuevatienda.co', [autoProduct($this, '88', '100.00')]);
    autoHours($this, 23, 'https://nuevatienda.co');
    expect($this->site->fresh()->host)->toBe('tienda.co');
    autoFrom($this, 'https://nuevatienda.co', [autoProduct($this, '88', '200.00')]);
    autoHours($this, 2, 'https://nuevatienda.co');
    $this->runWorker();
    expect($this->site->fresh()->host)->toBe('nuevatienda.co')
        ->and((string) app(CurrentWorkspace::class)->run($this->ws, fn () => Product::query()->where('external_id', '88')->value('price')))->toBe('200.00')
        ->and(DB::table('site_held_batches')->count())->toBe(0);
});

it('una copia con la tienda viva nunca pasa, por más que envíe', function () {
    autoVisits($this, array_map(fn (int $d): float => 5.0 + $d, range(0, 12)));
    // La tienda de siempre da señales cada tanto: una sola petición firmada basta, aunque no traiga datos.
    autoHours($this, 30, 'https://nuevatienda.co', '', fn (int $h) => $h % 7 !== 1 ? null
        : $this->withHeader('User-Agent', 'ImaginaGrowthConnector/0.1.30; https://www.tienda.co')->signedJson('GET', '/v1/s/config', $this->site->fresh(), $this->secret)->assertOk());
    expect($this->site->fresh()->host)->toBe('tienda.co')->and(autoRow($this)->status)->toBe('pending')->and(autoProducts($this))->toBe(0)->and(autoMails())->toBe(['address']);
});

it('una copia con nombre de prueba nunca pasa, aunque la tienda esté caída', function (string $url, string $tail) {
    autoWeb($this, fn () => Http::response('', 302, ['Location' => $url]));
    autoVisits($this, array_map(fn (int $d): float => 5.0 + $d, range(0, 12)));
    autoHours($this, 27, $url, $tail);
    expect($this->site->fresh()->host)->toBe('tienda.co')->and(autoProducts($this))->toBe(0)->and(autoMails())->toBe(['address']);
})->with([
    'por su nombre' => ['https://staging.tienda.co', ''], 'la del hosting' => ['https://tienda-1.hostingersite.com', ''], 'en el computador' => ['http://tienda.local', ''],
    'WordPress lo dice' => ['https://nuevatienda.co', '; staging'], 'en desarrollo' => ['https://nuevatienda.co', '; development'],
]);

it('si la tienda de siempre tiene visitas, no se cambia aunque su plugin no logre enviar', function () {
    autoHours($this, 26, 'https://nuevatienda.co', '', fn (int $h) => autoVisits($this, [0.01]));
    expect($this->site->fresh()->host)->toBe('tienda.co')->and(autoRow($this)->status)->toBe('pending');
});

it('antes de cambiarla se le pregunta: un plugin vivo que estaba callado contesta desde la de siempre', function () {
    $asked = 0;
    autoWeb($this, plugin: function () use (&$asked) {
        $asked++;
        // Lo que hace el plugin al recibir la orden: leer sus ajustes con una petición firmada desde su dirección.
        DB::table('sites')->where('id', $this->site->id)->update(['address_seen_at' => now()]);

        return Http::response(['ok' => true, 'data' => ['refreshed' => true]]);
    });
    autoHours($this, 40, 'https://nuevatienda.co');
    expect($this->site->fresh()->host)->toBe('tienda.co')->and($asked)->toBe(1)->and(autoMails())->toBe(['address']);
});

it('un plugin viejo que no conoce la orden también cuenta como vivo, y el mismo WordPress con los dos dominios se cambia', function () {
    autoWeb($this, plugin: fn () => Http::response(['ok' => false, 'error' => ['code' => 'unknown_command', 'message' => 'No conozco esa orden']], 400));
    autoHours($this, 26, 'https://nuevatienda.co');
    expect($this->site->fresh()->host)->toBe('tienda.co');
    // Contesta en la dirección de siempre, pero su petición sale con la nueva: es un solo WordPress y ya vive en la otra.
    autoWeb($this, plugin: fn () => Http::response(['ok' => true, 'data' => ['refreshed' => true]]));
    autoHours($this, 24, 'https://nuevatienda.co');
    expect($this->site->fresh()->host)->toBe('nuevatienda.co');
});

it('después de una caída nuestra no se toma el silencio como un cambio de dirección', function () {
    autoFrom($this, 'https://nuevatienda.co', [autoProduct($this, '88')]);
    $this->travel(30)->hours();
    Cache::forget('igr:sites:health:ran');
    $this->artisan('igr:sites:health')->assertSuccessful();
    autoFrom($this, 'https://nuevatienda.co', [autoProduct($this, '91')]);
    $this->artisan('igr:sites:settle-addresses')->assertSuccessful();
    expect($this->site->fresh()->host)->toBe('tienda.co');
});

it('con dos direcciones de verdad a la vez, decide el dueño', function () {
    autoHours($this, 27, 'https://nuevatienda.co', '', fn () => autoFrom($this, 'https://otratienda.co', [autoProduct($this, '95')]));
    expect($this->site->fresh()->host)->toBe('tienda.co')->and(autoRow($this)->status)->toBe('pending')->and(autoRow($this, 'otratienda.co')->status)->toBe('pending');
});

it('si la de siempre vuelve a enviar, el cambio se deshace solo, se repara y no se repite', function () {
    autoHours($this, 26, 'https://nuevatienda.co');
    $this->runWorker();
    expect($this->site->fresh()->host)->toBe('nuevatienda.co');
    // Mientras nadie lo confirma, el navegador de la de siempre sigue siendo suyo.
    $this->withHeaders(['Origin' => 'https://tienda.co'])->get("/p/{$this->site->public_key}/widgets.json")->assertHeader('Access-Control-Allow-Origin', 'https://tienda.co');

    autoWeb($this, plugin: fn () => Http::response(['ok' => true, 'data' => []]));
    autoFrom($this, 'https://tienda.co', [autoProduct($this, '88', '99.00', 'tienda.co')])->assertStatus(202)->assertJsonMissingPath('address');
    $this->runWorker();
    $site = $this->site->fresh();
    expect($site->host)->toBe('tienda.co')->and($site->rest_url)->toBe('https://tienda.co/wp-json/imagina-growth/v1/')->and($site->domains)->toBe(['tienda.co', 'www.tienda.co'])
        ->and(autoRow($this)->status)->toBe('pending')->and(array_slice(autoMails(), -1))->toBe(['returned']);
    // La tienda vuelve a mandar lo de esos días: lo que cambió la copia queda corregido.
    $orders = Http::recorded(fn ($r) => str_contains($r->url(), '/wp-json/'))->map(fn ($p) => [$p[0]->data()['command'] ?? null, parse_url($p[0]->url(), PHP_URL_HOST), $p[0]->data()['args'] ?? []])->values();
    expect($orders->firstWhere(0, 'backfill.start'))->toBe(['backfill.start', 'tienda.co', ['from' => now()->subHours(26)->setTimezone('America/Bogota')->toDateString()]]);

    // Ya se equivocó una vez: desde aquí solo decide una persona.
    autoHours($this, 27, 'https://nuevatienda.co');
    expect($this->site->fresh()->host)->toBe('tienda.co')->and(autoRow($this)->status)->toBe('pending');
});

it('el dueño lo corrige con un clic: era una copia de prueba', function () {
    autoHours($this, 26, 'https://nuevatienda.co');
    $show = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}")->assertOk()
        ->assertJsonPath('site.moved.address', 'nuevatienda.co')->assertJsonPath('site.moved.from', 'tienda.co')->assertJsonPath('site.moved.reason', 'silent');
    $id = $show->json('site.moved.id');
    $this->putJson("/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}/addresses/{$id}", ['answer' => 'copy'])->assertOk()
        ->assertJsonPath('site.host', 'tienda.co')->assertJsonPath('site.moved', null);
    expect(autoRow($this)->status)->toBe('copy');
    autoFrom($this, 'https://nuevatienda.co', [autoProduct($this, '91')])->assertStatus(403)->assertJsonPath('error', 'site_copy');
    autoFrom($this, 'https://tienda.co', [autoProduct($this, '91')])->assertStatus(202)->assertJsonMissingPath('address');
});

it('o lo confirma, y la dirección de antes deja de valer', function () {
    autoHours($this, 26, 'https://nuevatienda.co');
    $id = autoRow($this)->publicId();
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}/addresses/{$id}", ['answer' => 'moved'])->assertOk()
        ->assertJsonPath('site.host', 'nuevatienda.co')->assertJsonPath('site.moved', null);
    expect($this->site->fresh()->domains)->toBe(['nuevatienda.co', 'www.nuevatienda.co']);
    autoFrom($this, 'https://tienda.co', [autoProduct($this, '91')])->assertJsonPath('address', 'pending');
    expect($this->site->fresh()->host)->toBe('nuevatienda.co');
});

it('la migración empieza a mirar hoy en los sitios que ya existían', function () {
    $this->site->forceFill(['address_seen_at' => null])->save();
    $migration = require database_path('migrations/2027_11_09_840705_add_address_seen_at_to_sites.php');
    $migration->down();
    $migration->up();
    expect(Site::withoutWorkspaceScope()->find($this->site->id)->address_seen_at?->toDateTimeString())->toBe(now()->toDateTimeString());
});
