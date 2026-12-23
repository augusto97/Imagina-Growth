<?php

use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Commerce\Actions\SiteCouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Projectors\SiteHealthProjector;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

/*
 * Un negocio con una página corporativa y una tienda: la tienda responde por él (cupones, productos, enlaces), aunque la página se haya
 * conectado antes (0.84.0). Y una página donde después instalan WooCommerce pasa a ser una tienda sin volver a conectarla.
 */
beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->travelTo(now()->subDays(30));
    [$this->page] = $this->connectedSite($this->ws, 'corporativa.test');
    ($this->in)(fn () => $this->page->forceFill(['platform' => 'wordpress'])->save());
    $this->travelBack();
});

it('la tienda responde por el negocio aunque la página se haya conectado antes', function () {
    expect(($this->in)(fn () => Site::query()->mainSite()->value('id')))->toBe($this->page->id);
    [$store] = $this->connectedSite($this->ws, 'tienda.test');
    expect(($this->in)(fn () => Site::query()->mainSite()->value('id')))->toBe($store->id);

    // Desconectada la tienda, vuelve a responder la página.
    ($this->in)(fn () => $store->forceFill(['status' => Site::STATUS_DISCONNECTED])->save());
    expect(($this->in)(fn () => Site::query()->mainSite()->value('id')))->toBe($this->page->id);
});

it('el cupón se crea en la tienda, y con solo una página no se ofrece', function () {
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['coupon_id' => 1, 'code' => 'HOLA-1']])]);
    expect(($this->in)(fn () => CampaignCoupon::siteAvailable($this->ws->id)))->toBeFalse();
    $this->connectedSite($this->ws, 'tienda.test');
    expect(($this->in)(fn () => CampaignCoupon::siteAvailable($this->ws->id)))->toBeTrue();
    try {
        ($this->in)(fn () => app(SiteCouponIssuer::class)->issue(new CouponSpec(kind: 'percent', amount: '10.00', sourceType: 'flow', sourceId: '01J00000000000000000000000', expiresInDays: 7)));
    } catch (CouponIssueException) {
        // Lo que responde el sitio de prueba no importa aquí: importa a cuál se le pidió.
    }
    $hosts = Http::recorded()->map(fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_HOST))->unique()->values()->all();
    expect($hosts)->toBe(['tienda.test']);
});

it('una página donde instalan WooCommerce pasa a ser una tienda, y no al revés', function () {
    $beat = function (?string $woo): string {
        app(SiteHealthProjector::class)->project($this->page->refresh(), ['event' => 'site.heartbeat', 'occurred_at' => now()->toIso8601String(),
            'properties' => ['plugin_version' => '0.1.30', 'wp_version' => '6.6', 'php_version' => '8.2', 'wc_version' => $woo, 'outbox_pending' => 0]]);

        return (string) $this->page->refresh()->platform;
    };
    expect($beat(null))->toBe('wordpress')->and($beat(''))->toBe('wordpress')->and($beat('8.9.1'))->toBe('woocommerce')
        // WooCommerce apagado un rato (una actualización, una falla) no borra que es una tienda.
        ->and($beat(null))->toBe('woocommerce');
});
