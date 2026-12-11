<?php

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\WidgetImages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * Galería y editor de los widgets (0.34.0, W11; hub/CLAUDE.md §4): nadie sube una imagen al widget de otro negocio, una
 * imagen solo se sirve en la ruta de su widget (la carpeta lleva el espacio de trabajo) y la miniatura de una plantilla
 * se pinta con la marca de quien la pide.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Storage::fake('local');
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        [$site] = $this->connectedSite($ws, "tienda-{$k}.co");
        $this->{$k} = compact('owner', 'ws', 'site');
    }
});

it('nadie sube una imagen al widget de otro negocio ni la ve en la ruta de otro widget', function () {
    $apiA = "/api/w/{$this->a['ws']->publicId()}/onsite";
    $apiB = "/api/w/{$this->b['ws']->publicId()}/onsite";
    $theirs = $this->actingAs($this->b['owner'])->postJson("{$apiB}/widgets", ['name' => 'B', 'kind' => 'popup'])->assertCreated()->json('id');
    $file = fn () => UploadedFile::fake()->image('foto.jpg', 300, 200);

    $this->actingAs($this->a['owner'])->post("{$apiA}/widgets/{$theirs}/images", ['file' => $file()], ['Accept' => 'application/json'])->assertNotFound();
    $this->actingAs($this->a['owner'])->post("{$apiB}/widgets/{$theirs}/images", ['file' => $file()], ['Accept' => 'application/json'])->assertNotFound();
    expect(Storage::disk('local')->allFiles('onsite'))->toBe([]);

    $url = $this->actingAs($this->b['owner'])->post("{$apiB}/widgets/{$theirs}/images", ['file' => $file()])->assertCreated()->json('url');
    $model = OnsiteWidget::withoutWorkspaceScope()->get()->first(fn ($m) => $m->publicId() === $theirs);
    expect(Storage::disk('local')->allFiles('onsite'))->each->toStartWith(WidgetImages::dir($model).'/')
        ->and(WidgetImages::dir($model))->toContain((string) $this->b['ws']->id);

    // La misma imagen pedida con el widget de A no aparece.
    $mine = $this->actingAs($this->a['owner'])->postJson("{$apiA}/widgets", ['name' => 'A', 'kind' => 'popup'])->assertCreated()->json('id');
    $this->get("/p/wi/{$mine}/".basename($url))->assertNotFound();
    $this->get(parse_url($url, PHP_URL_PATH))->assertOk();
});

it('la miniatura de una plantilla lleva la marca de quien la pide', function () {
    $this->b['ws']->forceFill(['brand_kit' => ['color' => '#7a1f1f']])->save();
    $html = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/onsite/templates/exit_coupon/preview")->assertOk()->json('html');
    expect($html)->not->toContain('Negocio b')->not->toContain('tienda-b.co')->not->toContain('7A1F1F')->not->toContain('7a1f1f');

    $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->b['ws']->publicId()}/onsite/templates/exit_coupon/preview")->assertNotFound();
});
