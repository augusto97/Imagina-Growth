<?php

use App\Domain\Onsite\Preview\WidgetBundles;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

/*
 * 0.67.0, seguridad F24 (y la segunda capa de E1): el panel lleva una CSP con `script-src` estricto. Solo corren los
 * archivos del hub, los guiones del HTML con el nonce de la petición y el SDK de Meta; ningún guion en línea sin nonce
 * ni `eval`. La vista previa de widgets (srcdoc que hereda la política) ya no lleva guiones en línea.
 */

/** @return array{0: string, 1: string} la política y el nonce que trae */
function panelCsp($response): array
{
    $csp = (string) $response->headers->get('Content-Security-Policy');
    preg_match("/'nonce-([A-Za-z0-9]+)'/", $csp, $m);

    return [$csp, $m[1] ?? ''];
}

it('la SPA solo corre guiones del hub, con el nonce de la petición o del SDK de Meta', function () {
    $this->withoutVite(); // en la CI no hay public/build

    $res = $this->get('/login')->assertOk();
    [$csp, $nonce] = panelCsp($res);

    expect($csp)->toStartWith("object-src 'none'; base-uri 'self'; frame-ancestors 'self'; script-src 'self' ")
        ->toContain("'nonce-{$nonce}'")
        ->toContain('https://connect.facebook.net')
        ->not->toContain("'unsafe-inline'")
        ->not->toContain("'unsafe-eval'")
        ->and(strlen($nonce))->toBeGreaterThanOrEqual(32);

    // Los dos guiones en línea de app.blade.php llevan el nonce de esta respuesta; ninguno va sin él.
    preg_match_all('/<script\b[^>]*>/i', $res->getContent(), $tags);
    expect($tags[0])->toHaveCount(2);
    foreach ($tags[0] as $tag) {
        expect($tag)->toContain('nonce="'.$nonce.'"');
    }

    // Cada petición trae otro nonce.
    [, $other] = panelCsp($this->get('/login'));
    expect($other)->not->toBe($nonce)->not->toBe('');
});

it('el guion de Google para elegir una hoja solo se permite si la plataforma puso su clave (0.90.0)', function () {
    $this->withoutVite();
    config(['igr-connections.google.client_id' => '123456789012-abc.apps.googleusercontent.com', 'igr-connections.google.picker_key' => null]);
    expect(panelCsp($this->get('/login')->assertOk())[0])->not->toContain('apis.google.com');

    config(['igr-connections.google.picker_key' => 'AIza-de-prueba']);
    expect(panelCsp($this->get('/login')->assertOk())[0])->toContain(' https://apis.google.com')->not->toContain("'unsafe-eval'")
        // Su ventana es un marco de docs.google.com: el panel no limita los marcos que abre.
        ->not->toContain('frame-src')->not->toContain('default-src')->not->toContain('child-src');
});

it('el build de Vite sale con el nonce de la cabecera', function () {
    // Un manifiesto mínimo en una carpeta propia: @vite pone el nonce en el guion y la hoja.
    $dir = 'igr-csp-test-'.bin2hex(random_bytes(4));
    @mkdir(public_path($dir), 0755, true);
    file_put_contents(public_path($dir.'/manifest.json'), json_encode([
        'resources/js/main.tsx' => ['file' => 'assets/main-abc.js', 'src' => 'resources/js/main.tsx', 'isEntry' => true],
        'resources/css/app.css' => ['file' => 'assets/app-abc.css', 'src' => 'resources/css/app.css', 'isEntry' => true],
    ]));

    try {
        Vite::useBuildDirectory($dir);
        $res = $this->get('/login')->assertOk();
    } finally {
        @unlink(public_path($dir.'/manifest.json'));
        @rmdir(public_path($dir));
    }

    [, $nonce] = panelCsp($res);
    expect($res->getContent())->toMatch('#<script type="module" src="[^"]*/'.$dir.'/assets/main-abc\.js" nonce="'.$nonce.'"#')
        ->and(preg_match_all('/<script\b(?![^>]*nonce="'.$nonce.'")[^>]*>/i', $res->getContent()))->toBe(0);
});

it('solo Horizon, que compila sus plantillas con Function, lleva unsafe-eval', function () {
    $admin = $this->userWith2fa(['is_platform_admin' => true]);

    $res = $this->actingAs($admin)->get('/horizon')->assertOk();
    [$csp, $nonce] = panelCsp($res);
    expect($csp)->toContain("'unsafe-eval'")
        ->and($res->getContent())->toContain('<script type="module" nonce="'.$nonce.'"');

    // Sin permiso también lleva la política, y fuera de Horizon no hay unsafe-eval.
    [$denied] = panelCsp($this->actingAs($this->userWith2fa())->get('/horizon')->assertForbidden());
    expect($denied)->toContain('script-src');
    $this->withoutVite();
    [$spa] = panelCsp($this->actingAs($admin)->get('/inicio')->assertOk());
    expect($spa)->not->toContain("'unsafe-eval'");
});

it('los orígenes extra de la configuración solo entran si son un origen https limpio', function () {
    $this->withoutVite();
    config(['igr.csp.script_hosts' => [
        'https://challenges.cloudflare.com/',
        "https://x.example.com; script-src 'unsafe-inline'",
        'http://inseguro.example.com',
        "'unsafe-inline'",
        '*',
        'https://*.example.org',
    ]]);

    [$csp] = panelCsp($this->get('/login'));

    expect($csp)->toContain(' https://challenges.cloudflare.com')
        ->toContain(' https://*.example.org')
        ->not->toContain('x.example.com')
        ->not->toContain('inseguro')
        ->not->toContain("'unsafe-inline'")
        ->and(substr_count($csp, 'script-src'))->toBe(1)
        ->and(explode(' ', explode('script-src ', $csp)[1]))->not->toContain('*');
});

it('una página de error con app.debug conserva la política de antes', function () {
    Route::middleware('web')->get('/internal/igr-csp-falla', fn () => throw new RuntimeException('falla'));
    config(['app.debug' => true]);

    $res = $this->get('/internal/igr-csp-falla')->assertStatus(500);
    expect($res->headers->get('Content-Security-Policy'))->toBe("object-src 'none'; base-uri 'self'; frame-ancestors 'self'");

    config(['app.debug' => false]);
    [$csp] = panelCsp($this->get('/internal/igr-csp-falla')->assertStatus(500));
    expect($csp)->toContain('script-src');
});

it('la vista previa de widgets no trae guiones en línea: el guion que la prepara es un archivo del hub', function () {
    $this->useIngestInfrastructure();
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $this->connectedSite($ws);
    WidgetBundles::forget();
    $base = "/api/w/{$ws->publicId()}/onsite";
    $w = $this->actingAs($owner)->postJson("{$base}/widgets", ['name' => 'Prueba', 'kind' => 'popup'])->assertCreated()->json();

    $html = $this->actingAs($owner)->postJson("{$base}/widgets/{$w['id']}/preview", [])->assertOk()->json('html');

    // Cada <script> es un archivo del hub o los datos en JSON (que no corren); la política del srcdoc no tiene nonce.
    preg_match_all('/<script\b[^>]*>/i', $html, $tags);
    expect($tags[0])->toHaveCount(3);
    foreach ($tags[0] as $tag) {
        expect(str_contains($tag, ' src="'.url('/onsite-preview/')) || str_contains($tag, 'type="application/json"'))->toBeTrue($tag);
    }
    expect($html)->toContain('<script src="'.WidgetBundles::bootUrl().'"></script>')
        ->and(html_entity_decode($html, ENT_QUOTES))->toContain('script-src '.rtrim(url('/'), '/').';')->not->toContain("'nonce-");

    $boot = $this->get('/onsite-preview/igr-preview.js?v='.WidgetBundles::bootVersion())->assertOk();
    expect($boot->headers->get('Content-Type'))->toStartWith('text/javascript')
        ->and($boot->headers->get('Cache-Control'))->toContain('immutable')
        ->and($boot->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and((string) $boot->baseResponse->getFile()->getContent())->toContain("getElementById('igr-preview-data')")
        ->and($this->get('/onsite-preview/igr-preview.js')->headers->get('Cache-Control'))->not->toContain('immutable');
});
