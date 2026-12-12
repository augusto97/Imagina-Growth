<?php

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\ReadableColor;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\BusinessHours;
use Illuminate\Support\Facades\Cache;

// El botón de WhatsApp con contexto (0.30.0, revisión de módulos W9; api-connector.md §8.3): color, saludo según el
// horario del negocio y el texto de la ficha de producto, calculados por el hub en widgets.json.
beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->key = $this->site->public_key;
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
    $this->travelTo(new DateTimeImmutable('2026-12-01 15:00:00', new DateTimeZone('UTC')));
});

/** Crea el botón (con lo de fábrica), le cambia el `wa` si se pide y lo activa. */
function waContextButton($test, ?array $wa = null): string
{
    $id = $test->actingAs($test->owner)->postJson("{$test->base}/widgets", ['name' => 'WhatsApp', 'kind' => 'wa_widget'])->assertCreated()->json('id');
    if ($wa !== null) {
        $test->actingAs($test->owner)->patchJson("{$test->base}/widgets/{$id}", ['variants' => [['content' => ['title' => 'Escríbenos', 'wa' => $wa]]]])->assertOk();
    }
    $test->actingAs($test->owner)->postJson("{$test->base}/widgets/{$id}/activate")->assertOk();

    return $id;
}

function waContextEntry($test): array
{
    $widgets = $test->getJson("/p/{$test->key}/widgets.json?page_type=product&path=/producto/camisa")->assertOk()->json('widgets');

    return collect($widgets)->firstWhere('kind', 'wa_widget')['wa'];
}

it('un botón nuevo sale verde, con el saludo según el horario de fábrica y el texto de la ficha', function () {
    $created = $this->actingAs($this->owner)->postJson("{$this->base}/widgets", ['name' => 'WhatsApp', 'kind' => 'wa_widget'])->assertCreated();
    expect($created->json('variants.0.content.wa'))->toMatchArray([
        'color' => 'whatsapp', 'greeting' => true, 'open_text' => 'Te respondemos en minutos', 'closed_text' => 'Te respondemos {cuando}',
        'product' => true, 'product_text' => 'Hola, me interesa {producto}: {url}',
    ]);

    waContextButton($this, ['number' => '+57 300 123 4567', 'text' => 'Hola', 'greeting' => true, 'product' => true]);
    $wa = waContextEntry($this);

    expect($wa)->toMatchArray(['number' => '573001234567', 'text' => 'Hola', 'position' => 'right', 'bg' => BrandKit::WHATSAPP_GREEN, 'fg' => '#FFFFFF'])
        ->and($wa['product'])->toBe('Hola, me interesa {producto}: {url}')
        ->and($wa['hours'])->toMatchArray(['tz' => 'America/Bogota', 'days' => [1, 2, 3, 4, 5], 'start' => 480, 'end' => 1080, 'open' => 'Te respondemos en minutos'])
        ->and($wa['hours']['closed'])->toBe(['Te respondemos hoy a las 8:00', 'Te respondemos mañana a las 8:00', 'Te respondemos el {d} a las 8:00'])
        // Los festivos de Colombia de los próximos 60 días, para que el navegador no abra un festivo.
        ->and($wa['hours']['off'])->toContain('2026-12-08', '2026-12-25', '2027-01-01')->not->toContain('2026-11-16');
});

it('usa el horario, la zona horaria y los festivos del negocio, y los textos propios', function () {
    $this->ws->forceFill(['timezone' => 'America/Mexico_City', 'country' => 'MX',
        'settings' => array_merge((array) $this->ws->settings, ['business_hours' => ['days' => [1, 2, 3, 4, 5, 6], 'start' => '09:30', 'end' => '19:00']])])->save();
    waContextButton($this, ['number' => '525512345678', 'text' => 'Hola', 'greeting' => true, 'open_text' => 'Estamos en línea', 'closed_text' => 'Volvemos {cuando} 👋']);
    $hours = waContextEntry($this)['hours'];

    expect($hours)->toMatchArray(['tz' => 'America/Mexico_City', 'days' => [1, 2, 3, 4, 5, 6], 'start' => 570, 'end' => 1140, 'open' => 'Estamos en línea'])
        ->and($hours['closed'][1])->toBe('Volvemos mañana a las 9:30 👋')
        // 25 de diciembre en México sí; el 8 de diciembre (festivo de Colombia) no.
        ->and($hours['off'])->toContain('2026-12-25')->not->toContain('2026-12-08');
});

it('con el color de la marca toma el del kit (o el de respaldo) con el texto legible', function () {
    waContextButton($this, ['number' => '573001234567', 'text' => '', 'color' => 'brand']);
    expect(waContextEntry($this))->toMatchArray(['bg' => BrandKit::FALLBACK, 'fg' => ReadableColor::on(BrandKit::FALLBACK, '#FFFFFF'), 'hours' => null, 'product' => null]);

    $this->ws->forceFill(['brand_kit' => ['color' => '#FDE68A']])->save();
    Cache::flush();
    $wa = waContextEntry($this);
    expect($wa['bg'])->toBe('#FDE68A')->and($wa['fg'])->not->toBe('#FFFFFF')->and($wa['fg'])->toBe(ReadableColor::on('#FDE68A', '#FFFFFF'));
});

it('un botón guardado antes de la 0.30.0 sigue como antes: verde, sin saludo ni producto', function () {
    OnsiteWidget::query()->create(['workspace_id' => $this->ws->id, 'site_id' => null, 'name' => 'Viejo', 'kind' => 'wa_widget', 'status' => 'active',
        'variants' => [['key' => 'a', 'weight' => 100, 'design' => ['position' => 'left'], 'content' => ['title' => 'Escríbenos', 'wa' => ['number' => '573001234567', 'text' => 'Hola']]]]]);

    expect(waContextEntry($this))->toBe(['number' => '573001234567', 'text' => 'Hola', 'position' => 'left', 'bg' => BrandKit::WHATSAPP_GREEN, 'fg' => '#FFFFFF', 'hours' => null, 'product' => null, 'call' => null]);
});

it('valida el color y deja los textos vacíos en los de fábrica', function () {
    $id = waContextButton($this, ['number' => '573001234567', 'text' => 'Hola', 'color' => 'rosado', 'greeting' => true, 'open_text' => '   ', 'closed_text' => '', 'product' => true, 'product_text' => '']);
    $wa = $this->actingAs($this->owner)->getJson("{$this->base}/widgets/{$id}")->assertOk()->json('variants.0.content.wa');

    expect($wa)->toMatchArray(['color' => 'whatsapp', 'open_text' => 'Te respondemos en minutos', 'closed_text' => 'Te respondemos {cuando}', 'product_text' => 'Hola, me interesa {producto}: {url}']);
    expect(mb_strlen((string) $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$id}", ['variants' => [['content' => ['wa' => ['number' => '573001234567', 'open_text' => str_repeat('a', 200)]]]]])
        ->assertOk()->json('variants.0.content.wa.open_text')))->toBe(80);
});

it('la plantilla del botón trae el número del negocio y lo nuevo de fábrica', function () {
    $this->ws->forceFill(['settings' => array_merge((array) $this->ws->settings, ['business_profile' => ['whatsapp' => '300 765 4321']])])->save();
    $wa = $this->actingAs($this->owner)->postJson("{$this->base}/widgets", ['name' => 'WhatsApp', 'template' => 'wa_button'])->assertCreated()->json('variants.0.content.wa');

    expect($wa)->toMatchArray(['number' => '573007654321', 'color' => 'whatsapp', 'greeting' => true, 'product' => true]);
});

it('las opciones del editor dan el horario, los colores y los sitios con un plugin anterior al 0.1.10', function () {
    $this->site->forceFill(['plugin_version' => '0.1.9'])->save();
    $options = $this->actingAs($this->owner)->getJson("{$this->base}/options")->assertOk()->json('wa_button');

    // Un horario por día (0.34.0, A11): lunes a viernes de 8:00 a 18:00 y los festivos cerrados.
    expect($options)->toMatchArray(['hours' => null, 'default_hours' => BusinessHours::DEFAULT,
        'brand_color' => null, 'whatsapp_color' => BrandKit::WHATSAPP_GREEN, 'plugin' => '0.1.10'])
        ->and($options['old_sites'])->toBe([['id' => $this->site->publicId(), 'name' => 'tienda.co', 'plugin_version' => '0.1.9']]);

    $this->site->forceFill(['plugin_version' => '0.1.10'])->save();
    $this->ws->forceFill(['brand_kit' => ['color' => '#E11D48']])->save();
    $options = $this->actingAs($this->owner)->getJson("{$this->base}/options")->assertOk()->json('wa_button');
    expect($options['old_sites'])->toBe([])->and($options['brand_color'])->toBe('#E11D48');
});

it('guardar el widget renueva widgets.json en la caché', function () {
    $id = waContextButton($this, ['number' => '573001234567', 'text' => 'Hola']);
    expect(waContextEntry($this)['bg'])->toBe(BrandKit::WHATSAPP_GREEN);
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$id}", ['variants' => [['content' => ['wa' => ['number' => '573001234567', 'color' => 'brand']]]]])->assertOk();
    expect(waContextEntry($this)['bg'])->toBe(BrandKit::FALLBACK)->and(WidgetsCache::TTL)->toBe(300);
});
