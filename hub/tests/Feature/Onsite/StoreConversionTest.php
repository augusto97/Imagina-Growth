<?php

use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Onsite\Support\WidgetSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Recommendations\Support\CommerceFixtures;

uses(CommerceFixtures::class);

/*
 * Conversión en la tienda (0.55.0, modulos.md M12 y M16; api-connector.md §8.3): la barra de envío gratis, «sale hoy» o
 * la cuenta regresiva, el botón de compra fijo, los sugeridos al agregar al carrito y la popularidad real de la ficha;
 * la regla por ciudad de todos los widgets. No piden datos ni dan cupón y llegan con el plugin 0.1.18.
 */
beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->commerceSetUp();
    $this->key = $this->site->public_key;
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
    $this->travelTo(new DateTimeImmutable('2026-12-01 15:00:00', new DateTimeZone('UTC')));
    $this->site->forceFill(['plugin_version' => '0.1.18'])->save();
});

/** Crea un widget de conversión con lo de fábrica, le cambia lo que se pida y devuelve su ID público. */
function storeConversionWidget($test, string $kind, array $patch = []): string
{
    $id = $test->actingAs($test->owner)->postJson("{$test->base}/widgets", ['name' => "Tienda {$kind}", 'kind' => $kind])->assertCreated()->json('id');
    if ($patch !== []) {
        $test->actingAs($test->owner)->patchJson("{$test->base}/widgets/{$id}", $patch)->assertOk();
    }

    return $id;
}

/** @return array<string, mixed>|null la entrada del widget en widgets.json */
function storeConversionEntry($test, string $id, string $pageType = 'product'): ?array
{
    Cache::flush();
    $widgets = $test->getJson("/p/{$test->key}/widgets.json?page_type={$pageType}&path=/producto/camisa")->assertOk()->json('widgets');

    return collect($widgets)->firstWhere('id', $id);
}

it('los cuatro salen de fábrica sin datos, sin cupón, al instante y sin límite de vistas', function () {
    foreach (['store_bar', 'sticky_buy', 'cart_suggest', 'popularity'] as $kind) {
        $w = $this->actingAs($this->owner)->postJson("{$this->base}/widgets", ['name' => $kind, 'kind' => $kind])->assertCreated()->json();
        expect($w['consent_config']['channels'])->toBe([])
            ->and($w['coupon_config']['enabled'])->toBeFalse()
            ->and($w['targeting']['trigger'])->toBe(['type' => 'immediate', 'value' => null])
            ->and($w['targeting']['frequency'])->toBe(['max_views' => 0, 'cooldown_days' => 0])
            ->and($w['targeting']['hide_for_subscribers'])->toBeFalse()
            ->and($w['targeting']['cities'])->toBe([])
            ->and($w['variants'][0]['content'])->not->toHaveKey('fields');
    }

    $bar = $this->actingAs($this->owner)->getJson("{$this->base}/widgets/".storeConversionWidget($this, 'store_bar'))->assertOk()->json('variants.0');
    expect($bar['content'])->toBe(['mode' => 'free_shipping', 'text' => 'Te faltan {faltan} para el envío gratis', 'done_text' => '¡Tu pedido ya tiene envío gratis!',
        'amount' => null, 'cutoff' => '14:00', 'ship_days' => [1, 2, 3, 4, 5], 'cta' => '', 'url' => ''])
        ->and($bar['design']['position'])->toBe('top');
});

it('el validador fuerza la ficha y el disparador, limpia los textos y nunca da cupón', function () {
    $id = storeConversionWidget($this, 'sticky_buy');
    $res = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$id}", [
        'targeting' => ['trigger' => ['type' => 'exit_intent'], 'page_types' => ['home', 'cart'], 'devices' => ['mobile']],
        'coupon_config' => ['enabled' => true, 'kind' => 'percent', 'amount' => 10],
        'variants' => [['content' => ['cta' => '<b>Lo quiero</b>', 'show_price' => false, 'fields' => [['key' => 'email']]], 'design' => ['position' => 'center']]],
    ])->assertOk();
    expect($res->json('targeting.page_types'))->toBe(['product'])
        ->and($res->json('targeting.trigger.type'))->toBe('immediate')
        ->and($res->json('coupon_config.enabled'))->toBeFalse()
        ->and($res->json('variants.0.content'))->toBe(['cta' => 'Lo quiero', 'show_price' => false])
        ->and($res->json('variants.0.design'))->not->toHaveKey('position');

    $pop = storeConversionWidget($this, 'popularity');
    $res = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$pop}", ['variants' => [['content' => ['metric' => 'sold_7d', 'min' => 1, 'text' => '']]]])->assertOk();
    // Nunca menos de 3 y, sin texto, el de fábrica de esa métrica (unidades, no personas).
    expect($res->json('variants.0.content'))->toBe(['metric' => 'sold_7d', 'min' => WidgetSchema::POPULARITY_FLOOR, 'text' => 'Se vendieron {n} en los últimos 7 días']);

    $cart = storeConversionWidget($this, 'cart_suggest', ['variants' => [['content' => ['title' => 'Llévate también', 'cta' => 'Sumar', 'limit' => 9]]]]);
    expect($this->actingAs($this->owner)->getJson("{$this->base}/widgets/{$cart}")->json('variants.0.content'))->toBe(['title' => 'Llévate también', 'cta' => 'Sumar', 'limit' => 4]);
});

it('la barra de envío gratis pide el monto; «sale hoy», días y hora; la cuenta regresiva, la fecha de fin', function () {
    $free = storeConversionWidget($this, 'store_bar');
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$free}/activate")->assertUnprocessable()->assertJsonValidationErrors('content.amount');
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$free}", ['variants' => [['content' => ['mode' => 'free_shipping', 'amount' => '150000']]]])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$free}/activate")->assertOk()->assertJsonPath('status', 'active');

    $ships = storeConversionWidget($this, 'store_bar', ['variants' => [['content' => ['mode' => 'ships_today', 'ship_days' => [], 'cutoff' => '25:00']]]]);
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$ships}/activate")->assertUnprocessable()->assertJsonValidationErrors('content.cutoff');
    $res = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$ships}", ['variants' => [['content' => ['mode' => 'ships_today', 'ship_days' => [6, 1, 1, 9], 'cutoff' => '13:30']]]])->assertOk();
    // Con el modo cambiado y sin textos, los de fábrica de «sale hoy».
    expect($res->json('variants.0.content'))->toMatchArray(['ship_days' => [1, 6], 'cutoff' => '13:30', 'amount' => null,
        'text' => 'Pide en las próximas {tiempo} y sale hoy', 'done_text' => 'Pide hoy y sale {dia}']);
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$ships}/activate")->assertOk();

    $countdown = storeConversionWidget($this, 'store_bar', ['variants' => [['content' => ['mode' => 'countdown', 'done_text' => 'Se acabó']]]]);
    expect($this->actingAs($this->owner)->getJson("{$this->base}/widgets/{$countdown}")->json('variants.0.content.done_text'))->toBe('');
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$countdown}/activate")->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$countdown}", ['ends_at' => '2026-12-05T05:00:00Z'])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$countdown}/activate")->assertOk();
});

it('widgets.json publica la barra con la zona, los festivos y el fin real, sin casillas ni cupón', function () {
    $id = storeConversionWidget($this, 'store_bar', ['ends_at' => '2026-12-20T05:00:00Z',
        'variants' => [['content' => ['mode' => 'countdown'], 'design' => ['position' => 'bottom']]]]);
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$id}/activate")->assertOk();

    $entry = storeConversionEntry($this, $id, 'home');
    expect($entry['kind'])->toBe('store_bar')
        ->and($entry['gives_coupon'])->toBeFalse()
        ->and($entry['content'])->toMatchArray(['mode' => 'countdown', 'text' => 'La promo termina en {tiempo}', 'done_text' => '', 'consents' => []])
        ->and($entry['design']['position'])->toBe('bottom')
        ->and($entry['targeting']['cities'])->toBe([])
        ->and($entry['store'])->toMatchArray(['tz' => 'America/Bogota', 'ends' => '2026-12-20T05:00:00Z'])
        // Los festivos de Colombia de los próximos 60 días: ese día no se despacha.
        ->and($entry['store']['off'])->toContain('2026-12-08', '2026-12-25', '2027-01-01')->not->toContain('2026-11-17');
});

it('con un plugin anterior al 0.1.18 no se publican; las opciones dicen qué sitios actualizar', function () {
    $id = storeConversionWidget($this, 'popularity');
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$id}/activate")->assertOk();
    expect(storeConversionEntry($this, $id))->not->toBeNull();

    $this->site->forceFill(['plugin_version' => '0.1.17'])->save();
    expect(storeConversionEntry($this, $id))->toBeNull();

    $options = $this->actingAs($this->owner)->getJson("{$this->base}/options")->assertOk();
    expect($options->json('conversion_widgets.plugin'))->toBe('0.1.18')
        ->and($options->json('conversion_widgets.old_sites.0'))->toMatchArray(['id' => $this->site->publicId(), 'plugin_version' => '0.1.17'])
        ->and($options->json('kinds'))->toContain('store_bar', 'sticky_buy', 'cart_suggest', 'popularity');
});

it('popularity: unidades vendidas y visitas reales, nunca una cifra menor que 3, con caché pública', function () {
    $this->commerceProduct('88', 'Camisa de lino', ['12'], ['purchases_7d' => 2, 'purchases_30d' => 14, 'views_30d' => 230]);
    $this->commerceProduct('91', 'Sombrero', ['12'], ['purchases_7d' => 0, 'purchases_30d' => 1, 'views_30d' => 2]);

    $res = $this->call('GET', "/p/{$this->key}/popularity?product_id=88", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk();
    expect($res->json())->toBe(['sold_7d' => null, 'sold_30d' => 14, 'views_30d' => 230])
        ->and($res->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=600')
        ->and($res->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co');

    expect($this->getJson("/p/{$this->key}/popularity?product_id=91")->assertOk()->json())->toBe(['sold_7d' => null, 'sold_30d' => null, 'views_30d' => null])
        ->and($this->getJson("/p/{$this->key}/popularity?product_id=999")->assertOk()->json())->toBe(['sold_7d' => null, 'sold_30d' => null, 'views_30d' => null]);
    $this->getJson("/p/{$this->key}/popularity?product_id=<script>")->assertStatus(422);
    $this->getJson('/p/clave-inventada/popularity?product_id=88')->assertNotFound();

    // Un producto borrado del catálogo no cuenta.
    $this->commerceRun(fn () => DB::table('products')->where('external_id', '88')->update(['deleted_at' => now()]));
    expect($this->getJson("/p/{$this->key}/popularity?product_id=88")->json('sold_30d'))->toBeNull();
});

it('la regla por ciudad se guarda sin repetidas y visitor.json trae la ciudad solo si un widget la usa', function () {
    $id = storeConversionWidget($this, 'store_bar', ['variants' => [['content' => ['amount' => '120000']]],
        'targeting' => ['cities' => [' Bogotá ', 'bogota', 'Medellín', '', 42]]]);
    expect($this->actingAs($this->owner)->getJson("{$this->base}/widgets/{$id}")->json('targeting.cities'))->toBe(['Bogotá', 'Medellín']);
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$id}", ['targeting' => ['cities' => array_map(fn ($i) => "Ciudad {$i}", range(1, 31))]])
        ->assertUnprocessable()->assertJsonValidationErrors('targeting.cities');

    $visitor = fn (array $headers = [], string $aid = 'aid-sin-cuenta-1') => $this->call('GET', "/p/{$this->key}/visitor.json?aid={$aid}", [], [], [], $headers)->assertOk()->json();

    // Sin widgets con ciudades activos, la ciudad no viaja.
    expect($visitor(['HTTP_CF_IPCITY' => 'Bogotá']))->not->toHaveKey('city');

    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$id}/activate")->assertOk();
    expect($visitor(['HTTP_CF_IPCITY' => 'Bogotá D.C.']))->toMatchArray(['city' => 'bogota d.c.'])
        ->and($visitor(['HTTP_CF_IPCITY' => 'Medell%C3%ADn']))->toMatchArray(['city' => 'medellin'])
        ->and($visitor())->toMatchArray(['city' => null]);

    // De un contacto conocido manda su ciudad, no la de la conexión.
    $contact = $this->commerceContact(['city' => 'Cali']);
    $this->commerceRun(fn () => ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'type' => 'anonymous_id', 'value' => 'aid-cali-1234']));
    expect($visitor(['HTTP_CF_IPCITY' => 'Bogotá'], 'aid-cali-1234'))->toMatchArray(['known' => true, 'city' => 'cali']);
});

it('las seis plantillas de la galería venden en una tienda y no dan cupón', function () {
    $templates = collect($this->actingAs($this->owner)->getJson("{$this->base}/options")->assertOk()->json('templates'))->keyBy('key');
    foreach (['free_shipping_progress' => 'store_bar', 'ships_today' => 'store_bar', 'countdown_bar' => 'store_bar', 'sticky_buy' => 'sticky_buy',
        'cart_suggest' => 'cart_suggest', 'popularity' => 'popularity'] as $key => $kind) {
        expect($templates[$key])->toMatchArray(['kind' => $kind, 'objective' => 'sell', 'audience' => 'store', 'gives_coupon' => false]);
    }
    $ships = $this->actingAs($this->owner)->postJson("{$this->base}/widgets", ['name' => 'Sale hoy', 'template' => 'ships_today'])->assertCreated();
    expect($ships->json('variants.0.content'))->toMatchArray(['mode' => 'ships_today', 'text' => 'Pide en las próximas {tiempo} y sale hoy'])
        ->and($ships->json('status'))->toBe('draft');
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$ships->json('id')}/activate")->assertOk();

    // La vista previa en vivo no aplica: el editor los dibuja con datos de ejemplo.
    $this->actingAs($this->owner)->getJson("{$this->base}/templates/popularity/preview")->assertOk()->assertExactJson(['html' => null, 'reason' => 'not_available']);
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$ships->json('id')}/preview", [])->assertOk()->assertJsonPath('reason', 'not_available');
});
