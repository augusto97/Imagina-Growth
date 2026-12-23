<?php

use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Net\FormStamp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Bookings/BookingFixtures.php';

/*
 * 0.67.0, auditoría B7: la página pública de reservas pide señales de persona (campo trampa y sello de tiempo firmado) y
 * tiene topes: citas por venir de una misma persona y citas nuevas de una misma red al día. Un robot ya no llena la
 * agenda ni manda confirmaciones por WhatsApp a números ajenos.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $this->ws = $this->workspaceFor($this->userWith2fa());
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    [$this->site] = $this->connectedSite($this->ws);
    $this->messages = FakeMessageDispatcher::install();
    bookingFakeLeads();
    bookingService($this->ws);
    bookingHours($this->ws);
    $this->url = '/p/'.$this->site->public_key.'/reservar/valoracion';
    $this->book = fn (string $day, array $form = [], array $server = []) => $this->call('POST', $this->url, $form + [
        'start' => $day.'T14:00:00Z', 'name' => 'Ana Ruiz', 'phone' => '300 123 4567', 't' => bookingStamp($this->ws),
    ], [], [], $server + ['REMOTE_ADDR' => '181.50.1.1']);
    $this->count = fn () => bookingIn($this->ws, fn () => Appointment::query()->count());
});

it('el campo trampa vuelve al calendario y un envío instantáneo pide revisar los datos (0.84.0), sin reservar ni avisar', function () {
    ($this->book)('2026-12-01', ['website' => 'https://spam.example'])->assertStatus(303)->assertRedirect('http://localhost'.$this->url);
    ($this->book)('2026-12-01', ['t' => FormStamp::issue('booking|'.$this->ws->id)])->assertStatus(422)->assertSee('Tus datos llegaron demasiado rápido');

    expect(($this->count)())->toBe(0)->and($this->messages->dispatched)->toBe([]);
});

it('sin sello o con el de otro negocio vuelve a pedir los datos', function () {
    ($this->book)('2026-12-01', ['t' => null])->assertStatus(422)->assertSee('La página estuvo abierta mucho tiempo');
    ($this->book)('2026-12-01', ['t' => FormStamp::issue('booking|otro', now()->getTimestamp() - 10)])->assertStatus(422);
    // Con más de seis horas abierta, también.
    ($this->book)('2026-12-01', ['t' => FormStamp::issue('booking|'.$this->ws->id, now()->getTimestamp() - 7 * 3600)])->assertStatus(422);

    expect(($this->count)())->toBe(0);
});

it('un mismo WhatsApp no aparta más citas por venir que el tope', function () {
    config(['igr-public.forms.bookings_per_destination' => 2]);
    ($this->book)('2026-12-01')->assertStatus(303);
    ($this->book)('2026-12-02', [], ['REMOTE_ADDR' => '181.50.2.2'])->assertStatus(303);
    ($this->book)('2026-12-03', [], ['REMOTE_ADDR' => '181.50.3.3'])->assertStatus(422)
        // 0.79.0: el mismo texto neutro que cualquier rechazo; decir cuántas citas tiene ese número lo delataba.
        ->assertSee('No pudimos agendar con esos datos')->assertDontSee('2 citas');

    // Otra persona sí puede.
    ($this->book)('2026-12-03', ['phone' => '310 555 0000', 'name' => 'Luis Gómez', 'email' => 'luis@example.com'], ['REMOTE_ADDR' => '181.50.3.3'])->assertStatus(303);
    expect(($this->count)())->toBe(3);
});

it('una misma red no aparta más citas al día que el tope; otra red sí', function () {
    config(['igr-public.forms.bookings_per_network_per_day' => 2]);
    ($this->book)('2026-12-01', ['phone' => '300 000 0001'])->assertStatus(303);
    ($this->book)('2026-12-02', ['phone' => '300 000 0002'])->assertStatus(303);
    ($this->book)('2026-12-03', ['phone' => '300 000 0003'])->assertStatus(429)->assertHeader('Retry-After')->assertSee('Escríbenos directamente');
    ($this->book)('2026-12-03', ['phone' => '300 000 0003'], ['REMOTE_ADDR' => '2800:e2:1:2::7'])->assertStatus(303);

    expect(($this->count)())->toBe(3);
});
