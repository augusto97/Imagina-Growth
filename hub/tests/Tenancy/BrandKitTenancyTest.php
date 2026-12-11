<?php

use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\BrandLogo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * Kit de marca (0.30.0, hub/CLAUDE.md §4): el color y el logo son de un espacio de trabajo. Nadie lee ni cambia el de
 * otro negocio, y el mismo logo subido en dos negocios son dos archivos (el nombre lleva el espacio de trabajo).
 */

function brandKitTenancyPng(): string
{
    $img = imagecreatetruecolor(100, 40);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, 200, 30, 60));
    ob_start();
    imagepng($img);

    return (string) ob_get_clean();
}

beforeEach(function () {
    Storage::fake('local');
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $this->{$k} = compact('owner', 'ws');
    }
    $this->actingAs($this->b['owner'])->putJson("/api/w/{$this->b['ws']->publicId()}/brand-kit", ['color' => '#0F766E'])->assertOk();
});

it('nadie lee ni cambia la marca de otro negocio', function () {
    $theirs = "/api/w/{$this->b['ws']->publicId()}/brand-kit";
    $this->actingAs($this->a['owner'])->getJson($theirs)->assertNotFound();
    $this->actingAs($this->a['owner'])->putJson($theirs, ['color' => '#000000'])->assertNotFound();
    $this->actingAs($this->a['owner'])->post("{$theirs}/logo", ['logo' => UploadedFile::fake()->createWithContent('l.png', brandKitTenancyPng())], ['Accept' => 'application/json'])->assertNotFound();
    $this->actingAs($this->a['owner'])->deleteJson("{$theirs}/logo")->assertNotFound();
    $this->actingAs($this->a['owner'])->postJson("{$theirs}/detect")->assertNotFound();

    expect(BrandKit::color($this->b['ws']->fresh()))->toBe('#0F766E');
    $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/brand-kit")->assertOk()->assertJsonPath('color', null);
});

it('el mismo logo en dos negocios son dos archivos y quitar uno no toca el otro', function () {
    foreach (['a', 'b'] as $k) {
        $this->actingAs($this->{$k}['owner'])->post("/api/w/{$this->{$k}['ws']->publicId()}/brand-kit/logo", ['logo' => UploadedFile::fake()->createWithContent('l.png', brandKitTenancyPng())], ['Accept' => 'application/json'])->assertOk();
    }
    $a = BrandKit::logoFile($this->a['ws']->fresh());
    $b = BrandKit::logoFile($this->b['ws']->fresh());
    expect($a)->not->toBeNull()->not->toBe($b);

    $this->actingAs($this->a['owner'])->deleteJson("/api/w/{$this->a['ws']->publicId()}/brand-kit/logo")->assertOk();
    expect(Storage::disk('local')->exists(BrandLogo::DIR.'/'.$b))->toBeTrue()
        ->and(BrandKit::logoFile($this->b['ws']->fresh()))->toBe($b);
});
