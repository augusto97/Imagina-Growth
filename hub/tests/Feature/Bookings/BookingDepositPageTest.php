<?php

use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Bookings\Holds\AgendaLock;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Sites\Models\Site;

require_once __DIR__.'/BalanceFixtures.php';

/*
 * Lo que ve quien agenda con un anticipo (0.82.0, docs/diseno/anticipos-citas.md §3): siempre las dos cifras, y en la página de
 * su cita paga lo que falta. El servicio vale $80.000 y se reserva con $24.000: faltan $56.000. Uno que cobra todo dice lo mismo
 * de siempre.
 */

/** Abre la página de reservas y agenda como lo haría la persona. */
function depositPage($test): void
{
    $test->site = bookingIn($test->ws, fn () => Site::query()->sole());
    $test->base = "/p/{$test->site->public_key}";
    $test->url = function () use ($test): string {
        $res = $test->post("{$test->base}/reservar/soporte-por-horas", ['start' => $test->at->utc()->toIso8601ZuluString(), 'name' => 'Ana Ruiz', 'phone' => '300 123 4567', 'email' => 'ana@example.com',
            't' => bookingStamp($test->ws)]);
        $res->assertStatus(303);

        return (string) $res->headers->get('Location');
    };
    $test->link = fn (): PaymentLink => bookingIn($test->ws, fn () => PaymentLink::query()->orderByDesc('id')->firstOrFail());
    /** La dirección de una cita reservada con su anticipo. */
    $test->booked = function () use ($test): string {
        $url = ($test->url)();
        paidPay($test, ($test->link)());

        return $url;
    };
    $test->cita = fn (): Appointment => paidAppointments($test)[0];
    $test->state = fn (string $url, string $query = '') => $test->getJson("{$url}/estado{$query}")->assertOk()->json();
}

it('antes de pagar ve las dos cifras: la tarjeta, lo que paga hoy y lo que queda', function () {
    balanceSetup($this);
    bookingService($this->ws, ['name' => 'Valoración', 'slug' => 'valoracion-2']);
    depositPage($this);
    $this->get("{$this->base}/reservar")->assertOk()->assertSee('$80.000 COP · reservas con $24.000 COP');
    $start = $this->at->utc()->toIso8601ZuluString();
    $this->get("{$this->base}/reservar/soporte-por-horas?dia=2027-01-06&hora={$start}")->assertOk()->assertSee('$80.000 COP · reservas con $24.000 COP')
        ->assertSee('Continuar al pago')->assertSee('Hoy pagas $24.000 COP. Quedan $56.000 COP para el día de la cita.');

    $url = ($this->url)();
    $this->get($url)->assertOk()->assertSee('Paga $24.000 COP antes de 8:30 am para confirmarla. Quedan $56.000 COP para el día de la cita.')->assertSee('Pagar $24.000 COP');
    paidPay($this, ($this->link)());
    $this->get("{$url}?ok=pagada")->assertSee('¡Recibimos tu pago! Tu cita quedó confirmada.')->assertSee('Pagaste $24.000 COP de $80.000 COP')->assertSee('Quedan $56.000 COP por pagar')
        ->assertSee('Pagar lo que falta')->assertSee('Puedes pagarlo ahora o el día de la cita.');
});

it('un servicio que cobra todo muestra exactamente lo de siempre', function () {
    balanceSetup($this, ['deposit_type' => 'full', 'deposit_value' => null]);
    bookingService($this->ws, ['name' => 'Valoración', 'slug' => 'valoracion-2']);
    depositPage($this);
    $this->get("{$this->base}/reservar")->assertSee('$80.000 COP')->assertDontSee('reservas con');
    $start = $this->at->utc()->toIso8601ZuluString();
    $form = $this->get("{$this->base}/reservar/soporte-por-horas?dia=2027-01-06&hora={$start}")->assertDontSee('Hoy pagas')->assertDontSee('Quedan');
    expect(preg_replace('/\s+/', ' ', $form->getContent()))->toContain('<span>Te apartamos la hora 30 minutos mientras pagas. Si cancelas con 24 horas o más de anticipación, te devolvemos el pago.</span>');

    $url = ($this->url)();
    $this->get($url)->assertSee('<p>Paga $80.000 COP antes de 8:30 am para confirmarla.</p>', false)->assertDontSee('Quedan');
    $this->getJson("{$url}/estado")->assertExactJson(['state' => 'held', 'pay_until' => '2027-01-04T13:30:00Z']);
    paidPay($this, ($this->link)());
    $this->get("{$url}?ok=pagada")->assertSee('<span class="badge ok">Pagaste $80.000 COP</span>', false)->assertDontSee('por pagar')->assertDontSee('Pagar lo que falta')->assertDontSee('estado?volvio=1');
    $this->getJson("{$url}/estado")->assertExactJson(['state' => 'confirmed', 'pay_until' => null]);
    // Aunque alguien escriba la dirección, no crea ningún cobro.
    $this->post("{$url}/saldo")->assertStatus(409)->assertSee('Esta cita no tiene nada por pagar.');
    expect($this->mp->created())->toBe(1)
        ->and(bookingIn($this->ws, fn () => ChatSlots::details($this->ws, $this->service, ($this->cita)())))->not->toContain('Quedan');
});

it('«Pagar lo que falta» lleva a la pasarela; tocarlo dos veces lleva al mismo enlace', function () {
    balanceSetup($this);
    depositPage($this);
    $url = ($this->booked)();
    $first = $this->post("{$url}/saldo")->assertStatus(303);
    $link = ($this->link)();
    expect([$link->kind, $link->amount, $link->balance_for])->toBe(['balance', '56000.00', ($this->cita)()->id])
        ->and($first->headers->get('Location'))->toBe($link->url)
        ->and($this->post("{$url}/saldo")->assertStatus(303)->headers->get('Location'))->toBe($link->url)
        ->and($this->mp->created())->toBe(2) // el del anticipo y este
        ->and($first->headers->get('Cache-Control'))->toContain('no-store');
});

it('al volver de pagar lo que falta, la página lo muestra aunque el aviso no haya llegado', function () {
    balanceSetup($this);
    depositPage($this);
    $url = ($this->booked)();
    // Volver del anticipo no es volver de pagar el saldo.
    $this->get("{$url}?payment_id=9001&status=approved")->assertSee('¡Recibimos tu pago! Tu cita quedó confirmada.')->assertDontSee('Si ya pagaste, no pagues otra vez');

    $this->post("{$url}/saldo")->assertStatus(303);
    expect(($this->state)($url))->toBe(['state' => 'confirmed', 'pay_until' => null, 'balance' => 'due']);
    paidPayment($this, ($this->link)(), '9002');
    $asked = fn () => count(array_filter($this->mp->calls, fn ($c) => $c['path'] === '/v1/payments/search'));
    $before = $asked();
    $this->get("{$url}?payment_id=9002&status=approved")->assertSee('Si ya pagaste, no pagues otra vez')->assertSee('estado?volvio=1');
    expect($asked())->toBe($before)->and(($this->state)($url, '?volvio=1')['balance'])->toBe('paid')->and(balanceOf(($this->cita)()))->toBe(balanceIs('0.00', '56000.00'));
    $this->get("{$url}?payment_id=9002&status=approved")->assertSee('¡Recibimos tu pago de $56.000 COP!')->assertSee('Ya no debes nada de esta cita.')->assertSee('Pagaste $80.000 COP')
        ->assertDontSee('de $80.000 COP')->assertDontSee('Pagar lo que falta');
    // El aviso que llega después no cambia nada.
    paidNotify($this, '9002')->assertOk();
    expect(balanceOf(($this->cita)()))->toBe(balanceIs('0.00', '56000.00'));
});

it('al volver, le pregunta a la pasarela sin insistir y responde aunque esté caída', function () {
    balanceSetup($this);
    depositPage($this);
    $url = ($this->booked)();
    $this->post("{$url}/saldo")->assertStatus(303);
    $asked = fn () => count(array_filter($this->mp->calls, fn ($c) => $c['path'] === '/v1/payments/search'));
    $before = $asked();
    ($this->state)($url, '?volvio=1');
    $once = $asked() - $before;
    ($this->state)($url, '?volvio=1');
    expect($once)->toBeGreaterThan(0)->and($asked() - $before)->toBe($once);
    $this->travel(21)->seconds();
    $this->mp->down = true;
    expect(($this->state)($url, '?volvio=1')['balance'])->toBe('due');
});

it('con un pago en proceso no ofrece pagar otra vez', function () {
    balanceSetup($this);
    depositPage($this);
    $url = ($this->booked)();
    $this->post("{$url}/saldo")->assertStatus(303);
    paidPayment($this, ($this->link)(), '9002', ['status' => 'pending']);
    expect(($this->state)($url, '?volvio=1')['balance'])->toBe('processing');
    $this->get($url)->assertSee('Quedan $56.000 COP por pagar')->assertSee('Tu pago está en proceso: no pagues otra vez.')->assertDontSee('Pagar lo que falta');
    $this->post("{$url}/saldo")->assertStatus(409)->assertSee('Ya hay un pago en proceso. No pagues otra vez');
});

it('dice claro por qué no se puede pagar ahora', function () {
    balanceSetup($this);
    depositPage($this);
    $url = ($this->booked)();

    $this->mp->down = true;
    $this->post("{$url}/saldo")->assertStatus(503)->assertSee('No pudimos abrir el pago. Inténtalo de nuevo en unos minutos o escríbenos.')->assertSee('Pagar lo que falta');
    $this->mp->down = false;

    // Alguien está cambiando esa cita en este momento.
    bookingIn($this->ws, fn () => AgendaLock::hold(($this->cita)()->id, fn () => $this->post("{$url}/saldo")
        ->assertStatus(409)->assertSee('Estamos guardando otro cambio de tu cita.')));

    // Pagó en el negocio: ya no debe nada.
    balanceCash($this, ($this->cita)(), '56000');
    $this->post("{$url}/saldo")->assertStatus(409)->assertSee('Esta cita no tiene nada por pagar.')->assertSee('Pagaste $80.000 COP')->assertDontSee('Pagar lo que falta');
});

it('después de la cita se puede pagar hasta 30 días; luego dice que le escriba al negocio', function () {
    balanceSetup($this);
    depositPage($this);
    $url = ($this->booked)();
    $this->travelTo($this->at->addDays(3));
    $this->get($url)->assertSee('Pagar lo que falta')->assertDontSee('Puedes pagarlo ahora o el día de la cita.');
    $this->post("{$url}/saldo")->assertStatus(303);
    $this->travelTo($this->at->addDays(32));
    $this->get($url)->assertSee('Quedan $56.000 COP por pagar')->assertSee('Para pagarlo, escríbele al negocio.')->assertDontSee('Pagar lo que falta');
    $this->post("{$url}/saldo")->assertStatus(409)->assertSee('Ya pasó el tiempo para pagarlo desde aquí. Escríbele al negocio.');
});

it('no crea enlaces sin parar: después de varios intentos seguidos pide esperar', function () {
    balanceSetup($this);
    depositPage($this);
    $url = ($this->booked)();
    foreach (range(1, 6) as $i) {
        $this->post("{$url}/saldo")->assertStatus(303);
    }
    $this->post("{$url}/saldo")->assertStatus(429)->assertSee('Espera un minuto y vuelve a tocar');
    expect($this->mp->created())->toBe(2);
});

it('una hora apartada, un token inventado o el de otro negocio no abren el pago del saldo', function () {
    balanceSetup($this);
    depositPage($this);
    $url = ($this->url)();
    $this->post("{$url}/saldo")->assertNotFound();
    expect(bookingIn($this->ws, fn () => BookingHold::query()->sole()->status))->toBe('held');
    $this->post("{$this->base}/cita/".str_repeat('a', 40).'/saldo')->assertNotFound();

    paidPay($this, ($this->link)());
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    [$theirs] = $this->connectedSite($other);
    $this->post(str_replace($this->site->public_key, $theirs->public_key, $url).'/saldo')->assertNotFound();
    expect($this->mp->created())->toBe(1);
});

it('al cancelar se le dice lo que se le devuelve: lo pagado de verdad, con lo que ya pagó del saldo', function () {
    balanceSetup($this);
    depositPage($this);
    $url = ($this->booked)();
    $this->get($url)->assertSee('Si la cancelas ahora, te devolvemos $24.000 COP.');
    balanceCash($this, ($this->cita)(), '20000');
    $this->get($url)->assertSee('Pagaste $44.000 COP de $80.000 COP')->assertSee('Quedan $36.000 COP por pagar')->assertSee('Si la cancelas ahora, te devolvemos $44.000 COP.');
    $this->post("{$url}/cancelar", ['devuelve' => '1'])->assertRedirect("{$url}?ok=cancelada");
    $this->get("{$url}?ok=cancelada")->assertSee('Te devolvemos $44.000')->assertDontSee('por pagar')->assertDontSee('Pagar lo que falta');
    $this->post("{$url}/saldo")->assertStatus(409)->assertSee('Esta cita no tiene nada por pagar.');
});
