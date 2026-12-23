<?php

use App\Analytics\Ch;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * El consentimiento de cookies a la vista (0.84.0, auditoría S20 y mejora 4): qué aviso tiene cada sitio, si se puede leer su
 * respuesta y cuántas de las páginas que se ven se miden. Con un aviso que no se puede leer no se mide a nadie, y se dice.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
    $this->url = "/api/w/{$this->ws->publicId()}/consent/banners";
});

/** Un sitio con lo que informa su plugin. */
function cookieSite($test, Workspace $ws, string $host, ?string $banner, string $version = '0.1.30'): Site
{
    [$site] = $test->connectedSite($ws, $host);
    $site->forceFill(['capabilities' => ['cookie_banner' => $banner], 'plugin_version' => $version])->save();

    return $site;
}

/** Páginas vistas: `$known` de personas que se miden (con identificador) y el resto sin él. */
function cookieViews(Workspace $ws, Site $site, int $total, int $known, int $daysAgo = 2): void
{
    $chSite = (int) DB::table('sites')->where('id', $site->id)->value('ch_id');
    app(Ch::class)->insert('events', array_map(fn (int $i): array => [
        'workspace_id' => (int) $ws->refresh()->ch_id, 'site_id' => $chSite, 'event_id' => (string) Str::uuid7(), 'event' => 'page.viewed',
        'occurred_at' => now()->subDays($daysAgo)->utc()->format('Y-m-d H:i:s'), 'received_at' => now()->subDays($daysAgo)->utc()->format('Y-m-d H:i:s'),
        'source_type' => 'browser', 'anonymous_id' => $i <= $known ? 'a'.$i : '',
    ], range(1, $total)));
}

function cookieRow($response, string $host): array
{
    return collect($response->json('sites'))->firstWhere('host', $host);
}

it('dice qué aviso tiene cada sitio, si se lee su respuesta y cuánto se mide', function () {
    cookieViews($this->ws, cookieSite($this, $this->ws, 'tienda.co', 'complianz'), 100, 62);
    cookieViews($this->ws, cookieSite($this, $this->ws, 'clinica.co', 'real_cookie_banner'), 80, 0);
    cookieViews($this->ws, cookieSite($this, $this->ws, 'blog.co', null), 60, 60);
    cookieSite($this, $this->ws, 'nueva.co', 'igr_banner');

    $r = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->assertJsonPath('days', 30);
    expect(cookieRow($r, 'tienda.co'))->toMatchArray(['banner' => 'Complianz', 'reads' => 'yes', 'mode' => 'strict', 'measured' => 0.62])
        ->and(cookieRow($r, 'clinica.co'))->toMatchArray(['banner' => 'Real Cookie Banner', 'reads' => 'no', 'mode' => 'strict', 'measured' => 0])
        ->and(cookieRow($r, 'blog.co'))->toMatchArray(['banner' => null, 'reads' => 'none', 'mode' => 'informed', 'measured' => 1])
        ->and(cookieRow($r, 'nueva.co'))->toMatchArray(['banner' => null, 'reads' => 'own', 'mode' => 'strict', 'measured' => null]);
});

it('el modo elegido vale en todos, menos donde no se puede leer la respuesta', function (string $mode, array $modes) {
    foreach (['tienda.co' => 'cookieyes', 'clinica.co' => 'real_cookie_banner', 'blog.co' => null, 'api.co' => 'wp-consent-api'] as $host => $banner) {
        cookieSite($this, $this->ws, $host, $banner);
    }
    $this->ws->forceFill(['settings' => ['consent_mode' => $mode]])->save();
    $r = $this->actingAs($this->owner)->getJson($this->url)->assertOk();
    expect(collect($r->json('sites'))->pluck('mode', 'host')->all())->toBe($modes); // por nombre
    // Sin aviso y en estricto, el plugin muestra el nuestro.
    expect(cookieRow($r, 'blog.co')['reads'])->toBe($mode === 'strict' ? 'own' : 'none');
    expect(cookieRow($r, 'api.co'))->toMatchArray(['banner' => 'WP Consent API', 'reads' => 'yes']);
})->with([
    'informado' => ['informed', ['api.co' => 'informed', 'blog.co' => 'informed', 'clinica.co' => 'strict', 'tienda.co' => 'informed']],
    'estricto' => ['strict', ['api.co' => 'strict', 'blog.co' => 'strict', 'clinica.co' => 'strict', 'tienda.co' => 'strict']],
]);

it('con muy pocas páginas vistas no da una cifra, y un sitio quitado o desconectado no sale', function () {
    cookieViews($this->ws, cookieSite($this, $this->ws, 'tienda.co', 'complianz'), 20, 10);
    cookieSite($this, $this->ws, 'vieja.co', 'complianz')->forceFill(['status' => Site::STATUS_DISCONNECTED])->save();
    cookieSite($this, $this->ws, 'quitada.co', 'complianz')->forceFill(['status' => Site::STATUS_DISCONNECTED, 'removed_at' => now()])->save();
    $r = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->assertJsonCount(1, 'sites');
    expect(cookieRow($r, 'tienda.co')['measured'])->toBeNull();
});

it('si no reconocemos un aviso y el plugin es de antes, dice que actualizarlo lo puede resolver', function () {
    cookieSite($this, $this->ws, 'tienda.co', null, '0.1.29');
    cookieSite($this, $this->ws, 'blog.co', null);
    $r = $this->actingAs($this->owner)->getJson($this->url)->assertOk();
    expect(cookieRow($r, 'tienda.co')['old_plugin'])->toBeTrue()->and(cookieRow($r, 'blog.co')['old_plugin'])->toBeFalse();
});

it('la salud del sitio avisa que no se mide a nadie y con qué se arregla', function () {
    $site = cookieSite($this, $this->ws, 'clinica.co', 'real_cookie_banner', '0.1.29');
    $site->forceFill(['last_event_at' => now(), 'last_seen_at' => now(), 'health' => ['heartbeat_at' => now()->toIso8601String()]])->save();
    $causes = fn () => collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/sites/{$site->publicId()}")->assertOk()->json('site.health_status.causes'));
    expect($causes()->firstWhere('key', 'consent_unreadable'))->toMatchArray(['severity' => 'warning', 'params' => ['banner' => 'Real Cookie Banner']]);
    // Con WP Consent API el plugin informa ese y la respuesta se lee.
    app(CurrentWorkspace::class)->run($this->ws, fn () => $site->forceFill(['capabilities' => ['cookie_banner' => 'wp-consent-api']])->save());
    expect($causes()->firstWhere('key', 'consent_unreadable'))->toBeNull();
});
