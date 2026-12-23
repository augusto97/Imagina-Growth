<?php

use App\Domain\Quotes\Support\QuoteCapture;
use App\Domain\Sites\Models\Site;
use Carbon\CarbonImmutable;

require_once __DIR__.'/PackageFixtures.php';
require_once dirname(__DIR__).'/Quotes/QuoteFixtures.php';

/*
 * El dinero en las páginas públicas se escribe como en el país del negocio (0.84.0, K24): en México, «$1.500,00» se lee como un
 * peso y medio. La reserva, el pago de una hora apartada, los paquetes y el cotizador usan el mismo formato que el chat, y la
 * página dice en qué idioma está.
 */

beforeEach(function () {
    config(['app.url' => 'https://growth.example.test']);
    packageSetup($this);
    $this->mexican = function (): void {
        $this->ws->forceFill(['timezone' => 'America/Mexico_City', 'country' => 'MX', 'currency' => 'MXN', 'locale' => 'es-MX'])->save();
        $this->account->forceFill(['currency' => 'MXN', 'country' => 'MX'])->save();
    };
    $this->site = Site::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->firstOrFail();
    $this->page = "/p/{$this->ws->publicId()}";
    $this->calc = quoteCalculator($this->ws, ['capture' => ['required' => false] + QuoteCapture::defaults(), 'definition' => quoteAreaDefinition([
        'base_price' => 0, 'minimum' => 0, 'range_pct' => 0, 'round_to' => 0, 'fields' => [
            ['key' => 'area', 'label' => 'Área', 'type' => 'number', 'unit' => 'm²', 'min' => 5, 'max' => 2000, 'unit_price' => 1250.5],
            ['key' => 'tipo', 'label' => 'Tipo', 'type' => 'select', 'options' => [['value' => 'a', 'label' => 'Con techo', 'price' => 1500, 'multiplier' => 1], ['value' => 'b', 'label' => 'Sin techo', 'price' => 0, 'multiplier' => 1]]],
        ],
    ])]);
});

function moneyQuote($test, string $area = '1000'): string
{
    $done = $test->post("{$test->page}/cotizar/{$test->calc->publicId()}", ['a' => ['area' => $area, 'tipo' => 'a']]);
    $done->assertStatus(303);

    return (string) $done->headers->get('Location');
}

it('un negocio de México ve sus precios como los escribe la gente de allá, en la reserva y en los paquetes', function () {
    ($this->mexican)();
    bookingService($this->ws, ['name' => 'Control', 'slug' => 'control', 'price' => '1500.5']);

    $this->get("{$this->page}/reservar")->assertOk()->assertSee('<html lang="es-MX">', false)
        ->assertSee('$1,500.50 MXN')->assertSee('$450,000.00 MXN')->assertDontSee('1.500,50')->assertDontSee('450.000');
    $this->get("{$this->page}/reservar/paquete/{$this->package->publicId()}")->assertOk()->assertSee('<html lang="es-MX">', false)
        ->assertSee('$450,000.00 MXN')->assertDontSee('450.000');
    // También la página de un enlace que ya no existe.
    $this->get("{$this->page}/reservar/no-existe")->assertNotFound()->assertSee('<html lang="es-MX">', false);
    expect(app()->getLocale())->toBe('es'); // y no se queda para la petición siguiente
});

it('el cotizador, su resultado y el del sitio usan el mismo formato', function () {
    ($this->mexican)();
    $url = "{$this->page}/cotizar/{$this->calc->publicId()}";
    $this->get($url)->assertOk()->assertSee('$1,250.50 por m²')->assertSee('+ $1,500')->assertDontSee('1.250,50')->assertDontSee('1.500');

    $result = moneyQuote($this);
    // 1.000 m² × 1.250,50 + 1.500: el precio y lo que incluye.
    $this->get($result)->assertOk()->assertSee('$1,252,000.00 MXN')->assertSee('Área (1,000 m²)')->assertDontSee('1.252.000');

    $json = $this->call('POST', "/p/{$this->site->public_key}/quotes/{$this->calc->publicId()}/estimate", server: ['CONTENT_TYPE' => 'text/plain'],
        content: (string) json_encode(['answers' => ['area' => 1000, 'tipo' => 'a']]))->assertOk()->json();
    expect($json['estimate']['text'])->toBe('$1,252,000.00 MXN')->and($json['lines'][0]['label'])->toBe('Área (1,000 m²)');
    // Un número fuera de los límites se explica con los límites bien escritos.
    $this->post($url, ['a' => ['area' => '5000', 'tipo' => 'a']])->assertStatus(422)->assertSee('Escribe un número entre 5 y 2,000.');
});

it('en Colombia queda como siempre', function () {
    $this->get("{$this->page}/reservar")->assertOk()->assertSee('<html lang="es-CO">', false)->assertSee('$450.000 COP');
    $url = "{$this->page}/cotizar/{$this->calc->publicId()}";
    $this->get($url)->assertOk()->assertSee('por m²')->assertSee('+ $1.500');
    $this->get(moneyQuote($this))->assertOk()->assertSee('$1.252.000 COP')->assertSee('Área (1.000 m²)');
});

it('lo que se aparta y se paga dice el mismo dinero que el servicio', function () {
    ($this->mexican)();
    bookingService($this->ws, ['name' => 'Consulta', 'slug' => 'consulta', 'price' => '1500.5', 'payment_mode' => 'before', 'slot_interval_min' => 60]);
    $at = CarbonImmutable::parse('2027-01-06 15:00', 'America/Mexico_City');
    $res = $this->post("{$this->page}/reservar/consulta", ['start' => $at->utc()->toIso8601ZuluString(), 'name' => 'Ana Ruiz', 'phone' => '55 1234 5678', 'email' => 'ana@example.com', 't' => bookingStamp($this->ws)]);
    $res->assertStatus(303);
    $this->get((string) $res->headers->get('Location'))->assertOk()->assertSee('<html lang="es-MX">', false)->assertSee('$1,500.50 MXN')->assertDontSee('1.500,50');
});
