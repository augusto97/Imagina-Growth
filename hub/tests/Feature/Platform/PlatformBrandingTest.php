<?php

use App\Domain\Agency\Models\AccountBranding;
use App\Domain\Agency\Models\CustomDomain;
use App\Domain\Platform\Branding\BrandPalette;
use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Platform\Branding\SvgSanitizer;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\User;
use App\Http\Controllers\Spa\Concerns\Presenters;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Agency\AgencyWorld;

/*
 * Plataforma → Marca: el nombre, el logo claro y oscuro, el ícono, el favicon y los estilos del panel, solo para el
 * superadmin con 2FA. Los colores se derivan con AA (BrandPalette) y van en el HTML del servidor (sin parpadeo); la
 * marca blanca de una agencia va encima en sus clientes y su dominio. Los SVG con scripts no entran.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->admin = $this->userWith2fa(['is_platform_admin' => true]);
    app(PlatformBrandStore::class)->forget();
});

function brandPng(int $w, int $h): UploadedFile
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, 96, 81, 217));
    ob_start();
    imagepng($img);

    return UploadedFile::fake()->createWithContent('imagen.png', (string) ob_get_clean());
}

function brandIco(): UploadedFile
{
    $png = (string) brandPng(32, 32)->getContent();
    $ico = "\x00\x00\x01\x00\x01\x00".chr(32).chr(32)."\x00\x00".pack('v', 1).pack('v', 32).pack('V', strlen($png)).pack('V', 22).$png;

    return UploadedFile::fake()->createWithContent('favicon.ico', $ico);
}

function brandSvg(string $inner, string $box = '0 0 64 64'): UploadedFile
{
    return UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="'.$box.'">'.$inner.'</svg>');
}

it('solo el superadmin con 2FA ve y cambia la marca', function () {
    $owner = $this->userWith2fa();
    $this->workspaceFor($owner);
    $this->actingAs($owner)->getJson('/api/platform/branding')->assertForbidden()->assertJsonPath('error', 'forbidden');
    $this->actingAs($owner)->putJson('/api/platform/branding', ['name' => 'Otra'])->assertForbidden();
    $this->actingAs($owner)->postJson('/api/platform/branding/assets/logo_light', ['file' => brandPng(200, 60)])->assertForbidden();
    $this->actingAs($owner)->postJson('/api/platform/branding/reset')->assertForbidden();

    $noTwoFactor = User::factory()->create(['is_platform_admin' => true]);
    $this->actingAs($noTwoFactor)->getJson('/api/platform/branding')->assertForbidden()->assertJsonPath('error', 'two_factor_required');
    $this->actingAs($noTwoFactor)->putJson('/api/platform/branding', ['name' => 'Otra'])->assertForbidden();

    $this->actingAs($this->admin)->getJson('/api/platform/branding')->assertOk()
        ->assertJsonPath('branding.display_name', 'Imagina Growth')
        ->assertJsonPath('branding.factory', true)
        ->assertJsonPath('branding.radius', 'soft');
    expect(app(PlatformBrandStore::class)->current()->name())->toBe('Imagina Growth');
});

it('guarda el nombre y los estilos, ajusta el color sin contraste y deja la auditoría sin valores', function () {
    $res = $this->actingAs($this->admin)->putJson('/api/platform/branding', [
        'name' => 'Acme Growth', 'primary_color' => '#facc15', 'accent_color' => null, 'radius' => 'round', 'default_theme' => 'dark',
    ])->assertOk();

    expect($res->json('branding.display_name'))->toBe('Acme Growth')
        ->and($res->json('branding.primary_color'))->toBe('#FACC15')
        ->and($res->json('branding.adjusted.primary'))->toBeTrue()
        ->and($res->json('branding.swatches.primary'))->not->toBe('#FACC15')
        ->and($res->json('branding.factory'))->toBeFalse();
    // El color que se pinta da AA sobre la tarjeta.
    $swatch = BrandPalette::hexToOklch($res->json('branding.swatches.primary'));
    expect(BrandPalette::contrast($swatch, [1.0, 0.0, 0.0]))->toBeGreaterThanOrEqual(4.5);

    $log = DB::table('audit_logs')->where('action', 'platform.branding_updated')->latest('id')->first();
    expect(json_decode((string) $log->changes, true)['changed'])->toEqualCanonicalizing(['name', 'primary_color', 'radius', 'default_theme'])
        ->and((string) $log->changes)->not->toContain('Acme')->not->toContain('FACC15');

    // Lo mismo otra vez no deja otra entrada.
    $this->actingAs($this->admin)->putJson('/api/platform/branding', ['name' => 'Acme Growth'])->assertOk();
    expect(DB::table('audit_logs')->where('action', 'platform.branding_updated')->count())->toBe(1);

    $this->actingAs($this->admin)->putJson('/api/platform/branding', ['primary_color' => 'amarillo'])->assertUnprocessable()->assertJsonValidationErrors('primary_color');
    $this->actingAs($this->admin)->putJson('/api/platform/branding', ['radius' => 'ovaladas'])->assertUnprocessable()->assertJsonValidationErrors('radius');
    $this->actingAs($this->admin)->putJson('/api/platform/branding', ['name' => str_repeat('x', 61)])->assertUnprocessable();

    // Un nombre vacío vuelve al de fábrica.
    $this->actingAs($this->admin)->putJson('/api/platform/branding', ['name' => ''])->assertOk()->assertJsonPath('branding.display_name', 'Imagina Growth');
});

it('sube logos, ícono y favicon revisados por su contenido y los sirve con caché larga y sin ejecutar nada', function () {
    $res = $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/logo_light', ['file' => brandPng(320, 80)])->assertOk();
    $url = $res->json('branding.assets.logo_light');
    expect($url)->toMatch('#^/marca/logo-light-[a-f0-9]{16}\.png$#');

    $served = $this->get($url)->assertOk();
    expect($served->headers->get('Content-Type'))->toBe('image/png')
        ->and($served->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($served->headers->get('Cache-Control'))->toContain('max-age=31536000')->toContain('immutable')
        ->and($served->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")->toContain('sandbox');

    // Reemplazar borra el de antes (otro nombre: la caché larga no muestra el viejo).
    $res2 = $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/logo_light', ['file' => brandPng(400, 100)])->assertOk();
    expect($res2->json('branding.assets.logo_light'))->not->toBe($url);
    $this->get($url)->assertNotFound();
    expect(Storage::disk('local')->files('brand'))->toHaveCount(1);

    // Ícono cuadrado: salen sus PNG de 192 y 512 px; el favicon sale del ícono si no se sube uno.
    $icon = $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/icon', ['file' => brandPng(600, 600)])->assertOk();
    expect($icon->json('branding.icon_sizes'))->toBe(['192' => true, '512' => true])
        ->and($icon->json('branding.favicon_url'))->toMatch('#^/marca/icon-192-[a-f0-9]{16}\.png$#');
    $this->get($icon->json('branding.favicon_url'))->assertOk();
    [$w] = getimagesizefromstring((string) Storage::disk('local')->get('brand/'.basename($icon->json('branding.favicon_url'))));
    expect($w)->toBe(192);

    $small = $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/icon', ['file' => brandPng(256, 256)])->assertOk();
    expect($small->json('warnings.0'))->toContain('512');

    // Un favicon ICO sí; para un logo, no.
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/favicon', ['file' => brandIco()])->assertOk()
        ->assertJsonPath('branding.favicon_url', fn ($u) => preg_match('#^/marca/favicon-[a-f0-9]{16}\.ico$#', $u) === 1);
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/logo_dark', ['file' => brandIco()])->assertUnprocessable()->assertJsonValidationErrors('file');

    // Lo que no sirve, con el motivo.
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/icon', ['file' => brandPng(300, 200)])->assertUnprocessable()
        ->assertJsonPath('errors.file.0', fn ($e) => str_contains($e, 'cuadrado'));
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/icon', ['file' => brandPng(100, 100)])->assertUnprocessable()
        ->assertJsonPath('errors.file.0', fn ($e) => str_contains($e, '192'));
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/logo_light', ['file' => UploadedFile::fake()->createWithContent('logo.png', 'GIF89a no es un png')])->assertUnprocessable();
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/logo_light', ['file' => UploadedFile::fake()->create('pesado.png', 1500, 'image/png')])->assertUnprocessable();
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/fondo', ['file' => brandPng(200, 60)])->assertNotFound();

    // Quitar una imagen.
    $this->actingAs($this->admin)->deleteJson('/api/platform/branding/assets/logo_light')->assertOk()->assertJsonPath('branding.assets.logo_light', null);
    $this->get('/marca/no-es-un-archivo.png')->assertNotFound();
});

it('no acepta un SVG que corre código o carga cosas de afuera; uno limpio, sí', function (string $inner, string $reason) {
    $res = $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/logo_light', ['file' => brandSvg($inner)])->assertUnprocessable();
    expect($res->json('errors.file.0'))->toBe(SvgSanitizer::reasons()[$reason]);
    expect(Storage::disk('local')->files('brand'))->toBe([]);
})->with([
    'script' => ['<script>alert(1)</script><rect width="10" height="10"/>', 'script'],
    'onload' => ['<rect width="10" height="10" onload="alert(1)"/>', 'events'],
    'javascript:' => ['<a href="javascript:alert(1)"><rect width="10" height="10"/></a>', 'script'],
    'foreignObject' => ['<foreignObject><iframe src="https://x.test"></iframe></foreignObject>', 'script'],
    'imagen externa' => ['<image href="https://tracker.test/pixel.png" width="10" height="10"/>', 'external'],
    'xlink externo' => ['<use xlink:href="https://x.test/sprite.svg#a"/>', 'external'],
    'css @import' => ['<style>@import url(https://x.test/a.css);</style>', 'external'],
    'animate href' => ['<a><set attributeName="href" to="javascript:alert(1)"/><rect width="9" height="9"/></a>', 'script'],
]);

it('rechaza un SVG con DOCTYPE o entidades (XXE) sin leerlas', function () {
    $xxe = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><text>&x;</text></svg>';
    $res = $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/logo_light', ['file' => UploadedFile::fake()->createWithContent('x.svg', $xxe)])->assertUnprocessable();
    expect($res->json('errors.file.0'))->toBe(SvgSanitizer::reasons()['doctype']);
});

it('un SVG limpio entra y se sirve con su tipo y una CSP que no deja correr nada', function () {
    $svg = brandSvg('<defs><linearGradient id="g"><stop offset="0" stop-color="#6051d9"/></linearGradient></defs><rect width="64" height="64" rx="12" fill="url(#g)"/><image href="data:image/png;base64,iVBORw0KGgo=" width="1" height="1"/>');
    $res = $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/icon', ['file' => $svg])->assertOk();
    expect($res->json('branding.icon_sizes'))->toBe(['192' => false, '512' => false])
        ->and($res->json('warnings.0'))->toContain('PNG');
    $served = $this->get($res->json('branding.assets.icon'))->assertOk();
    expect($served->headers->get('Content-Type'))->toStartWith('image/svg+xml')
        ->and($served->headers->get('Content-Security-Policy'))->toContain('sandbox');

    // Un ícono SVG que no es cuadrado, no.
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/icon', ['file' => brandSvg('<rect width="9" height="9"/>', '0 0 120 40')])->assertUnprocessable();
});

it('el HTML trae el nombre, el favicon, el tema por defecto y los colores de la marca desde el primer pintado', function () {
    $this->withoutVite();
    $factory = $this->get('/login')->assertOk()->getContent();
    expect($factory)->toContain('<title>Imagina Growth</title>')
        ->and($factory)->toContain('<style id="igr-brand" data-key="platform"></style>')
        ->and($factory)->toContain('rel="icon" href="/marca/auto.svg?c=6051D9"')
        ->and($factory)->toContain('rel="apple-touch-icon" href="/inbox-icon-192.png"')
        ->and($factory)->toContain('"default_theme":"system"');

    $this->actingAs($this->admin)->putJson('/api/platform/branding', ['name' => 'Acme Growth', 'primary_color' => '#0EA5E9', 'radius' => 'sharp', 'default_theme' => 'dark'])->assertOk();
    $this->app->forgetScopedInstances();
    $this->app['auth']->forgetGuards();

    $html = $this->get('/login')->assertOk()->getContent();
    $palette = BrandPalette::derive('#0EA5E9');
    expect($html)->toContain('<title>Acme Growth</title>')
        ->and($html)->toContain('--primary:'.BrandPalette::format($palette['light']['primary']).';')
        ->and($html)->toContain('html.dark{--primary:'.BrandPalette::format($palette['dark']['primary']).';')
        ->and($html)->toContain('--radius:0.375rem;')
        ->and($html)->toContain('"default_theme":"dark"')
        ->and($html)->toContain('auto.svg?c='.ltrim($palette['swatches']['primary'], '#').'&amp;l=A')
        // El ícono de iOS: el PNG generado con el color y la inicial, lleno (iOS le redondea las esquinas).
        ->and($html)->toContain('rel="apple-touch-icon" href="/marca/auto.png?c='.ltrim($palette['swatches']['primary'], '#').'&amp;l=A&amp;s=192&amp;m=1"');

    // Los correos y los PDF del sistema llevan el nombre de la plataforma.
    $ws = $this->workspaceFor($this->userWith2fa());
    expect(app(Branding::class)->for($ws)->name)->toBe('Acme Growth');
});

it('la marca blanca de la agencia pinta el panel de sus clientes y su dominio; a nadie más', function () {
    $this->withoutVite();
    $w = AgencyWorld::make($this);
    AccountBranding::query()->create(['account_id' => $w->agency->id, 'brand_name' => 'Imagina La Web', 'primary_color' => '#0f766e', 'white_label' => true]);
    $agencyCss = BrandPalette::css(BrandPalette::derive('#0F766E'));

    // Un miembro del cliente A, en su espacio de trabajo: la marca de la agencia.
    $html = $this->actingAs($w->clientOwnerA)->get('/w/'.$w->a->publicId().'/inicio')->assertOk()->getContent();
    expect($html)->toContain('<title>Imagina La Web</title>')
        ->and($html)->toContain('data-key="agency:#0F766E:soft">'.$agencyCss.'</style>')
        ->and($html)->toContain('"source":"workspace"');
    expect(Presenters::branding($w->a))->toMatchArray(['agency' => true, 'panel_color' => '#0F766E', 'white_label' => true]);

    // Alguien que no es miembro, con la misma URL: la de la plataforma (no se filtra el nombre de la agencia).
    $outsider = $this->userWith2fa();
    $this->workspaceFor($outsider, 'Otra tienda');
    $other = $this->actingAs($outsider)->get('/w/'.$w->a->publicId().'/inicio')->assertOk()->getContent();
    expect($other)->toContain('<title>Imagina Growth</title>')->not->toContain('Imagina La Web');

    // El cliente de otra agencia, en lo suyo: la de la plataforma.
    $this->actingAs($w->foreignOwner)->get('/w/'.$w->c->publicId().'/inicio')->assertOk()->assertSee('<title>Imagina Growth</title>', false);
    expect(Presenters::branding($w->c))->toMatchArray(['agency' => false, 'panel_color' => null]);

    // Su dominio propio verificado, también en la pantalla de ingreso.
    CustomDomain::query()->create(['account_id' => $w->agency->id, 'host' => 'panel.imaginalaweb.co', 'purpose' => 'panel', 'status' => 'verified', 'verification_token' => 'x', 'verified_at' => now()]);
    $this->app['auth']->forgetGuards();
    $login = $this->get('http://panel.imaginalaweb.co/login')->assertOk()->getContent();
    expect($login)->toContain('<title>Imagina La Web</title>')->and($login)->toContain('"source":"domain"');
    $this->get('http://otro.example.co/login')->assertOk()->assertSee('<title>Imagina Growth</title>', false);
    $this->getJson('http://panel.imaginalaweb.co/api/public/branding')->assertJsonPath('branding.agency', true);

    // Sin marca blanca, el panel sigue con los colores de la plataforma.
    AccountBranding::query()->whereKey($w->agency->id)->update(['white_label' => false]);
    $this->app->forgetScopedInstances();
    $plain = $this->actingAs($w->clientOwnerA)->get('/w/'.$w->a->publicId().'/inicio')->assertOk()->getContent();
    expect($plain)->toContain('<title>Imagina Growth</title>');
    expect(Presenters::branding($w->a))->toMatchArray(['agency' => true, 'panel_color' => null]);
});

it('los manifiestos de la app instalada llevan la marca y siguen siendo la misma app', function () {
    $base = json_decode((string) file_get_contents(resource_path('brand/manifest.json')), true);
    $system = $this->get('/inbox.webmanifest')->assertOk();
    expect($system->headers->get('Content-Type'))->toBe('application/manifest+json')
        ->and($system->json())->toBe($base['manifest']);
    // Uno solo y sin color (0.39.0): la barra de gestos de Android sigue el modo del celular. Las direcciones de antes
    // (que guardaron las apps ya instaladas) dan el mismo.
    expect($system->json())->not->toHaveKey('theme_color')->not->toHaveKey('background_color');
    expect($this->get('/inbox-light.webmanifest')->assertOk()->json())->toBe($base['manifest'])
        ->and($this->get('/inbox-dark.webmanifest')->assertOk()->json())->toBe($base['manifest']);

    $this->actingAs($this->admin)->putJson('/api/platform/branding', ['name' => 'Acme Growth'])->assertOk();
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/icon', ['file' => brandPng(512, 512)])->assertOk();
    $this->app->forgetScopedInstances();
    $branded = $this->get('/inbox.webmanifest')->assertOk()->json();
    expect($branded['name'])->toBe('Acme Growth · Bandeja')
        ->and($branded['id'])->toBe('/')
        ->and(array_column($branded['icons'], 'sizes'))->toBe(['192x192', '512x512', '192x192', '512x512'])
        ->and(array_column($branded['icons'], 'purpose'))->toBe(['any', 'any', 'maskable', 'maskable'])
        ->and($branded['icons'][0]['src'])->toStartWith('/marca/icon-192-')
        ->and($branded['icons'][2]['src'])->toStartWith('/marca/adaptable/icon-192-');
});

it('el favicon generado y /favicon.ico', function () {
    $svg = $this->get('/marca/auto.svg?c=0F766E&l=A')->assertOk();
    expect($svg->headers->get('Content-Type'))->toStartWith('image/svg+xml')
        ->and($svg->getContent())->toContain('fill="#0F766E"')->toContain('>A</text>')
        ->and($svg->headers->get('Cache-Control'))->toContain('immutable');
    $this->get('/marca/auto.svg?c=zzz')->assertNotFound();
    $this->get('/marca/auto.svg?c=0F766E&l=%3Cscript%3E')->assertNotFound();

    $this->get('/favicon.ico')->assertRedirect('/marca/auto.svg?c=6051D9');
});

it('«Volver a lo de fábrica» deja todo como Imagina Growth y borra los archivos', function () {
    $this->actingAs($this->admin)->putJson('/api/platform/branding', ['name' => 'Acme', 'primary_color' => '#E11D48', 'radius' => 'round'])->assertOk();
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/logo_light', ['file' => brandPng(300, 80)])->assertOk();
    expect(Storage::disk('local')->files('brand'))->not->toBe([]);

    $this->actingAs($this->admin)->postJson('/api/platform/branding/reset')->assertOk()
        ->assertJsonPath('branding.factory', true)->assertJsonPath('branding.display_name', 'Imagina Growth');
    expect(Storage::disk('local')->files('brand'))->toBe([])
        ->and(DB::table('platform_branding')->count())->toBe(0)
        ->and(app(PlatformBrandStore::class)->current()->css())->toBe('');
});
