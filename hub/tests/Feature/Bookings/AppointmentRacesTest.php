<?php

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/PackageFixtures.php';

/*
 * Dos cosas a la vez sobre la misma cita (0.84.0, auditoría K7 y K8): moverla mientras se cancela no la revive, y enviar dos veces el
 * mismo formulario no la duplica.
 */

/** La misma cita, como la leyó otra petición antes de que cambiara. */
function raceCopy($test): Appointment
{
    return bookingIn($test->ws, fn () => Appointment::query()->firstOrFail());
}

function raceMove($test, Appointment $a, string $at, string $by = 'contact'): Appointment
{
    return bookingIn($test->ws, fn () => app(ChangeAppointment::class)->reschedule($test->ws, $a, CarbonImmutable::parse($at, 'America/Bogota'), $by));
}

it('mover una cita que se canceló en ese momento no la revive ni avisa a nadie', function () {
    packageSetup($this);
    $package = packageManual($this);
    packageBook($this);
    $stale = raceCopy($this);
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, raceCopy($this), 'contact'));
    $this->mailer->dispatched = [];

    expect(fn () => raceMove($this, $stale, '2027-01-07 10:00'))->toThrow(InvalidArgumentException::class, 'Esta cita ya no se puede cambiar.')
        ->and(raceCopy($this)->status)->toBe('cancelled')
        ->and($this->mailer->dispatched)->toBe([])
        ->and(packageOf($package))->toBe(['active', 10]);
});

it('tampoco se le pone otra persona a una cita que se canceló en ese momento', function () {
    packageSetup($this);
    [$laura, $andres] = [bookingStaff($this->ws), bookingStaff($this->ws, ['name' => 'Andrés Restrepo'])];
    packageBook($this, request: ['staffId' => $laura->id]);
    $stale = raceCopy($this);
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, raceCopy($this), 'staff'));

    expect(fn () => bookingIn($this->ws, fn () => app(ChangeAppointment::class)->assign($this->ws, $stale, $andres)))->toThrow(InvalidArgumentException::class)
        ->and(raceCopy($this)->only(['status', 'staff_id']))->toBe(['status' => 'cancelled', 'staff_id' => $laura->id]);
});

it('si otra persona la acaba de mover, manda el último cambio y dice de qué hora viene', function () {
    packageSetup($this);
    packageBook($this);
    $stale = raceCopy($this);
    raceMove($this, raceCopy($this), '2027-01-07 10:00', 'staff');
    raceMove($this, $stale, '2027-01-06 15:00'); // de vuelta a la hora que la otra petición tenía en pantalla

    $moves = $this->chRows($this->ws, "SELECT JSONExtractString(toString(properties), 'from_starts_at') AS f FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'appointment.rescheduled' ORDER BY f");
    expect(raceCopy($this)->starts_at->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2027-01-06 15:00')
        ->and(array_column($moves, 'f'))->toBe(['2027-01-06 20:00:00', '2027-01-07 15:00:00']);
});

/** La página pública de reservas, con las personas dadas. @return array<string, mixed> el formulario lleno */
function racePage($test, int $staff, array $service = []): array
{
    $test->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class]);
    $test->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $test->ws = $test->workspaceFor($test->userWith2fa());
    $test->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    [$site] = $test->connectedSite($test->ws);
    $test->mailer = FakeMessageDispatcher::install();
    $test->leads = bookingFakeLeads();
    bookingService($test->ws, $service);
    bookingHours($test->ws);
    foreach ($staff > 0 ? range(1, $staff) : [] as $i) {
        bookingStaff($test->ws, ['name' => "Persona $i"]);
    }
    $test->page = "/p/{$site->public_key}/reservar";

    return ['start' => '2026-11-30T15:00:00Z', 'name' => 'Ana María Ruiz', 'phone' => '300 123 4567', 'email' => 'ana@example.com', 'consent' => ['whatsapp' => '1'], 't' => bookingStamp($test->ws)];
}

it('enviar dos veces el mismo formulario es la misma cita', function (int $staff, array $service) {
    $form = racePage($this, $staff, $service);
    $one = $this->post("$this->page/valoracion", $form)->assertStatus(303);
    $sent = count($this->mailer->dispatched);
    $two = $this->post("$this->page/valoracion", $form)->assertStatus(303);

    expect($two->headers->get('Location'))->toBe($one->headers->get('Location'))->toContain('/cita/')
        ->and(bookingIn($this->ws, fn () => Appointment::query()->count()))->toBe(1)
        ->and(count($this->mailer->dispatched))->toBe($sent)
        ->and($this->leads->captured)->toHaveCount(1);
})->with([
    'sin personas' => [0, []],
    'con dos personas' => [2, []],
    'con un máximo de una por persona' => [2, ['max_per_contact' => 1]],
]);

it('otro formulario con los mismos datos y la misma hora no la duplica ni muestra la cita que ya tiene', function () {
    $form = racePage($this, 2);
    $this->post("$this->page/valoracion", $form)->assertStatus(303);
    $token = raceCopy($this)->manage_token;
    $again = $this->post("$this->page/valoracion", ['t' => bookingStamp($this->ws)] + $form)->assertStatus(422);

    expect($again->getContent())->toContain('Si ya tienes una cita con nosotros, cámbiala desde su enlace')->not->toContain($token)
        ->and(bookingIn($this->ws, fn () => Appointment::query()->count()))->toBe(1);
});

it('con su enlace personal, la misma hora del mismo servicio es la misma cita; otra hora es otra', function () {
    racePage($this, 2);
    [, $token] = bookingAccessLink($this->ws, bookingContact($this->ws));
    $post = fn (string $start) => $this->post("$this->page/mi/$token/valoracion", ['start' => $start, 't' => bookingStamp($this->ws)])->assertStatus(303)->headers->get('Location');
    $one = $post('2026-11-30T15:00:00Z');

    expect($post('2026-11-30T15:00:00Z'))->toBe($one)
        ->and($post('2026-11-30T16:00:00Z'))->not->toBe($one)
        ->and(bookingIn($this->ws, fn () => Appointment::query()->count()))->toBe(2);
});

it('dos envíos en el mismo instante también son una sola cita', function () {
    $form = racePage($this, 2);
    // El segundo llega cuando el primero ya pasó sus revisiones y va a guardar la cita: espera el candado y la encuentra.
    $two = null;
    bookingIn($this->ws, function () use (&$two, $form): void {
        $sent = false;
        BookingService::retrieved(function () use (&$sent, &$two, $form): void {
            if (! $sent) {
                $sent = true;
                $two = $this->post("$this->page/valoracion", $form)->headers->get('Location');
            }
        });
    });
    $one = $this->post("$this->page/valoracion", $form)->assertStatus(303)->headers->get('Location');

    expect($one)->toBe($two)->toContain('/cita/')->and(bookingIn($this->ws, fn () => Appointment::query()->count()))->toBe(1);
});
