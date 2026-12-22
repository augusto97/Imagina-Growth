<?php

use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Notices\Support\NoticeLogger;
use App\Domain\Payments\Models\PaymentLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__.'/PaidBookingFixtures.php';

/*
 * La página de una hora apartada (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.2 y §8.5): pagarla, soltarla, elegir otra
 * si el pago llegó tarde, y cancelar sabiendo si se devuelve. Es la misma dirección antes y después de pagar.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class]);
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
    [$this->site] = $this->connectedSite($this->ws);
    $this->mailer = FakeMessageDispatcher::install();
    paidSetup($this);
    bookingHours($this->ws, start: '09:00', end: '17:00');
    $this->ws->forceFill(['privacy_policy_url' => 'https://pinturasla14.co/datos'])->save();
    $this->at = CarbonImmutable::parse('2027-01-06 15:00', 'America/Bogota');
    $this->base = "/p/{$this->site->public_key}";
    $this->book = function (array $data = []): string {
        $res = $this->post("{$this->base}/reservar/soporte-por-horas", $data + ['start' => $this->at->utc()->toIso8601ZuluString(), 'name' => 'Ana Ruiz', 'phone' => '300 123 4567', 'email' => 'ana@example.com',
            't' => bookingStamp($this->ws)]);
        $res->assertStatus(303);

        return (string) $res->headers->get('Location');
    };
    $this->link = fn (): PaymentLink => bookingIn($this->ws, fn () => PaymentLink::query()->latest('created_at')->firstOrFail());
    $this->state = fn (string $url, string $query = '') => $this->getJson("{$url}/estado{$query}")->assertOk()->json('state');
});

it('aparta, muestra cómo pagar con el tiempo que queda y, al pagar, la misma dirección es la cita', function () {
    $url = ($this->book)();
    expect($url)->not->toContain('ok=');
    $page = $this->get($url)->assertOk()->assertSee('Tu hora está apartada')->assertSee('Paga $80.000 COP antes de 8:30 am para confirmarla.')->assertSee('Miércoles 6 de enero')
        ->assertSee('Pagar $80.000 COP')->assertSee('Se abre Mercado Pago')->assertSee('Ya no la quiero')->assertSee('data-until="2027-01-04T13:30:00Z"', false)
        ->assertSee(($this->link)()->url)
        // Antes de pagar se dice cuándo se devuelve y dónde está el aviso de datos.
        ->assertSee('Si cancelas con 24 horas o más de anticipación, te devolvemos el pago.')->assertSee('https://pinturasla14.co/datos');
    expect($page->headers->get('Cache-Control'))->toContain('no-store')->and($page->headers->get('X-Robots-Tag'))->toContain('noindex')->and($page->headers->get('Referrer-Policy'))->toBe('no-referrer');
    // Nadie se cree que pagó por escribirlo en la dirección.
    $this->get("{$url}?ok=pagada&collection_status=approved")->assertSee('Tu hora está apartada')->assertDontSee('¡Recibimos tu pago!');
    $state = $this->getJson("{$url}/estado")->assertOk()->assertExactJson(['state' => 'held', 'pay_until' => '2027-01-04T13:30:00Z']);
    expect($state->headers->get('Cache-Control'))->toContain('no-store');

    paidPay($this, ($this->link)());
    expect(($this->state)($url))->toBe('confirmed');
    $this->get("{$url}?ok=pagada")->assertOk()->assertSee('¡Recibimos tu pago! Tu cita quedó confirmada.')->assertSee('Pagaste $80.000 COP')->assertDontSee('Ya no la quiero');
    // Vuelve de Mercado Pago cuando la cita ya existe.
    $this->get("{$url}?payment_id=9001&status=approved")->assertSee('¡Recibimos tu pago!');
});

it('un PSE en proceso no ofrece pagar otra vez', function () {
    $url = ($this->book)();
    paidPayment($this, ($this->link)(), '9001', ['status' => 'pending']);
    $this->get("{$url}?payment_id=9001&status=pending")->assertSee('Si ya pagaste, no pagues otra vez');
    expect(($this->state)($url))->toBe('held')->and(($this->state)($url, '?volvio=1'))->toBe('processing');
    $this->get($url)->assertSee('Tu pago está en proceso')->assertDontSee('Pagar $80.000');
});

it('si el aviso no llega, al volver de la pasarela la página pregunta por el pago, sin insistir', function () {
    $url = ($this->book)();
    paidPayment($this, ($this->link)());
    $asked = fn () => count(array_filter($this->mp->calls, fn ($c) => $c['path'] === '/v1/payments/search'));
    expect(($this->state)($url))->toBe('held')->and($asked())->toBe(0)
        ->and(($this->state)($url, '?volvio=1'))->toBe('confirmed')->and(paidAppointments($this))->toHaveCount(1);

    $other = ($this->book)(['start' => $this->at->addHour()->utc()->toIso8601ZuluString(), 'phone' => '300 765 4321', 'email' => 'luis@example.com']);
    $before = $asked();
    ($this->state)($other, '?volvio=1');
    $once = $asked() - $before;
    ($this->state)($other, '?volvio=1');
    expect($once)->toBeGreaterThan(0)->and($asked() - $before)->toBe($once);
    // Con la pasarela caída responde igual.
    $this->travel(21)->seconds();
    $this->mp->down = true;
    expect(($this->state)($other, '?volvio=1'))->toBe('held');
});

it('«Ya no la quiero» suelta la hora; vencida, ofrece elegir otra', function () {
    $url = ($this->book)();
    $this->post("{$url}/soltar")->assertRedirect($url);
    $this->get($url)->assertSee('Liberamos la hora')->assertSee('Elegir otra hora')->assertDontSee('Pagar $80.000');
    expect(bookingIn($this->ws, fn () => BookingHold::query()->sole()->only(['status', 'end_reason'])))->toBe(['status' => 'released', 'end_reason' => 'client']);

    $again = ($this->book)();
    expect($again)->not->toBe($url);
    $this->travel(32)->minutes();
    $this->get($again)->assertSee('Se acabó el tiempo para pagar')->assertSee('espera un momento')->assertDontSee('Pagar $80.000');
    $this->travel(5)->minutes();
    $this->get($again)->assertSee('Se acabó el tiempo para pagar y liberamos la hora')->assertSee('/reservar/soporte-por-horas');
    // Un servicio que no se ofrece en la página no se enlaza.
    $this->service->forceFill(['access' => 'restricted', 'access_rule' => ['tags' => ['Plan de soporte'], 'segments' => []]])->save();
    $this->get($again)->assertDontSee('Elegir otra hora');
});

it('pagó tarde y la hora se ocupó: elige otra sin volver a pagar y tocar dos veces deja una cita', function () {
    $url = ($this->book)();
    $this->travel(40)->minutes();
    paidMinute($this);
    $luis = bookingContact($this->ws, ['first_name' => 'Luis', 'email' => 'luis@example.com', 'phone' => '+573007654321']);
    bookingIn($this->ws, fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $luis->id, 'service_id' => $this->service->id, 'starts_at' => $this->at->utc(),
        'ends_at' => $this->at->utc()->addHour(), 'status' => 'booked', 'channel' => 'manual', 'manage_token' => str_repeat('a', 40)]));
    paidPay($this, ($this->link)());

    $this->get($url)->assertOk()->assertSee('Recibimos tu pago, pero la hora se ocupó')->assertSee('Elige otra sin volver a pagar.')->assertSee('data-slot', false)->assertDontSee('Pagar $80.000');
    $new = $this->at->addHours(1)->utc()->toIso8601ZuluString();
    $this->get("{$url}?hora={$new}")->assertSee('Agendar a esta hora')->assertSee('4:00 pm');
    $this->post("{$url}/hora", ['start' => $this->at->utc()->toIso8601ZuluString()])->assertStatus(409)->assertSee('Ese horario ya no está disponible');
    $this->post("{$url}/hora", ['start' => 'mañana'])->assertStatus(409)->assertSee('Elige un horario.');
    $this->post("{$url}/hora", ['start' => $new])->assertRedirect("{$url}?ok=pagada");
    $this->post("{$url}/hora", ['start' => $this->at->addHours(2)->utc()->toIso8601ZuluString()])->assertRedirect($url);

    $mine = array_values(array_filter(paidAppointments($this), fn ($a) => $a->payment_status === 'paid'));
    expect($mine)->toHaveCount(1)->and($mine[0]->starts_at->toIso8601ZuluString())->toBe($new)->and($this->mp->created())->toBe(1);
});

it('antes de cancelar dice si se devuelve; si el plazo se acabó mientras lo miraba, vuelve a preguntar', function () {
    $url = ($this->book)();
    paidPay($this, ($this->link)());
    $this->get($url)->assertSee('Si la cancelas ahora, te devolvemos $80.000 COP.')->assertSee('name="devuelve" value="1"', false);

    $this->travelTo($this->at->subHours(23));
    $this->post("{$url}/cancelar", ['devuelve' => '1'])->assertStatus(409)->assertSee('Ya pasó el plazo para la devolución')->assertSee('Si la cancelas ahora, el pago no se devuelve.');
    expect(paidAppointments($this)[0]->status)->toBe('confirmed');
    $this->post("{$url}/cancelar")->assertRedirect("{$url}?ok=cancelada");
    $this->get("{$url}?ok=cancelada")->assertSee('Tu cita quedó cancelada.')->assertSee('Como faltaban menos de 24 horas, el pago no se devuelve.');
    expect(paidAppointments($this)[0]->payment_status)->toBe('paid');
});

it('si la mueve después de pagar, sigue confirmada y se le dice que quedó en la hora nueva', function () {
    $url = ($this->book)();
    paidPay($this, ($this->link)());
    $this->get($url)->assertSee('Confirmada')->assertSee('Pagaste $80.000')->assertDontSee('>Confirmo<', false);
    $new = $this->at->addDay()->utc()->toIso8601ZuluString();
    $this->post("{$url}/reprogramar", ['start' => $new])->assertRedirect("{$url}?ok=reprogramada");
    $a = paidAppointments($this)[0];
    expect($a->status)->toBe('confirmed')->and($a->starts_at->toIso8601ZuluString())->toBe($new);
    $this->get("{$url}?ok=reprogramada")->assertSee('Tu cita quedó en el nuevo horario.')->assertSee('Confirmada');
});

it('cancelar a tiempo deja la devolución pendiente y se le dice', function () {
    $url = ($this->book)();
    paidPay($this, ($this->link)());
    $this->post("{$url}/cancelar", ['devuelve' => '1'])->assertRedirect();
    $this->get("{$url}?ok=cancelada")->assertSee('Te devolvemos $80.000');
    expect(paidAppointments($this)[0]->payment_status)->toBe('refund_due');
});

it('la confirmación solo nombra los canales de los datos que escribió: no dice que ese correo ya es cliente', function () {
    // Ana ya es clienta y tiene WhatsApp. Alguien agenda escribiendo solo su correo.
    bookingService($this->ws);
    $sent = fn (string $url) => bookingIn($this->ws, function () use ($url) {
        $a = Appointment::query()->where('manage_token_hash', hash('sha256', substr(strtok($url, '?'), -40)))->sole();
        foreach (['confirmation', 'rescheduled'] as $event) {
            NoticeLogger::record($this->ws->id, 'appointment', $a->id, 'customer', $event, 'whatsapp', 'sent', null, null, null);
        }
    });
    $book = fn (string $path, array $data, int $hour) => (string) $this->post("{$this->base}/reservar{$path}", $data + ['start' => $this->at->setTime($hour, 0)->utc()->toIso8601ZuluString(), 'name' => 'Ana', 't' => bookingStamp($this->ws)])
        ->assertStatus(303)->headers->get('Location');

    $book('/valoracion', ['email' => 'ana@example.com', 'phone' => '300 123 4567'], 9);
    $ana = bookingIn($this->ws, fn () => Contact::query()->sole());
    $url = $book('/valoracion', ['email' => 'ana@example.com', 'phone' => ''], 10);
    $sent($url);
    expect(bookingIn($this->ws, fn () => Contact::query()->count()))->toBe(1);
    $this->get($url)->assertOk()->assertSee('¡Listo! Tu cita quedó agendada.')->assertSee('Guarda este enlace')->assertDontSee('por WhatsApp.');
    $this->get(strtok($url, '?').'?ok=reprogramada')->assertDontSee('por WhatsApp.');
    // Sin el registro (se venció) tampoco se nombra.
    Cache::flush();
    $this->get($url)->assertDontSee('por WhatsApp.');

    // Si escribió su teléfono, sí.
    $typed = $book('/valoracion', ['email' => '', 'phone' => '300 123 4567'], 12);
    $sent($typed);
    $this->get($typed)->assertSee('Te enviamos los detalles por WhatsApp.');
    // Con su enlace personal sabemos quién es.
    [, $token] = bookingAccessLink($this->ws, $ana);
    $mine = $book("/mi/{$token}/valoracion", [], 14);
    $sent($mine);
    $this->get($mine)->assertSee('Te enviamos los detalles por WhatsApp.');
});

it('el token de otro negocio no abre nada y las acciones de una hora apartada no tocan una cita', function () {
    $url = ($this->book)();
    [$other] = $this->connectedSite($this->workspaceFor($this->userWith2fa()));
    $token = substr($url, -40);
    foreach (['', '/estado'] as $path) {
        $this->get("/p/{$other->public_key}/cita/{$token}{$path}")->assertNotFound();
    }
    $this->post("/p/{$other->public_key}/cita/{$token}/soltar")->assertNotFound();
    // Lo de las citas no sirve con una hora apartada.
    $this->post("{$url}/cancelar")->assertNotFound();
    $this->get("{$url}/calendario.ics")->assertNotFound();

    paidPay($this, ($this->link)());
    $this->post("{$url}/soltar")->assertRedirect($url);
    expect(paidAppointments($this)[0]->status)->toBe('confirmed');
});
