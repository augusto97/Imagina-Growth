<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Recommendations\Models\ProductWatch;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\PushFixtures;

/*
 * «En tu web» → «Avisos del navegador» (`GET|PUT onsite/push`, 0.57.0) y la privacidad de las suscripciones: el perfil,
 * la exportación, el borrado, la fusión de contactos y la retención.
 */

uses(PushFixtures::class);

beforeEach(function () {
    $this->pushSetUp(enabled: false);
    $this->api = '/api/w/'.$this->ws->publicId().'/onsite/push';
});

function pushSettingsBody(array $overrides = []): array
{
    return array_replace_recursive([
        'enabled' => true,
        'ask' => ['cart' => true, 'watch' => false],
        'prompt' => ['title' => '¿Te avisamos?', 'body' => 'Te avisamos si tu carrito se queda esperando.', 'accept' => 'Sí, avísame', 'dismiss' => 'Ahora no'],
    ], $overrides);
}

it('GET onsite/push: ajustes de fábrica (apagado), topes, disponibilidad, plugin y cifras', function () {
    $res = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    expect(array_keys($res->json()))->toBe(['settings', 'limits', 'available', 'unavailable_reason', 'plugin', 'stats'])
        ->and($res->json('settings.enabled'))->toBeFalse()
        ->and($res->json('settings.ask'))->toBe(['cart' => true, 'watch' => true])
        ->and($res->json('limits'))->toBe(['title' => 60, 'body' => 160, 'button' => 24, 'per_day' => 1, 'per_week' => 3])
        ->and($res->json('available'))->toBeTrue()->and($res->json('unavailable_reason'))->toBeNull()
        ->and($res->json('plugin.min'))->toBe('0.1.20')->and($res->json('plugin.old_sites'))->toBe([])
        ->and(array_keys($res->json('stats')))->toBe(['days', 'active', 'new', 'unsubscribed', 'expired', 'sent', 'clicked', 'sales', 'rate_limited_at']);

    // Una tienda con un plugin viejo aparece para actualizarlo.
    [$old] = $this->connectedSite($this->ws, 'vieja.co');
    $old->forceFill(['plugin_version' => '0.1.19'])->save();
    expect($this->actingAs($this->owner)->getJson($this->api)->json('plugin.old_sites'))->toBe([['id' => $old->publicId(), 'name' => 'vieja.co', 'plugin_version' => '0.1.19']]);
});

it('PUT onsite/push: guarda con auditoría, renueva widgets.json y respeta los permisos y los topes', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson($this->api)->assertOk();
    $this->actingAs($viewer)->putJson($this->api, pushSettingsBody())->assertForbidden();

    $this->actingAs($this->owner)->putJson($this->api, pushSettingsBody(['prompt' => ['title' => str_repeat('a', 61)]]))->assertStatus(422)->assertJsonValidationErrors('prompt.title');
    $this->actingAs($this->owner)->putJson($this->api, pushSettingsBody(['ask' => ['cart' => 'sí']]))->assertStatus(422);

    $saved = $this->actingAs($this->owner)->putJson($this->api, pushSettingsBody())->assertOk();
    expect($saved->json('settings.enabled'))->toBeTrue()->and($saved->json('settings.ask'))->toBe(['cart' => true, 'watch' => false])
        ->and(ShopperPush::settings($this->ws->fresh())['prompt']['body'])->toBe('Te avisamos si tu carrito se queda esperando.');
    $audit = DB::table('audit_logs')->where('action', 'push.settings_saved')->sole();
    expect(json_decode((string) $audit->changes, true))->toMatchArray(['enabled' => true, 'changed' => ['enabled', 'ask', 'prompt']]);

    $widget = $this->getJson("/p/{$this->key}/widgets.json?page_type=cart", ['Origin' => 'https://tienda.co'])->json('push');
    expect($widget['ask'])->toBe(['cart' => true, 'watch' => false])->and($widget['prompt']['title'])->toBe('¿Te avisamos?');
});

it('no se enciende sin una tienda WooCommerce conectada', function () {
    $this->site->forceFill(['status' => 'disconnected'])->save();
    $res = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    expect($res->json('available'))->toBeFalse()->and($res->json('unavailable_reason'))->toBe('no_store');
    $this->actingAs($this->owner)->putJson($this->api, pushSettingsBody())->assertStatus(422)->assertJsonValidationErrors('enabled');
    // Apagado sí se puede guardar.
    $this->actingAs($this->owner)->putJson($this->api, pushSettingsBody(['enabled' => false]))->assertOk();
});

it('las cifras: activas, nuevas por fuente, bajas, vencidas y avisos enviados y tocados del espacio de trabajo', function () {
    ShopperPush::save($this->ws, ['enabled' => true]);
    $a = $this->pushSubscription(['source' => 'cart']);
    $this->pushSubscription(['source' => 'watch', 'aid' => 'anon-2']);
    $c = $this->pushSubscription(['source' => 'watch', 'aid' => 'anon-3']);
    ShopperPush::unsubscribe($a, 'off');
    ShopperPush::expire($c);
    $stats = $this->actingAs($this->owner)->getJson($this->api)->json('stats');
    expect($stats['active'])->toBe(1)->and($stats['new'])->toBe(['cart' => 1, 'watch' => 2, 'prompt' => 0])
        ->and($stats['unsubscribed'])->toBe(1)->and($stats['expired'])->toBe(1)->and($stats['sent'])->toBe(0)
        ->and($stats['sales'])->toBe(['count' => 0, 'amount' => '0.00', 'currency' => 'COP']);
});

it('el perfil muestra cuántas activas y de qué navegador, sin endpoints', function () {
    ShopperPush::save($this->ws, ['enabled' => true]);
    $ana = $this->pushContact();
    $sub = $this->pushSubscription();
    $push = $this->actingAs($this->owner)->getJson('/api/w/'.$this->ws->publicId().'/contacts/'.$ana->publicId())->assertOk()->json('push');
    expect($push['active'])->toBe(1)->and($push['browsers'][0])->toMatchArray(['browser' => 'chrome', 'platform' => 'android', 'source' => 'cart'])
        ->and(json_encode($push))->not->toContain('fcm.googleapis.com')->not->toContain($sub->publicId());
});

it('privacidad: exporta sin endpoint ni llaves, borra las suscripciones (también las de sus navegadores) y sus avisos', function () {
    ShopperPush::save($this->ws, ['enabled' => true]);
    // Una tableta que aceptó antes de que se supiera quién era (solo por el aid), con un «avísame».
    $tablet = $this->pushSubscription(['aid' => 'anon-ana-tablet']);
    $ana = $this->pushContact();
    $this->pushSubscription();
    $this->pushRun(fn () => ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $ana->id, 'type' => 'anonymous_id', 'value' => 'anon-ana-tablet']));
    $this->pushRun(fn () => ProductWatch::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'push_subscription_id' => $tablet->id,
        'external_product_id' => '88', 'kind' => 'back_in_stock', 'channel' => 'push', 'status' => 'active']));
    // Otra persona no se toca.
    $this->pushSubscription(['aid' => 'anon-leo-1']);

    $export = $this->pushRun(fn () => app(ExportContactData::class)->handle($this->ws->fresh(), $ana->fresh()));
    expect($export['push_subscriptions'])->toHaveCount(1)
        ->and(array_keys($export['push_subscriptions'][0]))->toBe(['browser', 'platform', 'source', 'status', 'created_at', 'last_sent_at', 'last_clicked_at', 'ended_at'])
        ->and(json_encode($export))->not->toContain('fcm.googleapis.com');

    $counts = $this->pushRun(fn () => app(DeleteContactData::class)->handle($this->ws->fresh(), $ana->fresh()));
    expect($counts['push_subscriptions'])->toBe(2)->and($counts['product_watches'])->toBe(1)
        ->and(DB::table('shopper_push_subscriptions')->pluck('anonymous_id')->all())->toBe(['anon-leo-1'])
        ->and(DB::table('product_watches')->count())->toBe(0);
});

it('al fusionar dos contactos las suscripciones pasan al que queda', function () {
    ShopperPush::save($this->ws, ['enabled' => true]);
    $winner = $this->pushContact('anon-gana-1', 'ana@ejemplo.com');
    $loser = $this->pushContact('anon-pierde-1', 'ana.r@ejemplo.com');
    $sub = $this->pushSubscription(['aid' => 'anon-pierde-1']);
    expect($sub->contact_id)->toBe($loser->id);
    $this->pushRun(fn () => app(MergeContacts::class)->handle($winner->fresh(), $loser->fresh(), 'duplicado'));
    expect($sub->refresh()->contact_id)->toBe($winner->id);
});

it('la retención borra las vencidas y las de baja después de 30 días y deja las activas', function () {
    ShopperPush::save($this->ws, ['enabled' => true]);
    $active = $this->pushSubscription();
    $gone = $this->pushSubscription(['aid' => 'anon-2']);
    $recent = $this->pushSubscription(['aid' => 'anon-3']);
    ShopperPush::expire($gone);
    ShopperPush::unsubscribe($recent, 'off');
    DB::table('shopper_push_subscriptions')->where('id', $gone->id)->update(['ended_at' => now()->subDays(31)]);
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(DB::table('shopper_push_subscriptions')->orderBy('id')->pluck('id')->sort()->values()->all())->toBe(collect([$active->id, $recent->id])->sort()->values()->all());
});

it('el tablero de Mensajería cuenta el canal push (enviados y clics) y las cifras de «Avisos del navegador» también', function () {
    config(['igr.analytics.cache' => false]);
    $base = ['workspace_id' => $this->ws->id, 'contact_id' => null, 'channel' => 'push', 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'flow',
        'status' => 'sent', 'sent_at' => now(), 'created_at' => now()->subHour(), 'updated_at' => now()];
    DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid())] + $base);
    DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'clicked_at' => now()] + $base);
    $data = $this->actingAs($this->owner)->getJson('/api/w/'.$this->ws->publicId().'/analytics/messaging?compare=none')->assertOk()->json('data');
    expect(collect($data['by_channel'])->keyBy('channel')['push'])->toMatchArray(['sent' => 2, 'clicked' => 1, 'orders' => 0]);
    expect($this->actingAs($this->owner)->getJson($this->api)->json('stats'))->toMatchArray(['sent' => 2, 'clicked' => 1]);
});
