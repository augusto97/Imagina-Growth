<?php

use App\Domain\Agency\Models\AccountBranding;
use App\Domain\Agency\Models\CustomDomain;
use App\Domain\Platform\Branding\BrandPalette;
use App\Domain\Platform\Branding\PlatformBrandStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Agency\AgencyWorld;

/*
 * Los íconos de la app instalada (0.36.2): Android achica un ícono solo «any» y le pone fondo blanco (el borde blanco
 * que se veía en el celular). El manifiesto lleva siempre PNG y uno «maskable» que llena todo el cuadro: el generado
 * con el color y la inicial (`/marca/auto.png`) o el ícono subido sobre el color de su borde (`/marca/adaptable/…`).
 */

beforeEach(function () {
    Storage::fake('local');
    $this->admin = $this->userWith2fa(['is_platform_admin' => true]);
    app(PlatformBrandStore::class)->forget();
});

/** @return array{0: int, 1: int, 2: int, 3: int} r, g, b y alfa de GD (0 opaco, 127 transparente) */
function iconPixel(string $png, int $x, int $y): array
{
    $img = imagecreatefromstring($png);
    expect($img)->not->toBeFalse();
    $c = imagecolorat($img, $x, $y);

    return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF, ($c >> 24) & 0x7F];
}

/** Un ícono cuadrado de prueba: lleno de un color, o un círculo de color sobre fondo transparente. */
function iconUpload(bool $loose): UploadedFile
{
    $img = imagecreatetruecolor(512, 512);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    imagefill($img, 0, 0, (int) imagecolorallocatealpha($img, 0, 0, 0, $loose ? 127 : 0));
    $teal = (int) imagecolorallocate($img, 4, 117, 131);
    if ($loose) {
        imagefilledellipse($img, 256, 256, 300, 300, $teal);
    } else {
        imagefilledrectangle($img, 0, 0, 511, 511, $teal);
    }
    ob_start();
    imagepng($img);

    return UploadedFile::fake()->createWithContent('icono.png', (string) ob_get_clean());
}

it('dibuja la marca en PNG: la adaptable llena el cuadro y la normal deja las esquinas transparentes', function () {
    $maskable = $this->get('/marca/auto.png?c=047583&s=512&m=1')->assertOk();
    expect($maskable->headers->get('Content-Type'))->toBe('image/png')
        ->and($maskable->headers->get('Cache-Control'))->toContain('immutable')
        ->and(getimagesizefromstring((string) $maskable->getContent())[0] ?? null)->toBe(512)
        // Las esquinas, del color de la marca y opacas: Android recorta su forma sin dejar nada blanco.
        ->and(iconPixel((string) $maskable->getContent(), 0, 0))->toBe([4, 117, 131, 0])
        ->and(iconPixel((string) $maskable->getContent(), 511, 511))->toBe([4, 117, 131, 0]);

    $any = (string) $this->get('/marca/auto.png?c=047583&s=192')->assertOk()->getContent();
    expect(getimagesizefromstring($any)[0] ?? null)->toBe(192)
        ->and(iconPixel($any, 0, 0)[3])->toBe(127)
        ->and(array_slice(iconPixel($any, 96, 6), 0, 3))->toBe([4, 117, 131]);

    // Con la inicial también (la fuente de los PDF); la letra va en blanco o casi negro, la de más contraste.
    $letter = (string) $this->get('/marca/auto.png?c=0F766E&l=A&s=512&m=1')->assertOk()->getContent();
    expect(iconPixel($letter, 0, 0))->toBe([15, 118, 110, 0]);
    $inked = 0;
    for ($x = 160; $x < 352; $x += 8) {
        $inked += iconPixel($letter, $x, 300) === [255, 255, 255, 0] ? 1 : 0;
    }
    expect($inked)->toBeGreaterThan(0);

    $this->get('/marca/auto.png?c=zzz&s=512')->assertNotFound();
    $this->get('/marca/auto.png?c=047583&s=100')->assertNotFound();
    $this->get('/marca/auto.png?c=047583')->assertNotFound();
    $this->get('/marca/auto.png?c=047583&s=512&m=2')->assertNotFound();
    $this->get('/marca/auto.png?c=047583&s=512&l=%3Cscript%3E')->assertNotFound();
});

it('con solo el nombre o los colores, el manifiesto lleva los PNG generados con uno adaptable', function () {
    $this->actingAs($this->admin)->putJson('/api/platform/branding', ['name' => 'Acme Growth', 'primary_color' => '#0EA5E9'])->assertOk();
    $this->app->forgetScopedInstances();
    $color = ltrim(BrandPalette::derive('#0EA5E9')['swatches']['primary'], '#');

    foreach (['/inbox-light.webmanifest', '/inbox-dark.webmanifest', '/inbox.webmanifest'] as $url) {
        $icons = $this->get($url)->assertOk()->json('icons');
        expect(array_column($icons, 'purpose'))->toBe(['any', 'any', 'maskable', 'maskable'])
            ->and(array_column($icons, 'type'))->toBe(array_fill(0, 4, 'image/png'))
            ->and(array_column($icons, 'sizes'))->toBe(['192x192', '512x512', '192x192', '512x512'])
            ->and($icons[3]['src'])->toBe("/marca/auto.png?c={$color}&l=A&s=512&m=1");
    }
    foreach ($icons as $icon) {
        $this->get($icon['src'])->assertOk()->assertHeader('Content-Type', 'image/png');
    }
});

it('el ícono subido va también como adaptable, sobre el color de su borde o en blanco si es un logo suelto', function () {
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/icon', ['file' => iconUpload(false)])->assertOk();
    $this->app->forgetScopedInstances();
    $icons = $this->get('/inbox-dark.webmanifest')->assertOk()->json('icons');
    expect(array_column($icons, 'purpose'))->toBe(['any', 'any', 'maskable', 'maskable'])
        ->and($icons[3]['src'])->toStartWith('/marca/adaptable/icon-512-');
    $full = (string) $this->get($icons[3]['src'])->assertOk()->assertHeader('Content-Type', 'image/png')->getContent();
    expect(iconPixel($full, 0, 0))->toBe([4, 117, 131, 0])->and(iconPixel($full, 256, 256))->toBe([4, 117, 131, 0]);

    // Un logo suelto (círculo sobre transparente): fondo blanco que llena el cuadro y el logo dentro de la zona segura.
    $this->actingAs($this->admin)->postJson('/api/platform/branding/assets/icon', ['file' => iconUpload(true)])->assertOk();
    $this->app->forgetScopedInstances();
    $src = $this->get('/inbox-dark.webmanifest')->assertOk()->json('icons.3.src');
    $loose = (string) $this->get($src)->assertOk()->getContent();
    expect(iconPixel($loose, 0, 0))->toBe([255, 255, 255, 0])
        ->and(iconPixel($loose, 256, 256))->toBe([4, 117, 131, 0])
        // A 140 px del centro, el círculo de 300 ya no llega: quedó en el 68 % (zona segura de Android).
        ->and(iconPixel($loose, 256, 256 - 140))->toBe([255, 255, 255, 0]);

    // Solo los PNG del ícono que existen; nada más del disco.
    $this->get('/marca/adaptable/icon-512-0000000000000000.png')->assertNotFound();
    $this->get('/marca/adaptable/logo-light-0000000000000000.png')->assertNotFound();
});

it('la marca blanca de la agencia en su dominio: los PNG con su color y su inicial, y el ícono de iOS', function () {
    $this->withoutVite();
    $w = AgencyWorld::make($this);
    AccountBranding::query()->create(['account_id' => $w->agency->id, 'brand_name' => 'Imagina La Web', 'primary_color' => '#0f766e', 'white_label' => true]);
    CustomDomain::query()->create(['account_id' => $w->agency->id, 'host' => 'panel.imaginalaweb.co', 'purpose' => 'panel', 'status' => 'verified', 'verification_token' => 'x', 'verified_at' => now()]);
    $color = ltrim(BrandPalette::derive('#0F766E')['swatches']['primary'], '#');

    $manifest = $this->get('http://panel.imaginalaweb.co/inbox-dark.webmanifest')->assertOk()->json();
    expect($manifest['name'])->toBe('Imagina La Web · Bandeja')
        ->and(array_column($manifest['icons'], 'purpose'))->toBe(['any', 'any', 'maskable', 'maskable'])
        ->and($manifest['icons'][2]['src'])->toBe("/marca/auto.png?c={$color}&l=I&s=192&m=1");

    $login = $this->get('http://panel.imaginalaweb.co/login')->assertOk()->getContent();
    expect($login)->toContain('rel="apple-touch-icon" href="/marca/auto.png?c='.$color.'&amp;l=I&amp;s=192&amp;m=1"');
});
