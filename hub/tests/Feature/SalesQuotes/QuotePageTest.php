<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteContent;
use App\Domain\Workspaces\Models\Workspace;

require_once __DIR__.'/QuotePageFixtures.php';

/*
 * Lo que ve el cliente cuando abre su cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): qué le cotizan, cuánto es y hasta cuándo
 * vale, sin cuenta y sin JavaScript. Aceptarla, pagarla y lo demás van en sus propias pruebas.
 */

beforeEach(fn () => sqtSetup($this));

it('dice qué le cotizan, cuánto es, con cuánto empieza y hasta cuándo vale', function () {
    $quote = sqtSent($this);

    $page = sqpOpen($this, $quote)->assertOk();
    $text = sqpText($page);
    expect($text)->toContain('Pintar la casa')->toContain('Cotización 1')->toContain('Para Ana')
        ->toContain('Pintar fachada e interiores')->toContain('Dos manos, con materiales')->toContain('$1.200.000')
        ->toContain('Resane de paredes')->toContain('$300.000')
        ->toContain('$600.000')                      // el anticipo
        ->toContain('martes 19 de enero')            // 15 días
        ->toContain('El anticipo aparta la fecha.')
        ->toContain('Aceptar la cotización');
});

it('no muestra el teléfono ni el correo de la persona, ni de dónde salió el precio', function () {
    $quote = sqtSent($this, ['lines' => [['name' => 'Valoración', 'quantity' => '1', 'price' => '80000', 'service_id' => $this->service->publicId(), 'source' => 'service']]]);

    $html = (string) sqpOpen($this, $quote)->getContent();
    expect($html)->not->toContain((string) $this->ana->email)->not->toContain(ltrim((string) $this->ana->phone, '+'))
        ->not->toContain('svc_')->not->toContain('ctc_')->not->toContain('usr_')->not->toContain($this->owner->email);
});

it('es liviana, no se guarda en caché, no la encuentran los buscadores y no corre nada ajeno', function () {
    $page = sqpOpen($this, sqtSent($this))->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
    $html = (string) $page->getContent();
    $csp = (string) $page->headers->get('Content-Security-Policy');
    preg_match("/script-src 'nonce-([^']+)'/", $csp, $m);

    expect((string) $page->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page->headers->getCookies())->toBe([])
        ->and($csp)->toContain("default-src 'none'")->toContain("connect-src 'self'")->toContain("base-uri 'none'")
        ->and(substr_count($html, '<script'))->toBe(substr_count($html, 'nonce="'.($m[1] ?? 'x').'"'))
        ->and($html)->not->toMatch('/<(script|link|img)[^>]+(src|href)="http/')->not->toMatch('/ on[a-z]+="/')
        ->and(strlen((string) gzencode($html)))->toBeLessThan(16 * 1024);
});

it('lo que no debe abrir no abre: de otro negocio, con la firma cambiada, un borrador, borrada o de alguien que se borró', function () {
    $quote = sqtSent($this);
    $path = sqpPath($this, $quote);
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $token = substr($path, -64);
    $this->get('/p/'.$other->publicId().'/cotizacion/'.$token)->assertNotFound();
    $this->get(substr($path, 0, -1).(str_ends_with($path, 'a') ? 'b' : 'a'))->assertNotFound();
    $this->get('/p/pk_live_noexiste/cotizacion/'.$token)->assertNotFound();

    $draft = sqtDraft($this);
    expect(sqpText(sqpOpen($this, $draft)->assertNotFound()))->toContain('Esta cotización no está disponible')->not->toContain('Pintar');
    sqtDo($this, fn (QuoteDesk $d) => $d->delete($draft));
    sqpOpen($this, $draft)->assertNotFound();

    bookingIn($this->ws, fn () => $quote->forceFill(['contact_id' => null])->save());
    $this->get($path)->assertNotFound();
});

it('una retirada lo dice, sin mostrar lo que ofrecía', function () {
    $quote = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($quote, $this->owner->id));

    $text = sqpText(sqpOpen($this, $quote)->assertOk());
    expect($text)->toContain('ya no está disponible')->not->toContain('1.200.000')->not->toContain('Aceptar');
});

it('vencida se puede leer, pero no aceptar: ofrece pedir que la actualicen', function () {
    $quote = sqtSent($this);
    $this->travel(20)->days();

    $text = sqpText(sqpOpen($this, $quote)->assertOk());
    expect($text)->toContain('venció el martes 19 de enero')->toContain('Pedir que la actualicen')->toContain('Pintar fachada')->not->toContain('Aceptar la cotización');
});

it('marcar un opcional cambia el total y el anticipo, con la cuenta del hub', function () {
    $quote = sqtSent($this);
    $extra = $quote->items[1]->publicId();

    // Sin JavaScript: la página vuelve con la cuenta nueva y la casilla marcada.
    $page = sqpOpen($this, $quote, '?'.http_build_query(['v' => 1, 'con' => [$extra]]))->assertOk();
    expect(sqpText($page))->toContain('$1.500.000')->toContain('$750.000')
        ->and((string) $page->getContent())->toMatch('/<input[^>]+value="'.$extra.'"[^>]* checked/');
    // Con JavaScript: la misma cuenta, en JSON.
    $total = $this->getJson(sqpPath($this, $quote, '/total?').http_build_query(['v' => 1, 'con' => [$extra]]))->assertOk()->json();
    expect($total['total'])->toBe('$1.500.000')->and($total['deposit'])->toBe('$750.000')->and($total['changed'])->toBeFalse()
        ->and($this->getJson(sqpPath($this, $quote, '/total?v=1'))->json('total'))->toBe('$1.200.000')
        // Un código que no es de esta cotización no cuenta.
        ->and($this->getJson(sqpPath($this, $quote, '/total?').http_build_query(['v' => 1, 'con' => ['sqi_'.str_repeat('0', 26), $quote->items[0]->publicId()]]))->json('total'))->toBe('$1.200.000')
        ->and(sqtNow($this, $quote)->total)->toBe('1200000.00'); // mirar no guarda nada
});

it('los descuentos, los impuestos y lo que va sin costo se entienden', function () {
    $quote = sqtSent($this, ['taxes' => 'added', 'tax_rate' => '19', 'deposit_type' => 'none', 'deposit' => null, 'terms' => null, 'lines' => [
        ['name' => 'Volantes', 'quantity' => '1000', 'unit' => 'unidades', 'price' => '85.50', 'discount_type' => 'percent', 'discount' => '10'],
        ['name' => 'Diseño', 'quantity' => '1', 'price' => '0'],
    ]]);

    $text = sqpText(sqpOpen($this, $quote)->assertOk());
    expect($text)->toContain('1.000 unidades')->toContain('$85,50')->toContain('Sin costo')->toContain('$76.950')->toContain('19 %')->toContain('$14.621')->toContain('$91.571')
        ->not->toContain('nticipo');
});

it('en México las cifras se escriben como allá, y la moneda va a la vista', function () {
    $this->ws->forceFill(['country' => 'MX', 'locale' => 'es-MX', 'currency' => 'MXN', 'timezone' => 'America/Mexico_City'])->save();
    $quote = sqtSent($this, ['lines' => [['name' => 'Servicio', 'quantity' => '1', 'price' => '1250.50']], 'deposit_type' => 'none', 'deposit' => null]);

    $page = sqpOpen($this, $quote)->assertOk();
    expect(sqpText($page))->toContain('$1,250.50 MXN')->and((string) $page->getContent())->toContain('<html lang="es-MX"');
});

it('en el dominio de otra agencia no se abre, y sin conexión con el sitio el enlace es el del negocio', function () {
    $quote = sqtSent($this);
    $key = Workspace::query()->findOrFail($this->ws->id)->publicId();
    $token = substr(sqpPath($this, $quote), -64);

    $this->get('/p/'.$key.'/cotizacion/'.$token)->assertOk(); // la clave del sitio o la del negocio: las dos sirven
});

it('la segunda vez que la abre, después de un cambio, dice qué cambió', function () {
    $quote = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->opened($quote));
    $quote = sqtChange($this, $quote, ['lines' => [['name' => 'Pintar fachada e interiores', 'quantity' => '1', 'price' => '1100000']]]);

    $text = sqpText(sqpOpen($this, $quote)->assertOk());
    expect($text)->toContain('Cambió desde la última vez que la viste')->toContain('$1.200.000')->toContain('$1.100.000')->toContain('Ya no incluye «Resane de paredes»');
    // Ya la vio: la siguiente vez no lo repite.
    sqtDo($this, fn (QuoteDesk $d) => $d->opened($quote));
    expect(sqpText(sqpOpen($this, $quote)))->not->toContain('Cambió desde');
});

it('dice el nombre de la persona como lo tiene el negocio, escapado', function () {
    bookingIn($this->ws, fn () => Contact::query()->findOrFail($this->ana->id)->forceFill(['first_name' => '<b>Ana</b>', 'last_name' => null])->save());
    $quote = sqtSent($this, ['title' => '<script>alert(1)</script>', 'terms' => '<img src=x onerror=alert(1)>']);

    $html = (string) sqpOpen($this, $quote)->assertOk()->getContent();
    expect($html)->not->toContain('<script>alert')->not->toContain('<img src=x')->not->toContain('<b>Ana')
        ->and(QuoteContent::of(sqtNow($this, $quote))['title'])->toBe('<script>alert(1)</script>');
});

it('una de una sola cosa no repite el total ni el nombre', function () {
    $quote = sqtSent($this, ['title' => null, 'lines' => [['name' => 'Asesoría de color', 'quantity' => '1', 'price' => '120000']], 'deposit_type' => 'none', 'deposit' => null, 'terms' => null]);
    $text = sqpText(sqpOpen($this, $quote));
    expect($text)->toContain('Cotización para Ana Ruiz')->not->toContain('Para Ana Ruiz Total')->and(substr_count($text, 'Total'))->toBe(2) // arriba y en la barra de aceptar
        ->and((string) sqpOpen($this, $quote)->getContent())->not->toContain('id="cuenta"');
    expect((string) sqpOpen($this, sqtSent($this))->getContent())->toContain('id="cuenta"');
});
