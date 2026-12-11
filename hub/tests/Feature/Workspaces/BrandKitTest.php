<?php

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Workspaces\Actions\DetectBrandKit;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Jobs\DetectBrandKitJob;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandDetector;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\BrandLogo;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Kit de marca (0.30.0, revisión de módulos A10, modulos.md M01): el logo subido sin metadatos, el color, lo que se lee
 * de la web al conectar (solo llena lo vacío) y su uso por defecto en los widgets nuevos, el chat y los correos.
 */

/** Un PNG de prueba de w × h en un color. */
function brandKitPng(int $w = 120, int $h = 60, array $rgb = [225, 29, 72]): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, ...$rgb));
    ob_start();
    imagepng($img);

    return (string) ob_get_clean();
}

/** Un JPG con un segmento EXIF (APP1) que lleva un texto «secreto». */
function brandKitJpegWithExif(string $secret): string
{
    $img = imagecreatetruecolor(200, 80);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, 20, 80, 160));
    ob_start();
    imagejpeg($img, null, 90);
    $jpg = (string) ob_get_clean();
    $payload = "Exif\0\0".$secret;
    $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

    return substr($jpg, 0, 2).$app1.substr($jpg, 2);
}

function brandKitHtml(): string
{
    return <<<'HTML'
<!doctype html><html><head>
<meta name="theme-color" content="#0F766E">
<link rel="stylesheet" href="/wp-content/uploads/elementor/css/post-12.css">
<link rel="stylesheet" href="https://cdn.otro.com/fonts.css">
<meta property="og:image" content="https://tienda.co/foto.jpg">
<style>:root{--e-global-color-primary:#E11D48;--e-global-color-text:#333333}.btn{background:#E11D48}.x{color:#2563EB}.y{color:#2563eb}</style>
</head><body><header><a href="/"><img class="custom-logo" src="/wp-content/uploads/logo.png" alt="Pinturas"></a></header></body></html>
HTML;
}

beforeEach(function () {
    Storage::fake('local');
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->base = "/api/w/{$this->ws->publicId()}/brand-kit";
});

it('lee el color, la paleta, las hojas y los logos de la portada en orden de confianza', function () {
    $found = BrandDetector::fromHtml(brandKitHtml(), 'https://tienda.co/');

    expect($found['theme_color'])->toBe('#0F766E')
        ->and($found['stylesheets'])->toBe(['https://tienda.co/wp-content/uploads/elementor/css/post-12.css'])
        ->and($found['logos'][0])->toBe(['url' => 'https://tienda.co/wp-content/uploads/logo.png', 'source' => 'custom_logo'])
        ->and(collect($found['logos'])->firstWhere('source', 'og_image')['url'] ?? null)->toBe('https://tienda.co/foto.jpg');

    $colors = BrandDetector::pickColors($found['theme_color'], $found['css']);
    // La variable de Elementor manda sobre el theme-color; el azul que se repite queda en la paleta.
    expect($colors['color'])->toBe('#E11D48')
        ->and($colors['colors'])->toContain('#0F766E', '#2563EB')
        ->and(BrandDetector::pickColors(null, '.a{color:#fff}.b{color:#fefefe}')['color'])->toBeNull();
});

it('al conectar el sitio lee la marca en la cola, y no en las pruebas de siempre', function () {
    Queue::fake();
    $connect = function (): void {
        $nonce = Str::lower(Str::random(32));
        $code = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/sites/connect-codes", [
            'site_url' => 'https://tienda.co', 'nonce' => $nonce, 'return_url' => 'https://tienda.co/wp-admin/admin.php?page=imagina-growth',
            'platform' => 'woocommerce', 'name' => 'Pinturas',
        ])->assertCreated()->json('code');
        $this->postJson('/api/connect/exchange', ['code' => $code, 'nonce' => $nonce, 'site_url' => 'https://tienda.co',
            'rest_url' => 'https://tienda.co/wp-json/imagina-growth/v1/', 'platform' => 'woocommerce', 'name' => 'Pinturas',
            'plugin_version' => '0.1.10', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->assertOk();
    };

    // phpunit.xml lo apaga: conectar no llama a la web del sitio.
    $connect();
    Queue::assertNotPushed(DetectBrandKitJob::class);

    config(['igr.brand_kit.detect_on_connect' => true]);
    $connect();
    Queue::assertPushed(DetectBrandKitJob::class, fn (DetectBrandKitJob $job) => $job->workspaceId() === $this->ws->id);
});

it('toma el color y el logo de la web solo si están vacíos y pide confirmarlos', function () {
    Http::fake([
        'tienda.co/' => Http::response(brandKitHtml(), 200, ['Content-Type' => 'text/html']),
        'tienda.co/wp-content/uploads/elementor/css/post-12.css' => Http::response('.boton{background:#E11D48}', 200, ['Content-Type' => 'text/css']),
        'tienda.co/wp-content/uploads/logo.png' => Http::response(brandKitPng(), 200, ['Content-Type' => 'image/png']),
    ]);

    $detected = app(DetectBrandKit::class)->handle($this->ws, 'https://tienda.co/');
    $ws = $this->ws->fresh();

    expect($detected['status'])->toBe('ok')
        ->and($detected['applied'])->toBe(['color', 'logo'])
        ->and($detected['reviewed'])->toBeFalse()
        ->and(BrandKit::color($ws))->toBe('#E11D48')
        ->and(BrandKit::logoFile($ws))->toMatch('/^'.BrandLogo::FILE_PATTERN.'$/')
        ->and(BrandKit::logoUrl($ws))->toEndWith('/marca/negocio/'.BrandKit::logoFile($ws));

    $this->actingAs($this->owner)->getJson($this->base)->assertOk()
        ->assertJsonPath('color', '#E11D48')->assertJsonPath('text', '#FFFFFF')
        ->assertJsonPath('logo_uploaded', true)->assertJsonPath('detected.applied', ['color', 'logo'])->assertJsonPath('detected.reviewed', false);
    $this->actingAs($this->owner)->postJson("{$this->base}/confirm")->assertOk()->assertJsonPath('detected.reviewed', true);

    // Lo que la persona ya guardó nunca se pisa: otra lectura con otro color no lo cambia.
    $this->actingAs($this->owner)->putJson($this->base, ['color' => '#123456'])->assertOk()->assertJsonPath('color', '#123456');
    $again = app(DetectBrandKit::class)->handle($this->ws->fresh(), 'https://tienda.co/');
    expect($again['applied'])->toBe([])->and($again['reviewed'])->toBeTrue()
        ->and(BrandKit::color($this->ws->fresh()))->toBe('#123456');
});

it('no baja un logo si ya escribieron la dirección de uno, y una web caída queda como falla', function () {
    $settings = $this->ws->settings ?? [];
    $settings['business_profile'] = ['logo_url' => 'https://cdn.tienda.co/mi-logo.png'];
    $this->ws->forceFill(['settings' => $settings])->save();
    Http::fake([
        'tienda.co/' => Http::response(brandKitHtml(), 200, ['Content-Type' => 'text/html']),
        'tienda.co/*' => Http::response(brandKitPng(), 200, ['Content-Type' => 'image/png']),
        'caida.co/*' => Http::response('', 500),
    ]);

    $detected = app(DetectBrandKit::class)->handle($this->ws, 'https://tienda.co/');
    expect($detected['applied'])->toBe(['color'])
        ->and(BrandKit::logoFile($this->ws->fresh()))->toBeNull()
        ->and(BrandKit::logoUrl($this->ws->fresh()))->toBe('https://cdn.tienda.co/mi-logo.png');

    $other = $this->workspaceFor($this->owner, 'Otro');
    $failed = app(DetectBrandKit::class)->handle($other, 'https://caida.co/');
    expect($failed['status'])->toBe('failed')->and($failed['error'])->toBe('http_error')
        ->and(BrandKit::color($other->fresh()))->toBeNull();
});

it('sube el logo como PNG nuevo sin los metadatos de la foto y lo sirve público', function () {
    $jpg = brandKitJpegWithExif('GPS-4.6097,-74.0817');
    expect($jpg)->toContain('GPS-4.6097');

    $res = $this->actingAs($this->owner)->post("{$this->base}/logo", ['logo' => UploadedFile::fake()->createWithContent('logo.jpg', $jpg)], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('logo_uploaded', true);
    $file = BrandKit::logoFile($this->ws->fresh());
    $stored = Storage::disk('local')->get(BrandLogo::DIR.'/'.$file);

    expect($stored)->toStartWith("\x89PNG")->not->toContain('GPS-4.6097')->not->toContain('Exif')
        ->and($res->json('logo_url'))->toEndWith('/marca/negocio/'.$file);

    $this->get('/marca/negocio/'.$file)->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
    $this->get('/marca/negocio/logo-000000000000000000000000.png')->assertNotFound();
    $this->get('/marca/negocio/..%2F..%2F.env')->assertNotFound();

    // Cambiarlo borra el de antes; quitarlo lo borra.
    $this->actingAs($this->owner)->post("{$this->base}/logo", ['logo' => UploadedFile::fake()->createWithContent('otro.png', brandKitPng(300, 100, [10, 10, 10]))], ['Accept' => 'application/json'])->assertOk();
    expect(Storage::disk('local')->exists(BrandLogo::DIR.'/'.$file))->toBeFalse();
    $newer = BrandKit::logoFile($this->ws->fresh());
    $this->actingAs($this->owner)->deleteJson("{$this->base}/logo")->assertOk()->assertJsonPath('logo_uploaded', false);
    expect(Storage::disk('local')->exists(BrandLogo::DIR.'/'.$newer))->toBeFalse();
});

it('rechaza un SVG, uno muy pesado o muy pequeño, y un color mal escrito', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
    $this->actingAs($this->owner)->post("{$this->base}/logo", ['logo' => UploadedFile::fake()->createWithContent('logo.png', $svg)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('logo');
    $this->actingAs($this->owner)->post("{$this->base}/logo", ['logo' => UploadedFile::fake()->createWithContent('logo.png', brandKitPng(200, 10))], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('logo');
    $this->actingAs($this->owner)->post("{$this->base}/logo", ['logo' => UploadedFile::fake()->create('logo.png', 3000, 'image/png')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('logo');
    $this->actingAs($this->owner)->putJson($this->base, ['color' => 'rojo'])->assertUnprocessable()->assertJsonValidationErrors('color');
    $this->actingAs($this->owner)->postJson("{$this->base}/logo", ['from' => 'detected'])->assertUnprocessable()->assertJsonValidationErrors('from');

    expect(BrandKit::raw($this->ws->fresh()))->toBe([]);
});

it('solo quien administra el negocio cambia la marca; volver a leer pide una web conectada', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->putJson($this->base, ['color' => '#123456'])->assertForbidden();
    $this->actingAs($agent)->deleteJson("{$this->base}/logo")->assertForbidden();

    Queue::fake();
    $this->actingAs($this->owner)->postJson("{$this->base}/detect")->assertUnprocessable()->assertJsonValidationErrors('site');
    $this->connectedSite($this->ws);
    $this->actingAs($this->owner)->postJson("{$this->base}/detect")->assertAccepted()->assertJsonPath('detected.running', true);
    Queue::assertPushed(DetectBrandKitJob::class);
});

it('los widgets nuevos, el chat de la web y los correos de la biblioteca salen con el color de la marca', function () {
    $this->actingAs($this->owner)->putJson($this->base, ['color' => '#E11D48'])->assertOk();
    $url = "/api/w/{$this->ws->publicId()}/onsite/widgets";

    $popup = $this->actingAs($this->owner)->postJson($url, ['name' => 'Popup', 'kind' => 'popup'])->assertCreated()->json('id');
    $bar = $this->actingAs($this->owner)->postJson($url, ['name' => 'Barra', 'kind' => 'bar'])->assertCreated()->json('id');
    $chat = $this->actingAs($this->owner)->postJson($url, ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    $wa = $this->actingAs($this->owner)->postJson($url, ['name' => 'WA', 'kind' => 'wa_widget'])->assertCreated()->json('id');
    $design = fn (string $id) => app(CurrentWorkspace::class)->run($this->ws, fn () => OnsiteWidget::findByPublicId($id)->design);

    expect($design($popup)['theme'])->toMatchArray(['accent' => '#E11D48', 'accent_text' => '#FFFFFF'])
        ->and($design($bar)['theme'])->toMatchArray(['background' => '#E11D48', 'text' => '#FFFFFF', 'accent_text' => '#E11D48'])
        ->and($design($chat)['color'])->toBe('#E11D48')
        ->and($design($wa)['theme']['accent'] ?? null)->not->toBe('#E11D48');

    $branded = TemplateLibrary::attributes('abandoned_cart_1', null, [], '#E11D48');
    $plain = TemplateLibrary::attributes('abandoned_cart_1');
    expect($branded['body_html'])->toContain('background:#E11D48;color:#FFFFFF')->not->toContain('#111828')->not->toContain('#fffffe')
        ->and($branded['body_mjml'])->toContain('background-color="#E11D48" color="#FFFFFF"')
        ->and($plain['body_html'])->toContain('background:#111827;color:#ffffff')->not->toContain('#111828');
    // Un color claro lleva el texto oscuro.
    expect(TemplateLibrary::attributes('abandoned_cart_1', null, [], '#FACC15')['body_html'])->not->toContain('background:#FACC15;color:#FFFFFF');

    $installed = TemplateLibrary::install($this->ws->fresh(), 'abandoned_cart_1');
    expect($installed->body_html)->toContain('background:#E11D48');
    $me = $this->actingAs($this->owner->fresh())->getJson('/api/me')->assertOk();
    expect(collect($me->json('workspaces'))->firstWhere('id', $this->ws->publicId())['brand_kit']['color'])->toBe('#E11D48');
});

it('el logo subido es el de los correos (tienda.logo) antes que la dirección escrita', function () {
    $settings = $this->ws->settings ?? [];
    $settings['business_profile'] = ['logo_url' => 'https://cdn.tienda.co/escrito.png'];
    $this->ws->forceFill(['settings' => $settings])->save();
    $logo = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => TemplateVariables::store(Workspace::query()->findOrFail($this->ws->id))['logo']);
    expect($logo())->toBe('https://cdn.tienda.co/escrito.png');

    $this->actingAs($this->owner)->post("{$this->base}/logo", ['logo' => UploadedFile::fake()->createWithContent('logo.png', brandKitPng())], ['Accept' => 'application/json'])->assertOk();
    expect($logo())->toContain('/marca/negocio/logo-');
});
