<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Lo que el equipo agenda desde el panel (0.78.0): la anticipación mínima y el tope del día avisan pero no impiden, y
 * «Otra hora» agenda fuera del horario de atención mientras no choque. El cliente sigue con todas las reglas.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 09:30', 'America/Bogota')); // lunes
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $this->fake = FakeMessageDispatcher::install();
    bookingFakeLeads();
    $this->service = bookingService($this->ws, ['min_notice_hours' => 24, 'max_per_day' => 1, 'slot_interval_min' => 60]);
    bookingHours($this->ws);
    $this->contact = bookingContact($this->ws);
    $this->api = "/api/w/{$this->ws->publicId()}/bookings";
    $this->book = fn (string $start, array $extra = []) => $this->actingAs($this->owner)->postJson("{$this->api}/appointments", $extra + [
        'contact_id' => $this->contact->publicId(), 'service_id' => $this->service->publicId(), 'start' => $start,
    ]);
});

it('el equipo agenda una urgencia: los horarios que un cliente no puede tomar salen con el motivo', function () {
    $slots = fn (string $date) => collect($this->actingAs($this->owner)->getJson("{$this->api}/slots?service={$this->service->publicId()}&date={$date}&days=1")->assertOk()->json('data'))
        ->mapWithKeys(fn (array $s) => [CarbonImmutable::parse($s['start'])->setTimezone('America/Bogota')->format('H:i') => $s['skips']])->all();

    // Hoy, con 24 h de anticipación para los clientes: el equipo ve lo que queda de la mañana. Las 9:00 ya pasaron.
    expect($slots('2026-11-30'))->toBe(['10:00' => ['notice'], '11:00' => ['notice']]);
    ($this->book)('2026-11-30T15:00:00Z')->assertCreated();
    // Con una cita ya se llenó el día (el tope es 1): también lo dice.
    expect($slots('2026-11-30'))->toBe(['11:00' => ['notice', 'day_full']])
        ->and($slots('2026-12-02'))->toBe(['09:00' => [], '10:00' => [], '11:00' => []]);
    ($this->book)('2026-11-30T16:00:00Z')->assertCreated();
    // La misma hora dos veces, no.
    ($this->book)('2026-11-30T16:00:00Z')->assertStatus(422)->assertJsonValidationErrors('start');

    // El cliente (la página, el chat y el agente usan el mismo buscador sin `forTeam`) sigue con sus reglas.
    $public = bookingIn($this->ws, fn () => app(SlotFinder::class)->slots($this->ws, $this->service, CarbonImmutable::parse('2026-11-30'), 1));
    expect($public)->toBe([]);
});

it('«Otra hora» agenda fuera del horario de atención si no choca con nada', function () {
    // Un domingo a las 3:20 p. m.: sin decirlo, no es un horario.
    ($this->book)('2026-12-06T20:20:00Z')->assertStatus(422);
    ($this->book)('2026-12-06T20:20:00Z', ['other_time' => true])->assertCreated()->assertJsonPath('starts_at', '2026-12-06T20:20:00Z');
    // A medias de esa cita, o en una hora que ya pasó, no.
    expect(($this->book)('2026-12-06T21:00:00Z', ['other_time' => true])->assertStatus(422)->json('errors.start.0'))->toContain('ya hay otra cita');
    expect(($this->book)('2026-11-30T13:00:00Z', ['other_time' => true])->assertStatus(422)->json('errors.start.0'))->toContain('ya pasó');
    // Justo después sí.
    ($this->book)('2026-12-06T21:20:00Z', ['other_time' => true])->assertCreated();
});

it('con varias personas, «Otra hora» toma a quien esté libre', function () {
    $laura = bookingStaff($this->ws);
    $this->travel(1)->minutes();
    $carlos = bookingStaff($this->ws, ['name' => 'Carlos']);
    $first = ($this->book)('2026-12-06T20:00:00Z', ['other_time' => true])->assertCreated()->json('staff_id');
    $second = ($this->book)('2026-12-06T20:00:00Z', ['other_time' => true])->assertCreated()->json('staff_id');
    expect([$first, $second])->toBe([$laura->publicId(), $carlos->publicId()]);
    ($this->book)('2026-12-06T20:00:00Z', ['other_time' => true])->assertStatus(422);
});

it('mover una cita desde el panel sigue las mismas reglas del equipo', function () {
    $id = ($this->book)('2026-12-02T15:00:00Z')->assertCreated()->json('id');
    $move = fn (array $data) => $this->actingAs($this->owner)->postJson("{$this->api}/appointments/{$id}/reschedule", $data);

    // Su propia hora no cuenta como ocupada al buscarle otra.
    $free = collect($this->actingAs($this->owner)->getJson("{$this->api}/slots?service={$this->service->publicId()}&date=2026-12-02&days=1&moving={$id}")->assertOk()->json('data'))->pluck('start')->all();
    expect($free)->toBe(['2026-12-02T14:00:00Z', '2026-12-02T15:00:00Z', '2026-12-02T16:00:00Z']);

    $move(['start' => '2026-11-30T16:00:00Z'])->assertOk()->assertJsonPath('status', 'rescheduled');   // hoy mismo, con menos de 24 h
    $move(['start' => '2026-12-05T23:00:00Z'])->assertStatus(422);                                      // sábado: no es un horario
    $move(['start' => '2026-12-05T23:00:00Z', 'other_time' => true])->assertOk()->assertJsonPath('starts_at', '2026-12-05T23:00:00Z');
    expect(bookingIn($this->ws, fn () => Appointment::query()->count()))->toBe(1);
});
