<?php

use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;

/*
 * El aviso de cookies de una web sin nuestro plugin (0.95.0, cumplimiento.md §3.3): qué respuesta se espera, y nuestro aviso, que en WordPress se
 * enciende en el plugin y aquí en Privacidad.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Ropa Demo');
    $this->url = "/api/w/{$this->ws->publicId()}/consent/banners";
});

/** La fila de una web en «En tus sitios». */
function ownBannerRow($response, Site $site): array
{
    return collect($response->assertOk()->json('sites'))->firstWhere('id', $site->publicId());
}

it('dice de quién se espera la respuesta en cada plataforma, y nunca pide actualizar un plugin', function (string $platform, ?string $asks) {
    $site = $this->scriptSite($this->ws, 'mitienda.com', $platform);

    expect(ownBannerRow($this->actingAs($this->owner)->getJson($this->url), $site))
        ->toMatchArray(['banner' => $asks, 'reads' => 'asks', 'mode' => 'informed', 'own' => false, 'can_own' => true, 'old_plugin' => false]);
})->with([
    'Shopify' => ['shopify', 'Shopify'], 'Wix' => ['wix', 'Wix'], 'Webflow' => ['webflow', 'Webflow'],
    // Aquí no hay a quién preguntarle: se lee el aviso que tenga la web.
    'Squarespace' => ['squarespace', null], 'Tiendanube' => ['tiendanube', null], 'otra' => ['other', null],
]);

it('nuestro aviso se enciende para esa web y llega solo a ella', function () {
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'squarespace');
    $other = $this->scriptSite($this->ws, 'blog.com', 'other');
    $line = fn (Site $s) => (string) $this->get('/p/'.$s->public_key.'/web.js')->getContent();
    expect($line($site))->not->toContain('"banner"');

    $row = ownBannerRow($this->actingAs($this->owner)->putJson($this->url.'/'.$site->publicId(), ['own' => true]), $site);
    expect($row)->toMatchArray(['reads' => 'own', 'mode' => 'strict', 'own' => true]);
    $this->travel(2)->minutes();
    expect($line($site))->toContain('"banner":{"text":"Usamos cookies')->and($line($other))->not->toContain('"banner"')
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'consent.own_banner_changed')->count())->toBe(1);

    // Igual que estaba: no se anota otra vez. Apagarlo también queda anotado.
    $this->putJson($this->url.'/'.$site->publicId(), ['own' => true])->assertOk();
    expect(ownBannerRow($this->putJson($this->url.'/'.$site->publicId(), ['own' => false]), $site))->toMatchArray(['reads' => 'asks', 'own' => false])
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'consent.own_banner_changed')->count())->toBe(2);
});

it('los demás ajustes de la web quedan como estaban', function () {
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'other');
    $site->forceFill(['settings' => ['backfill_months' => 6]])->save();
    $this->actingAs($this->owner)->putJson($this->url.'/'.$site->publicId(), ['own' => true])->assertOk();

    expect($site->refresh()->settings)->toBe(['backfill_months' => 6, 'own_banner' => true]);
});

it('en estricto sale el nuestro aunque nadie lo haya encendido', function () {
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'other');
    $this->ws->forceFill(['settings' => ['consent_mode' => 'strict']])->save();

    expect(ownBannerRow($this->actingAs($this->owner)->getJson($this->url), $site))->toMatchArray(['reads' => 'own', 'mode' => 'strict', 'own' => false]);
});

it('con el plugin se enciende en su WordPress, y quien solo mira no lo cambia', function () {
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'other');
    $this->actingAs($this->owner);
    expect(ownBannerRow($this->getJson($this->url), $store)['can_own'])->toBeFalse();
    $this->putJson($this->url.'/'.$store->publicId(), ['own' => true])->assertUnprocessable()->assertJsonPath('message', 'El aviso de esta web se enciende en su WordPress: Imagina Growth → Datos.');
    $this->putJson($this->url.'/'.$site->publicId(), [])->assertUnprocessable();
    $this->putJson($this->url.'/st_nada', ['own' => true])->assertNotFound();

    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Viewer))->putJson($this->url.'/'.$site->publicId(), ['own' => true])->assertForbidden();
});
