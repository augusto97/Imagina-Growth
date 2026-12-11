<?php

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\Quiz;
use App\Domain\Onsite\Preview\WidgetBundles;
use App\Domain\Onsite\Support\WidgetImages;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

// Galería y editor de los widgets (0.34.0, revisión de módulos W11, modulos.md M12): la miniatura real de cada
// plantilla, los estilos de diseño y la imagen subida desde el editor.
beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->key = $this->site->public_key;
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
    WidgetBundles::forget();
    Storage::fake('local');
});

afterEach(function () {
    WidgetBundles::forget();
});

function galleryWidget($test, string $kind, array $patch = []): array
{
    $w = $test->actingAs($test->owner)->postJson("{$test->base}/widgets", ['name' => "Widget {$kind}", 'kind' => $kind])->assertCreated()->json();
    if ($patch !== []) {
        $w = $test->actingAs($test->owner)->patchJson("{$test->base}/widgets/{$w['id']}", $patch)->assertOk()->json();
    }

    return $w;
}

function galleryPreviewData(string $html): array
{
    preg_match('#<script type="application/json" id="igr-preview-data">(.*?)</script>#s', $html, $m);

    return json_decode($m[1] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
}

it('pinta la miniatura de una plantilla con lo que crearía «Usar», sin guardar nada', function () {
    $before = DB::table((new OnsiteWidget)->getTable())->count();
    $res = $this->actingAs($this->owner)->getJson("{$this->base}/templates/exit_coupon/preview")->assertOk()->assertJsonPath('reason', null);
    expect($res->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=300');
    $html = $res->json('html');
    expect(html_entity_decode($html, ENT_QUOTES))->toContain("connect-src 'none'")->toContain('<script src="'.WidgetBundles::runtimeUrl().'"></script>');
    $entry = galleryPreviewData($html)['widgets']['widgets'][0];
    expect($entry['kind'])->toBe('popup')
        ->and($entry['content']['title'])->toBe('¡Espera! Llévate 10% antes de irte')
        // Como en la vista previa del editor: se muestra ya, sin esperar la intención de salida.
        ->and($entry['targeting']['trigger'])->toBe(['type' => 'immediate', 'value' => null]);

    // El quiz trae sus preguntas.
    $quiz = galleryPreviewData($this->actingAs($this->owner)->getJson("{$this->base}/templates/survey/preview")->assertOk()->json('html'))['widgets']['widgets'][0];
    expect($quiz['kind'])->toBe('quiz')->and($quiz['quiz']['questions'] ?? $quiz['questions'] ?? [])->not->toBeEmpty();

    expect(DB::table((new OnsiteWidget)->getTable())->count())->toBe($before)->and(DB::table((new Quiz)->getTable())->count())->toBe(0);
});

it('la miniatura dice por qué no hay: plantilla que no existe, chat de la web, sin paquetes o sin permiso', function () {
    $this->actingAs($this->owner)->getJson("{$this->base}/templates/no_existe/preview")->assertNotFound();
    $this->actingAs($this->owner)->getJson("{$this->base}/templates/web_chat/preview")->assertOk()->assertJson(['html' => null, 'reason' => 'not_available']);

    config(['igr.widget_bundles' => sys_get_temp_dir().'/igr-no-hay-paquetes']);
    WidgetBundles::forget();
    $this->actingAs($this->owner)->getJson("{$this->base}/templates/exit_coupon/preview")->assertOk()->assertJson(['html' => null, 'reason' => 'bundles_missing']);

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson("{$this->base}/templates/exit_coupon/preview")->assertForbidden();
});

it('sube la imagen vuelta a codificar, la sirve desde el hub y el widget la guarda', function () {
    $w = galleryWidget($this, 'popup');
    $url = $this->actingAs($this->owner)->post("{$this->base}/widgets/{$w['id']}/images", ['file' => UploadedFile::fake()->image('foto.jpg', 2400, 1200)])
        ->assertCreated()->json('url');
    expect($url)->toStartWith(url('/p/wi/'.$w['id'].'/'))->and(WidgetImages::isOwnUrl($url))->toBeTrue();

    $img = $this->get(parse_url($url, PHP_URL_PATH))->assertOk();
    expect($img->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and($img->headers->get('Cache-Control'))->toContain('immutable')
        ->and($img->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    // Sin metadatos y con el lado más largo recortado.
    $bytes = $img->baseResponse instanceof StreamedResponse ? $img->streamedContent() : (string) $img->getContent();
    expect(getimagesizefromstring($bytes)[0])->toBe((int) config('igr-capture.images.hero_max_side'));

    // La URL propia vale en el diseño aunque el hub de pruebas no tenga https.
    $variants = $w['variants'];
    $variants[0]['design']['image_url'] = $url;
    $variants[0]['design']['layout'] = 'image_left';
    $saved = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['variants' => $variants])->assertOk();
    expect($saved->json('variants.0.design.image_url'))->toBe($url);

    // Una URL sin https de otro lado no.
    $variants[0]['design']['image_url'] = 'http://otro.co/foto.jpg';
    $saved = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['variants' => $variants])->assertOk();
    expect($saved->json('variants.0.design.image_url'))->toBeNull();

    $this->assertDatabaseHas('audit_logs', ['workspace_id' => $this->ws->id, 'action' => 'onsite_widget.image_uploaded']);
});

it('rechaza lo que no es una imagen, lo muy pesado y los widgets que no llevan imagen', function () {
    $w = galleryWidget($this, 'popup');
    $this->actingAs($this->owner)->post("{$this->base}/widgets/{$w['id']}/images", ['file' => UploadedFile::fake()->create('nota.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->actingAs($this->owner)->post("{$this->base}/widgets/{$w['id']}/images", ['file' => UploadedFile::fake()->image('enorme.jpg')->size(6000)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    $bar = galleryWidget($this, 'bar');
    $this->actingAs($this->owner)->post("{$this->base}/widgets/{$bar['id']}/images", ['file' => UploadedFile::fake()->image('foto.jpg', 400, 300)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->post("{$this->base}/widgets/{$w['id']}/images", ['file' => UploadedFile::fake()->image('foto.jpg', 400, 300)], ['Accept' => 'application/json'])->assertForbidden();
    expect(Storage::disk('local')->allFiles('onsite'))->toBe([]);
});

it('la imagen solo se sirve en la ruta de su widget y con un nombre válido', function () {
    $w = galleryWidget($this, 'popup');
    $other = galleryWidget($this, 'embedded_form');
    $url = $this->actingAs($this->owner)->post("{$this->base}/widgets/{$w['id']}/images", ['file' => UploadedFile::fake()->image('foto.png', 300, 300)])->assertCreated()->json('url');
    $name = basename($url);

    $this->get("/p/wi/{$other['id']}/{$name}")->assertNotFound();
    // Un nombre que no es de los nuestros ni siquiera llega a la ruta.
    $this->get("/p/wi/{$w['id']}/".strtoupper($name))->assertClientError();
    $this->get("/p/wi/{$w['id']}/".str_repeat('a', 32).'.jpg')->assertNotFound();
    $this->get('/p/wi/wg_'.str_repeat('0', 26)."/{$name}")->assertNotFound();

    // Archivado sigue sirviéndose (una copia usa la misma URL).
    DB::table((new OnsiteWidget)->getTable())->where('id', OnsiteWidget::withoutWorkspaceScope()->get()->first(fn ($m) => $m->publicId() === $w['id'])->id)->update(['status' => 'archived']);
    $this->get(parse_url($url, PHP_URL_PATH))->assertOk();
});

it('borra las imágenes viejas que ninguna variante usa y respeta las recientes y las usadas', function () {
    $w = galleryWidget($this, 'popup');
    $model = OnsiteWidget::withoutWorkspaceScope()->get()->first(fn ($m) => $m->publicId() === $w['id']);
    $disk = Storage::disk('local');
    $dir = WidgetImages::dir($model);
    $used = str_repeat('u', 32).'.jpg';
    $old = str_repeat('o', 32).'.jpg';
    $fresh = str_repeat('f', 32).'.png';
    foreach ([$used, $old, $fresh] as $name) {
        $disk->put("{$dir}/{$name}", 'x');
    }
    touch($disk->path("{$dir}/{$used}"), now()->subDays(3)->getTimestamp());
    touch($disk->path("{$dir}/{$old}"), now()->subDays(3)->getTimestamp());
    $variants = $model->variants;
    $variants[0]['design']['image_url'] = WidgetImages::url($model, $used);
    $model->forceFill(['variants' => $variants])->save();

    expect(app(WidgetImages::class)->prune($model->refresh()))->toBe(1)
        ->and($disk->exists("{$dir}/{$used}"))->toBeTrue()
        ->and($disk->exists("{$dir}/{$fresh}"))->toBeTrue()
        ->and($disk->exists("{$dir}/{$old}"))->toBeFalse();
});

it('guarda el estilo de diseño y lo publica como variables solo si no es el clásico', function () {
    $w = galleryWidget($this, 'popup');
    $variants = $w['variants'];
    $variants[0]['design']['style'] = 'rounded';
    $saved = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['variants' => $variants])->assertOk();
    expect($saved->json('variants.0.design.style'))->toBe('rounded');

    $variants[0]['design']['style'] = 'neon';
    expect($this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['variants' => $variants])->assertOk()->json('variants.0.design'))->not->toHaveKey('style');
    $variants[0]['design']['style'] = 'bold';
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['variants' => $variants])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$w['id']}/activate")->assertOk();

    // Una barra no lleva estilo.
    $bar = galleryWidget($this, 'bar');
    $barVariants = $bar['variants'];
    $barVariants[0]['design']['style'] = 'square';
    expect($this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$bar['id']}", ['variants' => $barVariants])->assertOk()->json('variants.0.design'))->not->toHaveKey('style');

    $classic = galleryWidget($this, 'embedded_form');
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$classic['id']}/activate")->assertOk();

    $all = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home&path=/")->assertOk()->json('widgets'))->keyBy('id');
    expect($all[$w['id']]['design']['vars'])->toBe(WidgetSchema::styleVars('bold'))
        ->and($all[$w['id']]['design']['vars'])->toMatchArray(['--tt' => 'uppercase', '--fw' => '800'])
        ->and($all[$classic['id']]['design'])->not->toHaveKey('vars');
});

it('las opciones dicen los estilos, qué tipos los llevan y qué sitios necesitan el plugin nuevo', function () {
    DB::table('sites')->where('id', $this->site->id)->update(['plugin_version' => '0.1.11']);
    $styles = $this->actingAs($this->owner)->getJson("{$this->base}/options")->assertOk()->json('design_styles');
    expect($styles['styles'])->toBe(WidgetSchema::STYLES)
        ->and($styles['kinds'])->toBe(WidgetSchema::STYLE_KINDS)
        ->and($styles['image_kinds'])->toBe(WidgetSchema::IMAGE_KINDS)
        ->and($styles['plugin'])->toBe(PluginRelease::STORE_WIDGETS_V3)
        ->and($styles['old_sites'])->toHaveCount(1);
});

it('el quiz guarda la foto de cada opción, la publica y la sube desde el editor (W12)', function () {
    $q = galleryWidget($this, 'quiz');
    $url = $this->actingAs($this->owner)->post("{$this->base}/widgets/{$q['id']}/images", ['file' => UploadedFile::fake()->image('opcion.jpg', 800, 600)])->assertCreated()->json('url');

    $quiz = $q['quiz'];
    $quiz['questions'][0]['options'][0]['image'] = $url;
    $quiz['questions'][0]['options'][1]['image'] = 'https://cdn.tienda.co/exterior.jpg';
    if (isset($quiz['questions'][0]['options'][2])) {
        $quiz['questions'][0]['options'][2]['image'] = 'javascript:alert(1)';
    }
    $saved = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$q['id']}", ['quiz' => $quiz])->assertOk()->json('quiz.questions.0.options');
    expect($saved[0]['image'])->toBe($url)->and($saved[1]['image'])->toBe('https://cdn.tienda.co/exterior.jpg');
    if (isset($saved[2])) {
        expect($saved[2])->not->toHaveKey('image');
    }
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$q['id']}/activate")->assertOk();

    $public = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home&path=/")->assertOk()->json('widgets'))->firstWhere('id', $q['id']);
    expect($public['quiz']['questions'][0]['options'][0]['image'])->toBe($url)
        ->and($public['quiz']['questions'][0]['options'][1]['image'])->toBe('https://cdn.tienda.co/exterior.jpg');
    // Una opción sin foto no lleva la llave.
    expect($public['quiz']['questions'][1]['options'][0] ?? [])->not->toHaveKey('image');

    // La limpieza respeta las fotos de las opciones.
    $model = OnsiteWidget::withoutWorkspaceScope()->with('quiz')->get()->first(fn ($m) => $m->publicId() === $q['id']);
    expect(WidgetImages::usedUrls($model))->toContain($url);
    touch(Storage::disk('local')->path(WidgetImages::dir($model).'/'.basename($url)), now()->subDays(3)->getTimestamp());
    expect(app(WidgetImages::class)->prune($model))->toBe(0)
        ->and(Storage::disk('local')->exists(WidgetImages::dir($model).'/'.basename($url)))->toBeTrue();
});
