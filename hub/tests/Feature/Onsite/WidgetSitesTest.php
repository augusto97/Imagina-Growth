<?php

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/*
 * Qué sale en cada web (0.95.0, docs/diseno/en-cualquier-web.md §3 y §5): lo que ahí no funciona no se le manda, el cupón que promete un formulario se
 * crea en la tienda del negocio o no se promete, y el editor lo dice antes de publicar. En WordPress todo sigue como estaba.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Ropa Demo');
    $this->api = "/api/w/{$this->ws->publicId()}/onsite";
    Http::fake(['*/wp-json/*' => Http::response(['ok' => true, 'data' => ['coupon_id' => '901']])]);
});

/** Un widget activo, como quedó guardado: también el que se publicó antes de conectar esa web. */
function widgetSitesActive(object $test, string $kind, array $extra = []): OnsiteWidget
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($kind, $extra): OnsiteWidget {
        $d = WidgetSchema::defaults($kind);
        $widget = OnsiteWidget::query()->create($extra + ['workspace_id' => app(CurrentWorkspace::class)->id(), 'name' => $kind, 'kind' => $kind, 'status' => 'active', 'design' => $d['design'],
            'content' => $d['content'], 'variants' => [['key' => 'a', 'weight' => 100, 'design' => $d['design'], 'content' => $d['content']]],
            'targeting' => $d['targeting'], 'consent_config' => $d['consent_config'], 'coupon_config' => $d['coupon_config']]);

        return $widget;
    });
}

/** @return array<string, mixed> */
function widgetSitesJson(object $test, Site $site, string $page = 'home'): array
{
    Cache::flush();

    return (array) $test->withHeaders(['Origin' => 'https://'.$site->host])->getJson("/p/{$site->public_key}/widgets.json?page_type={$page}&path=/")->assertOk()->json();
}

function widgetSitesSubmit(object $test, Site $site, OnsiteWidget $widget, string $phone = '3001234567'): TestResponse
{
    return $test->call('POST', "/p/{$site->public_key}/widgets/{$widget->publicId()}/submit", [], [], [],
        ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://'.$site->host, 'REMOTE_ADDR' => '181.50.3.7', 'HTTP_USER_AGENT' => 'Mozilla/5.0'],
        json_encode(['anonymous_id' => 'aid-'.$phone, 'step' => 1, 'fields' => ['phone' => $phone], 'consents' => []]));
}

it('una web con la línea de código recibe solo lo que ahí funciona', function () {
    $shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $chat = widgetSitesActive($this, 'web_chat');
    $form = widgetSitesActive($this, 'embedded_form');
    foreach ([...OnsiteWidget::CONVERSION_KINDS, 'referral_welcome', 'popup', 'spin_wheel'] as $kind) {
        widgetSitesActive($this, $kind);
    }
    app(CurrentWorkspace::class)->run($this->ws, fn () => LoyaltyProgram::query()->create(['workspace_id' => $this->ws->id, 'status' => 'active', 'currency_name' => 'Puntos', 'earn_rules' => [], 'redeem_rules' => [], 'storefront' => ['launcher' => true]]));
    $this->ws->forceFill(['settings' => ['push' => ['enabled' => true]] + (array) $this->ws->settings])->save();

    $home = widgetSitesJson($this, $shop, 'product');
    expect(collect($home['widgets'])->pluck('id')->sort()->values()->all())->toBe(collect([$chat->publicId(), $form->publicId()])->sort()->values()->all())
        ->and($home)->not->toHaveKeys(['rewards'])->and($home)->not->toHaveKeys(['push'])
        // La página de gracias de otra plataforma no trae un pedido: ni la encuesta ni la invitación a referir.
        ->and(collect(widgetSitesJson($this, $shop, 'thankyou')['widgets'])->pluck('kind')->all())->not->toContain('hdyhau_survey');
});

it('en la tienda de WordPress sale todo lo de siempre', function () {
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    $store->forceFill(['plugin_version' => PluginRelease::SHOPPER_PUSH])->save();
    $kinds = [...OnsiteWidget::CONVERSION_KINDS, 'referral_welcome', 'popup', 'spin_wheel', 'web_chat'];
    foreach ($kinds as $kind) {
        widgetSitesActive($this, $kind);
    }
    app(CurrentWorkspace::class)->run($this->ws, fn () => LoyaltyProgram::query()->create(['workspace_id' => $this->ws->id, 'status' => 'active', 'currency_name' => 'Puntos', 'earn_rules' => [], 'redeem_rules' => [], 'storefront' => ['launcher' => true]]));
    $page = widgetSitesJson($this, $store, 'product');

    expect(collect($page['widgets'])->pluck('kind')->sort()->values()->all())->toBe(collect($kinds)->sort()->values()->all())->and($page['rewards']['label'])->toBe('Mis recompensas')
        ->and(collect(widgetSitesJson($this, $store, 'thankyou')['widgets'])->pluck('kind')->all())->toContain('hdyhau_survey');

    // Con un plugin viejo, lo de antes: ni el chat ni los de conversión.
    $store->forceFill(['plugin_version' => '0.1.5'])->save();
    expect(collect(widgetSitesJson($this, $store, 'product')['widgets'])->pluck('kind')->sort()->values()->all())->toBe(['popup', 'referral_welcome', 'spin_wheel']);
});

it('la página en Wix de un negocio con tienda da el cupón de la tienda', function () {
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    $page = $this->scriptSite($this->ws, 'miempresa.com', 'wix');
    $popup = widgetSitesActive($this, 'popup');
    expect(collect(widgetSitesJson($this, $page)['widgets'])->pluck('id')->all())->toBe([$popup->publicId()]);

    $res = widgetSitesSubmit($this, $page, $popup)->assertOk();
    $coupon = CouponIssued::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->sole();
    expect($coupon->site_id)->toBe($store->id)->and($coupon->status)->toBe('active')->and($res->json('coupon.code'))->toBe($coupon->code);
    Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://tienda.co/wp-json/') && $r['command'] === 'coupon.create');
});

it('otra tienda con la línea de código no da un cupón que ahí no sirve', function () {
    $this->connectedSite($this->ws, 'tienda.co');
    $shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    widgetSitesActive($this, 'popup');

    expect(widgetSitesJson($this, $shop)['widgets'])->toBe([]);
    $this->actingAs($this->owner)->getJson("{$this->api}/options")->assertOk()->assertJsonPath('sites.0.coupons', true)->assertJsonPath('sites.1.coupons', false)->assertJsonPath('coupons', true);
});

it('un formulario que quedó abierto con su cupón guarda los datos y no promete nada', function () {
    $shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $popup = widgetSitesActive($this, 'popup');
    $wheel = widgetSitesActive($this, 'spin_wheel');

    $res = widgetSitesSubmit($this, $shop, $popup)->assertOk()->assertJsonMissingPath('coupon')->assertJsonMissingPath('retry')->assertJsonMissingPath('pending');
    expect($res->json('message'))->toBe('¡Listo!');
    widgetSitesSubmit($this, $shop, $wheel, '3009876543')->assertOk()->assertJsonMissingPath('prize')->assertJsonPath('message', 'Esta vez no hubo premio. ¡Gracias por participar!');
    expect(CouponIssued::withoutWorkspaceScope()->count())->toBe(0)->and(WidgetCapture::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(2);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp-json/'));
});

it('no deja publicar un cupón que nadie puede crear, y lo dice', function () {
    // Sin ninguna web conectada todavía no se sabe: la tienda puede estar por llegar.
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/widgets", ['name' => 'Bienvenida', 'kind' => 'popup'])->assertCreated()->assertJsonPath('coupon_config.enabled', true)->json('id');
    $this->scriptSite($this->ws, 'mitienda.com', 'shopify');

    $this->postJson("{$this->api}/widgets/{$id}/activate")->assertUnprocessable()->assertJsonValidationErrors(['coupon_config' => 'En tu web no podemos crear cupones. Apaga el cupón']);
    $wheel = $this->postJson("{$this->api}/widgets", ['name' => 'Ruleta', 'kind' => 'spin_wheel'])->assertCreated()->json('id');
    $this->postJson("{$this->api}/widgets/{$wheel}/activate")->assertUnprocessable()->assertJsonValidationErrors(['coupon_config' => 'la ruleta los necesita']);

    $this->patchJson("{$this->api}/widgets/{$id}", ['coupon_config' => ['enabled' => false]])->assertOk();
    $this->postJson("{$this->api}/widgets/{$id}/activate")->assertOk()->assertJsonPath('status', 'active');
    // Ya publicado, prender el cupón tampoco pasa.
    $this->patchJson("{$this->api}/widgets/{$id}", ['coupon_config' => ['enabled' => true, 'kind' => 'percent', 'amount' => '10', 'expires_in_days' => 7]])->assertUnprocessable();
});

it('uno nuevo en blanco nace sin el cupón y sin textos que lo prometan', function () {
    $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    foreach (['popup', 'bar', 'teaser', 'two_step'] as $kind) {
        $w = $this->actingAs($this->owner)->postJson("{$this->api}/widgets", ['name' => $kind, 'kind' => $kind])->assertCreated()->assertJsonPath('coupon_config.enabled', false);
        $texts = json_encode($w->json('variants.0.content'), JSON_UNESCAPED_UNICODE);
        // «Recíbelo por WhatsApp» queda escrito para cuando haya cupón y sin él no sale.
        expect(preg_replace('/"whatsapp_claim":\{[^}]*\}/', '', (string) $texts))->not->toContain('cupón')->not->toContain('10%')->not->toContain('codigo');
        $this->postJson("{$this->api}/widgets/{$w->json('id')}/activate")->assertOk();
    }
});

it('a una web con la línea nadie le pide actualizar el plugin', function () {
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    $store->forceFill(['plugin_version' => '0.1.5'])->save();
    $page = $this->scriptSite($this->ws, 'miempresa.com', 'wix');
    $options = $this->actingAs($this->owner)->getJson("{$this->api}/options")->assertOk();

    foreach (['web_chat.outdated_sites', 'calls.old_sites', 'store_widgets.old_sites', 'conversion_widgets.old_sites', 'popup_widgets.old_sites', 'design_styles.old_sites', 'design_styles.look_old_sites', 'wa_button.old_sites', 'web_chat.check.old_sites'] as $list) {
        expect(array_column($options->json($list), 'id'))->toBe([$store->publicId()]);
    }
    expect($options->json('sites.1'))->toMatchArray(['id' => $page->publicId(), 'can' => ['widgets', 'visits', 'product_feed'], 'coupons' => true])
        ->and($options->json('needs'))->toMatchArray(['sticky_buy' => 'orders', 'referral_welcome' => 'loyalty']);
});
