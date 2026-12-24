<?php

declare(strict_types=1);

use App\Domain\HelpPage\Support\HelpItems;
use App\Domain\HelpPage\Support\HelpSettings;
use App\Domain\HelpPage\Support\HelpSlug;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/HelpFixtures.php';

/*
 * Una clínica no tiene envíos (0.91.0): en su ficha, esa parte es «Dónde atiendes» y la de cambios, «Cancelaciones, reprogramaciones y garantías».
 * La página lo pregunta así, con sus temas; y si el negocio pasa de tienda a servicios, los enlaces de antes siguen abriendo.
 */

beforeEach(function () {
    hlpSetup($this, 'Clínica Sonrisa');
    $this->ws->forceFill(['vertical' => 'health'])->save();
    hlpProfile($this, ['shipping' => 'Atendemos en la sede norte y a domicilio en Manizales.', 'returns' => 'Avísanos con 24 horas para cambiar tu cita sin costo.', 'payment_methods' => 'Efectivo y tarjeta.']);
});

it('pregunta dónde atienden y cómo se cancela, no cómo son los envíos', function () {
    $items = collect($this->getJson("{$this->api}/items")->assertOk()->json('items'))->keyBy('id');
    expect($items['profile:shipping'])->toMatchArray(['title' => '¿Dónde atienden?', 'topic' => 'horarios'])
        ->and($items['profile:returns'])->toMatchArray(['title' => '¿Cómo son las cancelaciones y los cambios?', 'topic' => 'cambios'])
        ->and($items['profile:payment_methods']['title'])->toBe('¿Cómo puedo pagar?');

    hlpShow($this, 'profile:shipping', 'profile:returns');
    hlpOn($this);
    hlpVisit($this)->assertOk()->assertSee('¿Dónde atienden?')->assertSee('Cancelaciones y garantías')->assertDontSee('Envíos')->assertDontSee('devoluciones');
    hlpVisit($this, '/donde-atienden')->assertOk()->assertSee('Atendemos en la sede norte');
    hlpVisit($this, '/cancelaciones-y-cambios')->assertOk()->assertSee('Avísanos con 24 horas');
});

it('sus temas no hablan de envíos ni de pedidos', function () {
    expect(array_column($this->getJson($this->api)->assertOk()->json('settings.topics'), 'name', 'key'))
        ->toBe(['citas' => 'Citas', 'cambios' => 'Cancelaciones y garantías', 'pagos' => 'Pagos', 'horarios' => 'Horarios y dónde estamos']);

    // Uno que vende y además atiende tiene todos.
    $this->putJson("/api/w/{$this->ws->publicId()}/onboarding", ['business_type' => 'both'])->assertOk();
    expect(array_column($this->getJson($this->api)->json('settings.topics'), 'key'))->toContain('envios', 'citas')
        ->and(collect($this->getJson("{$this->api}/items")->json('items'))->firstWhere('id', 'profile:shipping')['title'])->toBe('¿Cómo son los envíos?');
});

it('si pasa de tienda a servicios, el enlace que ya compartió lleva a la misma respuesta', function () {
    $this->ws->forceFill(['vertical' => 'store'])->save();
    hlpShow($this, 'profile:shipping');
    hlpOn($this);
    hlpVisit($this, '/envios')->assertOk()->assertSee('¿Cómo son los envíos?');
    hlpVisit($this, '/donde-atienden')->assertRedirect("{$this->page}/envios");

    $this->ws->forceFill(['vertical' => 'health'])->save();
    app('cache')->flush();
    hlpVisit($this, '/donde-atienden')->assertOk()->assertSee('¿Dónde atienden?');
    hlpVisit($this, '/envios')->assertStatus(301)->assertRedirect("{$this->page}/donde-atienden");
    // Sin tenerla a la vista, ninguna de las dos direcciones dice que existe.
    hlpVisit($this, '/cancelaciones-y-cambios')->assertNotFound();
    hlpVisit($this, '/cambios-y-devoluciones')->assertNotFound();
});

it('nadie más se queda con la dirección de una política, ni la de una tienda ni la de servicios', function () {
    foreach ([HelpItems::POLICIES, HelpItems::SERVICES] as $policies) {
        foreach ($policies as [$slug]) {
            expect(HelpSlug::free(str_replace('-', ' ', $slug), []))->toBe($slug.'-2');
        }
    }
});

it('con los temas ya guardados no pregunta a qué se dedica en cada visita', function () {
    HelpSettings::save($this->ws, ['on' => true, 'topics' => [['key' => 'citas', 'name' => 'Citas']]]);
    hlpShow($this, 'profile:shipping');
    hlpVisit($this)->assertOk();
    DB::enableQueryLog();
    hlpVisit($this)->assertOk();
    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'workspace_onboarding')))->toBe([]);
});
