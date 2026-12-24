<?php

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Web\InstallLink;
use App\Domain\Sites\Web\WebLine;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;
use Tests\Support\WebPages;

/* Una web con la línea de código (0.95.0) es de un solo negocio: ni otro la ve, ni la cambia, ni se entera de que existe. */

beforeEach(function () {
    $this->mine = $this->workspaceFor($this->userWith2fa(), 'Mío');
    $this->other = $this->workspaceFor($this->userWith2fa(), 'Ajeno');
    $this->foreign = $this->scriptSite($this->other, 'mitienda.com', 'shopify');
    app(CurrentWorkspace::class)->run($this->other, function (): void {
        app(InstallLink::class)->create($this->foreign, null);
        SiteAddress::query()->create(['workspace_id' => $this->other->id, 'site_id' => $this->foreign->id, 'address' => 'otra.com', 'address_key' => 'otra.com', 'url' => 'https://otra.com', 'status' => SiteAddress::PENDING, 'first_seen_at' => now()]);
    });
    $this->actingAs($this->mine->users()->firstOrFail());
    $this->base = '/api/w/'.$this->mine->publicId().'/sites';
});

it('no se ve ni se cambia desde otro negocio', function () {
    Http::fake();
    $id = $this->foreign->publicId();
    $address = app(CurrentWorkspace::class)->run($this->other, fn () => SiteAddress::query()->sole()->publicId());
    $own = $this->scriptSite($this->mine, 'propia.com', 'wix');
    foreach ([['put', '/web', ['platform' => 'wix']], ['post', '/web/check', []], ['post', '/web/link', []], ['delete', '/web/link', []], ['post', '/web/addresses', ['address' => 'x.com']],
        ['put', '/web/addresses/'.$address, ['answer' => 'yes']], ['delete', '/web/addresses/'.$address, []]] as [$method, $path, $body]) {
        $this->json($method, $this->base.'/'.$id.$path, $body)->assertNotFound();
    }
    // Ni con la dirección de otro en una web propia.
    $this->putJson($this->base.'/'.$own->publicId().'/web/addresses/'.$address, ['answer' => 'yes'])->assertNotFound();
    $this->deleteJson($this->base.'/'.$own->publicId().'/web/addresses/'.$address)->assertNotFound();
    // Y tampoco entrando por el espacio ajeno.
    $this->postJson('/api/w/'.$this->other->publicId().'/sites/web', ['address' => 'x.com', 'platform' => 'wix'])->assertNotFound();
    Http::assertNothingSent();
    expect($this->foreign->fresh()->platform)->toBe('shopify');
});

it('conectar la dirección que ya tiene otro negocio ni lo dice ni lo impide, y cada uno queda con lo suyo', function () {
    Http::fake(['*' => WebPages::fake('shopify', WebLine::code($this->foreign))]);
    $look = $this->postJson($this->base.'/web/look', ['address' => 'mitienda.com'])->assertOk()->assertJsonPath('web.known', null);
    expect($look->getContent())->not->toContain('Ajeno')->not->toContain($this->foreign->public_key);

    $site = $this->postJson($this->base.'/web', ['address' => 'mitienda.com', 'platform' => 'shopify'])->assertCreated()->json('site');
    expect($site['id'])->not->toBe($this->foreign->publicId())->and(Site::withoutWorkspaceScope()->where('host', 'mitienda.com')->count())->toBe(2);
    // El código pegado es el del otro: aquí solo es «el de otra web».
    $check = $this->postJson($this->base.'/'.$site['id'].'/web/check')->assertOk()->assertJsonPath('check.result', 'other')->assertJsonPath('check.name', null);
    expect($check->getContent())->not->toContain($this->foreign->public_key)->not->toContain('Ajeno');
});

it('lo que se sabe de cómo está puesta va por negocio', function () {
    $count = fn ($ws): int => app(CurrentWorkspace::class)->run($ws, fn (): int => WebInstall::query()->count());
    expect($count($this->other))->toBe(1)->and($count($this->mine))->toBe(0);
});
