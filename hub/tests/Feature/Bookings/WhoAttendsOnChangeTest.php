<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Con quién queda la cita cuando el cliente la cambia de hora (0.84.0): la lista arranca con quien ya lo atiende, y si va a ser
 * otra persona se lo dice antes de confirmar. Antes arrancaba en «Con quien esté disponible» y la confirmación seguía
 * diciendo «Con Laura Gómez» aunque quedara con otra persona.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $this->ws = $this->workspaceFor($this->userWith2fa());
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    [$site] = $this->connectedSite($this->ws);
    FakeMessageDispatcher::install();
    bookingFakeLeads();
    $this->service = bookingService($this->ws);
    bookingHours($this->ws);
    $this->contact = bookingContact($this->ws, ['phone' => null]);
    $this->laura = bookingStaff($this->ws);
    $this->carlos = bookingStaff($this->ws, ['name' => 'Carlos Pérez']);
    $this->mine = whoAppointment($this, '2026-12-02T15:00:00Z', $this->laura);
    // El jueves a las 10 Laura ya tiene a otra persona: solo puede Carlos.
    whoAppointment($this, '2026-12-03T15:00:00Z', $this->laura);
    $this->page = '/p/'.$site->public_key.'/cita/';
    $this->change = $this->page.$this->mine->manage_token;
});

function whoAppointment($test, string $start, BookingStaff $staff): Appointment
{
    $at = CarbonImmutable::parse($start);

    return bookingIn($test->ws, fn () => Appointment::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'service_id' => $test->service->id, 'staff_id' => $staff->id,
        'starts_at' => $at, 'ends_at' => $at->addMinutes(60), 'status' => 'confirmed', 'channel' => 'page', 'manage_token' => Str::random(40),
    ]));
}

it('arranca con quien ya lo atiende: solo ofrece sus horas', function () {
    $this->get($this->change.'?reprogramar=1&dia=2026-12-03')->assertOk()
        ->assertSee('<option value="'.$this->laura->publicId().'" selected', false)
        ->assertSee('hora=2026-12-03T14%3A00%3A00Z', false)->assertDontSee('hora=2026-12-03T15%3A00%3A00Z', false);
});

it('si elige «Con quien esté disponible» ve todas las horas, y antes de confirmar le dice quién lo va a atender', function () {
    $day = $this->get($this->change.'?reprogramar=1&persona=cualquiera&dia=2026-12-03')->assertOk()->assertSee('hora=2026-12-03T15%3A00%3A00Z', false)->getContent();
    // Lo que eligió sigue al tocar un día o una hora.
    expect($day)->toMatch('/reprogramar=1&(amp;)?persona=cualquiera&(amp;)?mes=2026-12&(amp;)?dia=2026-12-03&(amp;)?hora=2026-12-03T15%3A00%3A00Z/')
        ->toContain('<option value="cualquiera" selected');

    $this->get($this->change.'?reprogramar=1&persona=cualquiera&hora=2026-12-03T15:00:00Z')->assertOk()
        ->assertSee('Te atiende Carlos Pérez. Tu cita de ahora es con Laura Gómez.')
        ->assertDontSee('<span>Con Laura Gómez</span>', false)
        ->assertSee('name="persona" value="'.$this->carlos->publicId().'"', false);
    $this->post($this->change.'/reprogramar', ['start' => '2026-12-03T15:00:00Z', 'persona' => $this->carlos->publicId()])->assertStatus(303);
    expect(bookingIn($this->ws, fn () => $this->mine->refresh()->staff_id))->toBe($this->carlos->id);
});

it('si sigue con la misma persona, no se lo repite', function (string $persona) {
    $this->get($this->change.'?reprogramar=1&hora=2026-12-04T15:00:00Z'.$persona)->assertOk()
        ->assertSee('Cambiar a este horario')->assertSee('<span>Con Laura Gómez</span>', false)->assertDontSee('Te atiende')
        ->assertSee('name="persona" value="'.$this->laura->publicId().'"', false);
})->with(['sin tocar la lista' => '', 'con quien esté disponible' => '&persona=cualquiera']);

it('si a esa persona le tomaron la hora mientras tanto, no se la pasa a otra sin decirle', function () {
    whoAppointment($this, '2026-12-04T15:00:00Z', $this->laura);
    $this->post($this->change.'/reprogramar', ['start' => '2026-12-04T15:00:00Z', 'persona' => $this->laura->publicId()])->assertStatus(409)
        ->assertSee('Ese horario ya no está disponible. Elige otro.')->assertSee('<option value="'.$this->laura->publicId().'" selected', false);
    expect(bookingIn($this->ws, fn () => [$this->mine->refresh()->staff_id, $this->mine->starts_at->toIso8601ZuluString()]))->toBe([$this->laura->id, '2026-12-02T15:00:00Z']);
});

it('si quien lo atendía ya no está, le dice quién lo va a atender', function () {
    bookingIn($this->ws, fn () => $this->laura->forceFill(['active' => false])->save());
    $this->get($this->change.'?reprogramar=1&hora=2026-12-04T15:00:00Z')->assertOk()->assertSee('Te atiende Carlos Pérez. Tu cita de ahora es con Laura Gómez.')
        ->assertSee('name="persona" value="'.$this->carlos->publicId().'"', false);
});

it('si esa persona no tiene horas libres, le ofrece ver las de los demás', function () {
    bookingHours($this->ws, $this->laura->id, [1], '09:00', '10:00');
    // Laura solo atiende los lunes a las 9 y ya no le queda ninguno.
    foreach (['2026-12-07', '2026-12-14', '2026-12-21', '2026-12-28'] as $monday) {
        whoAppointment($this, $monday.'T14:00:00Z', $this->laura);
    }
    $this->get($this->change.'?reprogramar=1&mes=2026-12')->assertOk()->assertSee('No hay horarios libres este mes.')
        ->assertSee('Ver las horas de los demás')->assertSee('persona=cualquiera&amp;mes=2026-12', false);
});

it('un pago que se quedó sin hora también dice quién lo va a atender', function () {
    $hold = bookingHold($this->ws, $this->contact, $this->service, ['status' => 'unplaced', 'staff_id' => $this->laura->id, 'starts_at' => '2026-12-02T16:00:00Z']);
    $page = $this->page.$hold->manage_token;

    $this->get($page.'?dia=2026-12-03')->assertOk()->assertSee('<option value="'.$this->laura->publicId().'" selected', false)->assertDontSee('hora=2026-12-03T15%3A00%3A00Z', false);
    $this->get($page.'?persona=cualquiera&hora=2026-12-03T15:00:00Z')->assertOk()
        ->assertSee('Te atiende Carlos Pérez. Habías elegido una hora con Laura Gómez.')->assertSee('name="persona" value="'.$this->carlos->publicId().'"', false);
});
