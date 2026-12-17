<?php

use App\Domain\Onsite\Preview\WidgetBundles;
use App\Domain\Onsite\Preview\WidgetPreview;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Vista previa fiel (0.30.0, revisión de módulos W1): el borrador sin guardar pintado con el paquete del plugin en una
// página de ejemplo, sin que nada salga de ella.
beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
    WidgetBundles::forget();
});

afterEach(function () {
    WidgetBundles::forget();
});

/** Crea un widget del tipo (con lo de fábrica) y devuelve su forma en la API. */
function livePreviewWidget($test, string $kind): array
{
    return $test->actingAs($test->owner)->postJson("{$test->base}/widgets", ['name' => 'Prueba', 'kind' => $kind])->assertCreated()->json();
}

/** Lo que el guion de la página lee: la configuración del widget, la página y lo que responde el envío de ejemplo. */
function livePreviewData(string $html): array
{
    preg_match('#<script type="application/json" id="igr-preview-data">(.*?)</script>#s', $html, $m);

    return json_decode($m[1] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
}

it('sirve el runtime y los paquetes del plugin, y nada más de la carpeta', function () {
    $runtime = $this->get('/onsite-preview/igr-widgets.js?v='.WidgetBundles::version())->assertOk();
    expect($runtime->headers->get('Content-Type'))->toStartWith('text/javascript')
        ->and($runtime->headers->get('Cross-Origin-Resource-Policy'))->toBe('cross-origin')
        ->and($runtime->headers->get('Cache-Control'))->toContain('immutable')
        ->and((string) $runtime->baseResponse->getFile()->getContent())->toBe(file_get_contents(base_path('../connector/assets/igr-widgets.js')));
    expect($this->get('/onsite-preview/igr-w-wa.js')->assertOk()->headers->get('Cache-Control'))->not->toContain('immutable');

    $this->get('/onsite-preview/tracker.min.js')->assertNotFound();
    $this->get('/onsite-preview/igr-w-nada.js')->assertNotFound();
    $this->get('/onsite-preview/..%2Fimagina-growth-connector.php')->assertNotFound();
});

it('pinta el borrador sin guardar con el paquete del plugin, en el momento y sin salir de la página', function () {
    $w = livePreviewWidget($this, 'popup');
    $variants = $w['variants'];
    $variants[0]['content']['title'] = 'Borrador sin guardar';
    $html = $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$w['id']}/preview", ['variants' => $variants, 'targeting' => ['devices' => ['mobile']]])
        ->assertOk()->assertJsonPath('reason', null)->json('html');

    // Una CSP que no deja conectar a ningún lado, solo los archivos del hub: el guion que la prepara y los paquetes
    // (sin guiones en línea desde 0.67.0, F24).
    expect(html_entity_decode($html, ENT_QUOTES))->toContain("connect-src 'none'")->toContain("form-action 'none'")->toMatch('#script-src http[^ ;]+;#')
        ->toContain('<script src="'.WidgetBundles::bootUrl().'"></script>')
        ->toContain('<script src="'.WidgetBundles::runtimeUrl().'"></script>');
    $data = livePreviewData($html);
    $entry = $data['widgets']['widgets'][0];
    expect($entry['id'])->toBe($w['id'])
        ->and($entry['content']['title'])->toBe('Borrador sin guardar')
        // Las reglas no aplican en la vista previa: se muestra ya, en cualquier dispositivo y sin frecuencia.
        ->and($entry['targeting'])->toMatchArray(['trigger' => ['type' => 'immediate', 'value' => null], 'devices' => [], 'page_types' => [], 'frequency' => ['max_views' => 0, 'cooldown_days' => 0]])
        ->and($data['config']['widgetsUrl'])->toStartWith('https://preview.invalid/')
        ->and($data['config']['widgetsJs'])->toBe(WidgetBundles::runtimeUrl())
        ->and($data['page'])->toMatchArray(['type' => 'product'])
        // El envío de ejemplo: el mensaje de éxito y un cupón de muestra con el prefijo y el descuento del de verdad.
        ->and($data['sample']['success'])->toBe($entry['content']['success'])
        ->and($data['sample']['coupon'])->toMatchArray(['code' => 'BIENVENIDA-7K2Q9', 'description' => '10% de descuento']);

    // Nada se guardó.
    $saved = $this->actingAs($this->owner)->getJson("{$this->base}/widgets/{$w['id']}")->assertOk();
    expect($saved->json('variants.0.content.title'))->toBe($w['variants'][0]['content']['title']);
});

it('muestra la variante elegida', function () {
    $w = livePreviewWidget($this, 'bar');
    $a = $w['variants'][0];
    $b = ['key' => 'b', 'weight' => 50, 'design' => $a['design'], 'content' => ['title' => 'La variante B'] + $a['content']];
    $res = $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$w['id']}/preview", ['variants' => [['weight' => 50] + $a, $b], 'variant' => 1])->assertOk();
    $entry = livePreviewData($res->json('html'))['widgets']['widgets'][0];
    expect($entry['variants'])->toHaveCount(1)->and($entry['content']['title'])->toBe('La variante B');
});

it('la ruleta trae sus premios con su peso y cupón, y el quiz sus reglas con los productos del catálogo', function () {
    $wheel = livePreviewWidget($this, 'spin_wheel');
    $sample = livePreviewData($this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$wheel['id']}/preview", [])->assertOk()->json('html'))['sample'];
    expect(array_column($sample['prizes'], 'key'))->toBe(['p5', 'p10', 'envio', 'p20'])
        ->and($sample['prizes'][0])->toMatchArray(['label' => '5%', 'weight' => 50])
        ->and($sample['prizes'][2]['coupon'])->toMatchArray(['code' => 'RULETA-7K2Q9', 'description' => 'Envío gratis']);

    foreach ([['88', 'Vinilo tipo 1', 'Pintuco', 9], ['89', 'Esmalte', 'Sika', 5]] as [$id, $name, $brand, $sold]) {
        DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => $id, 'type' => 'simple',
            'name' => $name, 'permalink' => "https://tienda.co/p/{$id}", 'image_url' => "https://tienda.co/img/{$id}.jpg", 'brand' => $brand, 'price' => '90000.00', 'currency' => 'COP',
            'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => md5($id), 'purchases_30d' => $sold, 'created_at' => now(), 'updated_at' => now()]);
    }
    $quiz = livePreviewWidget($this, 'quiz');
    $draft = ['questions' => [['id' => 'q1', 'text' => '¿Para qué?', 'options' => [['key' => 'casa', 'label' => 'Casa'], ['key' => 'taller', 'label' => 'Taller']]]],
        'outcomes' => ['rules' => [['label' => 'Sika', 'match' => ['q1' => ['taller']], 'products' => ['brands' => ['Sika']], 'message' => 'Para tu taller']],
            'fallback' => ['products' => ['product_ids' => ['88']], 'message' => 'Te va a gustar'], 'limit' => 3]];
    $html = $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$quiz['id']}/preview", ['quiz' => $draft])->assertOk()->json('html');
    $data = livePreviewData($html);
    expect($data['widgets']['widgets'][0]['quiz']['questions'][0]['text'])->toBe('¿Para qué?')
        ->and($data['sample']['quiz']['rules'][0])->toMatchArray(['match' => ['q1' => ['taller']], 'message' => 'Para tu taller'])
        ->and(array_column($data['sample']['quiz']['rules'][0]['products'], 'id'))->toBe(['89'])
        ->and(array_column($data['sample']['quiz']['fallback']['products'], 'name'))->toBe(['Vinilo tipo 1'])
        // La página de ejemplo es la ficha del producto más vendido, con su foto.
        ->and($data['page']['product']['name'])->toBe('Vinilo tipo 1')
        ->and($data['productUrl'])->toBe('https://tienda.co/p/88')
        ->and($html)->toContain('src="https://tienda.co/img/88.jpg"');
    // El quiz guardado no cambió.
    expect($this->actingAs($this->owner)->getJson("{$this->base}/widgets/{$quiz['id']}")->json('quiz.questions.0.text'))->not->toBe('¿Para qué?');
});

it('el formulario incrustado va en su espacio de la página y la bienvenida de referido con un código de ejemplo', function () {
    $form = livePreviewWidget($this, 'embedded_form');
    $html = $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$form['id']}/preview", [])->assertOk()->json('html');
    expect($html)->toContain('data-igr-slot="form"')->toContain(e(json_encode(['widgetId' => $form['id']])));

    $welcome = livePreviewWidget($this, 'referral_welcome');
    $data = livePreviewData($this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$welcome['id']}/preview", [])->assertOk()->json('html'));
    expect(urldecode($data['cookie']))->toContain('"referral_code":"'.WidgetPreview::SAMPLE_REFERRAL.'"');
});

it('sin tienda, el formulario se ve sobre la portada de un negocio de servicios y no sobre una ficha de producto (0.61.0)', function () {
    $form = livePreviewWidget($this, 'embedded_form');
    $html = $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$form['id']}/preview", ['page' => 'service'])->assertOk()->json('html');
    expect($html)->toContain('Nuestros servicios')->toContain('Agenda tu valoración sin costo')->toContain('data-igr-slot="form"')
        ->not->toContain('Agregar al carrito')->not->toContain('class="cart"')
        ->and(livePreviewData($html)['page'])->toBe(['type' => 'other']);

    // Sin `page` (o con uno que no existe) sigue la ficha de producto de siempre.
    $store = $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$form['id']}/preview", ['page' => 'otra'])->assertOk()->json('html');
    expect($store)->toContain('Agregar al carrito')->not->toContain('Nuestros servicios');

    // La miniatura de la galería también.
    $thumb = $this->actingAs($this->owner)->getJson("{$this->base}/templates/exit_coupon/preview?page=service")->assertOk()->json('html');
    expect($thumb)->toContain('Nuestros servicios')->not->toContain('Agregar al carrito');
});

it('el botón de WhatsApp sin número se pinta con uno de ejemplo y aparece enseguida (0.59.0)', function () {
    $wa = livePreviewWidget($this, 'wa_widget');
    $variants = [['design' => ['appear' => 'time', 'appear_after' => 30] + $wa['variants'][0]['design'], 'content' => $wa['variants'][0]['content']]];
    $entry = livePreviewData($this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$wa['id']}/preview", ['variants' => $variants])->assertOk()->json('html'))['widgets']['widgets'][0];

    expect($entry['wa']['number'])->toBe(WidgetPreview::SAMPLE_WA_NUMBER)
        ->and($entry['design'])->not->toHaveKey('appear')
        ->and($entry['variants'][0]['design'])->not->toHaveKey('appear');

    // Con su número, el suyo.
    $variants[0]['content']['wa']['number'] = '573001234567';
    $entry = livePreviewData($this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$wa['id']}/preview", ['variants' => $variants])->assertOk()->json('html'))['widgets']['widgets'][0];
    expect($entry['wa']['number'])->toBe('573001234567');
});

it('valida el borrador como al guardar, no pinta el chat de la web y avisa si faltan los paquetes', function () {
    $w = livePreviewWidget($this, 'popup');
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$w['id']}/preview", ['site_id' => 'site_00000000000000000000000000'])->assertUnprocessable()->assertJsonValidationErrors('site_id');

    $chat = livePreviewWidget($this, 'web_chat');
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$chat['id']}/preview", [])->assertUnprocessable()->assertJsonValidationErrors('kind');

    config(['igr.widget_bundles' => storage_path('framework/testing/sin-paquetes')]);
    WidgetBundles::forget();
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$w['id']}/preview", [])->assertOk()->assertExactJson(['html' => null, 'reason' => 'bundles_missing']);
    $this->get('/onsite-preview/igr-widgets.js')->assertNotFound();
});

it('quien ve los widgets ve la vista previa; el agente no', function () {
    $w = livePreviewWidget($this, 'popup');
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($viewer)->postJson("{$this->base}/widgets/{$w['id']}/preview", [])->assertOk();
    $this->actingAs($agent)->postJson("{$this->base}/widgets/{$w['id']}/preview", [])->assertForbidden();
});
