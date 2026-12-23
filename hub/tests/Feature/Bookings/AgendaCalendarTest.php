<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/BookingFixtures.php';

/*
 * El calendario del panel (0.84.0, auditoría K10): con más de 1.000 citas al mes, los últimos días salían vacíos sin avisar y cada minuto
 * bajaban 533 KB. El mes pide cuántas hay cada día y sus primeras citas; el día y la semana, solo lo suyo; y si algo no cabe, se dice.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 07:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}/bookings";
    $this->service = bookingService($this->ws);
    $this->contact = bookingContact($this->ws);
    $this->staff = array_map(fn (int $i) => bookingStaff($this->ws, ['name' => "Persona $i"]), range(1, 5));
    $this->range = fn (string $from, string $to): string => http_build_query(['from' => CarbonImmutable::parse($from, 'America/Bogota')->toIso8601String(), 'to' => CarbonImmutable::parse($to, 'America/Bogota')->toIso8601String()]);
    $this->month = ($this->range)('2027-03-01', '2027-04-05');
});

/** Una fila de cita a esa hora de Bogotá. */
function calendarRow($test, string $at, array $over = []): array
{
    $start = CarbonImmutable::parse($at, 'America/Bogota')->utc();

    return $over + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'service_id' => $test->service->id, 'staff_id' => $test->staff[0]->id,
        'starts_at' => $start, 'ends_at' => $start->addMinutes(45), 'status' => 'confirmed', 'manage_token' => Str::random(40), 'created_at' => now(), 'updated_at' => now()];
}

/** @param  list<array<string, mixed>>  $rows */
function calendarInsert(array $rows): void
{
    foreach (array_chunk($rows, 300) as $chunk) {
        DB::table('appointments')->insert($chunk);
    }
}

/** 5 personas con 10 citas al día, de lunes a sábado, en la cuadrícula de marzo de 2027: 1.500. */
function calendarFull($test): void
{
    $rows = [];
    for ($day = CarbonImmutable::parse('2027-03-01'); $day->toDateString() < '2027-04-05'; $day = $day->addDay()) {
        foreach ($day->isSunday() ? [] : $test->staff as $person) {
            foreach (range(8, 17) as $hour) {
                $rows[] = calendarRow($test, $day->toDateString()." $hour:00", ['staff_id' => $person->id]);
            }
        }
    }
    calendarInsert($rows);
}

it('el mes dice cuántas citas hay cada día, también los últimos, y trae solo las primeras de cada uno', function () {
    calendarFull($this);
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/appointment-days?{$this->month}&top=3")->assertOk();
    $days = $res->json('days');
    if (getenv('IGR_MEDIR')) {
        fwrite(STDERR, "\nmes con 1.500 citas: ".round(strlen((string) $res->getContent()) / 1024)." KB, $queries consultas\n");
    }

    expect($days)->toHaveCount(30)
        ->and(array_sum(array_column($days, 'count')))->toBe(1500)
        ->and($days['2027-04-03'])->toBe(['busy' => true, 'count' => 50, 'holds' => 0])
        ->and($res->json('data'))->toHaveCount(90)
        ->and($res->json('statuses.confirmed'))->toBe(1500)
        ->and($res->json('counts'))->toBe(['held' => 0, 'unplaced' => 0, 'refund_due' => 0, 'balance' => 0])
        ->and($queries)->toBeLessThan(25)
        ->and(strlen((string) $res->getContent()))->toBeLessThan(70 * 1024);
    // Las primeras de cada día, en orden.
    $first = collect($res->json('data'))->groupBy(fn ($a) => CarbonImmutable::parse($a['starts_at'])->setTimezone('America/Bogota')->toDateString());
    expect($first)->toHaveCount(30)->and($first['2027-04-03'])->toHaveCount(3)
        ->and($first['2027-04-03'][0]['starts_at'])->toBe('2027-04-03T13:00:00Z')->and($first['2027-04-03'][0]['contact']['name'])->toBe('Ana Ruiz');

    // Para los puntos del calendario chico no trae citas.
    $dots = $this->actingAs($this->owner)->getJson("{$this->api}/appointment-days?{$this->month}")->assertOk();
    expect($dots->json('data'))->toBe([])->and($dots->json('days.2027-04-03.busy'))->toBeTrue()->and(strlen((string) $dots->getContent()))->toBeLessThan(3 * 1024);
});

it('cuenta según lo que se eligió ver, y los días con citas no dependen de eso', function () {
    [$laura, $carlos] = $this->staff;
    $other = bookingService($this->ws, ['name' => 'Control', 'slug' => 'control']);
    calendarInsert([
        calendarRow($this, '2027-03-10 09:00', ['staff_id' => $laura->id]),
        calendarRow($this, '2027-03-10 10:00', ['staff_id' => $laura->id, 'status' => 'booked']),
        calendarRow($this, '2027-03-10 11:00', ['staff_id' => $carlos->id, 'status' => 'rescheduled', 'service_id' => $other->id]),
        calendarRow($this, '2027-03-11 09:00', ['staff_id' => null, 'status' => 'cancelled']),
        // 11:30 p. m. en Bogotá ya es el 13 en UTC: cuenta el 12.
        calendarRow($this, '2027-03-12 23:30', ['staff_id' => null]),
    ]);
    bookingHold($this->ws, $this->contact, $this->service, ['starts_at' => '2027-03-20T15:00:00Z', 'staff_id' => $carlos->id]);
    $days = fn (array $filters = []) => $this->actingAs($this->owner)->getJson("{$this->api}/appointment-days?{$this->month}&".http_build_query($filters))->assertOk();
    $counts = fn ($res) => array_map(fn ($d) => $d['count'] + $d['holds'], $res->json('days'));

    expect($counts($days()))->toBe(['2027-03-10' => 3, '2027-03-11' => 1, '2027-03-12' => 1, '2027-03-20' => 1])
        ->and($days()->json('days.2027-03-11.busy'))->toBeFalse()
        ->and($days()->json('statuses'))->toBe(['pending' => 2, 'confirmed' => 2, 'completed' => 0, 'no_show' => 0, 'cancelled' => 1])
        ->and($counts($days(['staff' => $carlos->publicId()])))->toBe(['2027-03-10' => 1, '2027-03-11' => 0, '2027-03-12' => 0, '2027-03-20' => 1])
        ->and($days(['staff' => $carlos->publicId()])->json('days.2027-03-12.busy'))->toBeTrue()
        ->and($counts($days(['staff' => 'none,'.$laura->publicId(), 'statuses' => 'confirmed'])))->toBe(['2027-03-10' => 1, '2027-03-11' => 0, '2027-03-12' => 1, '2027-03-20' => 0])
        ->and($counts($days(['services' => $other->publicId()])))->toBe(['2027-03-10' => 1, '2027-03-11' => 0, '2027-03-12' => 0, '2027-03-20' => 0])
        // Un filtro que ya no existe no se vuelve «todas».
        ->and(array_sum($counts($days(['staff' => 'sf_'.str_repeat('0', 26)]))))->toBe(0);
    $top = $days(['top' => 2, 'staff' => $carlos->publicId()]);
    expect($top->json('data'))->toHaveCount(1)->and($top->json('holds'))->toHaveCount(1);
});

it('la semana trae solo lo suyo y dice cuándo no cabe todo', function () {
    calendarFull($this);
    $week = ($this->range)('2027-03-29', '2027-04-05');
    $get = fn (string $extra = '') => $this->actingAs($this->owner)->getJson("{$this->api}/appointments?{$week}{$extra}")->assertOk();
    expect($get()->json('data'))->toHaveCount(300)->and($get()->json('more'))->toBeFalse()
        ->and($get('&staff='.$this->staff[1]->publicId())->json('data'))->toHaveCount(60)
        ->and($get('&limit=200')->json('data'))->toHaveCount(200)
        ->and($get('&limit=200')->json('more'))->toBeTrue()
        // Cuántas hay de cada estado no depende de las que cupieron.
        ->and($get('&limit=200&statuses=pending')->json('statuses'))->toBe(['pending' => 0, 'confirmed' => 300, 'completed' => 0, 'no_show' => 0, 'cancelled' => 0])
        ->and($get('&statuses=none')->json('data'))->toBe([])
        ->and($get('&limit=200&staff='.$this->staff[1]->publicId().'&statuses=confirmed')->json('more'))->toBeFalse();
    // El mes completo ya no se corta en silencio.
    expect($this->getJson("{$this->api}/appointments?{$this->month}")->assertOk()->json('more'))->toBeTrue();
});

it('quien solo ve a sus personas cuenta solo las de ellas', function () {
    $mine = bookingContact($this->ws, ['first_name' => 'Mía', 'email' => 'mia@example.com', 'phone' => '+573009998877']);
    $seller = $this->addMember($this->ws, WorkspaceRole::Agent);
    DB::table('contacts')->where('id', $mine->id)->update(['first_source' => json_encode(['by' => 'usr_'.$seller->id])]);
    calendarInsert([calendarRow($this, '2027-03-10 09:00'), calendarRow($this, '2027-03-11 09:00', ['contact_id' => $mine->id])]);
    $res = $this->actingAs($seller)->getJson("{$this->api}/appointment-days?{$this->month}&top=3")->assertOk();
    expect(array_keys($res->json('days')))->toBe(['2027-03-11'])->and($res->json('data'))->toHaveCount(1)
        ->and($res->json('data.0.id'))->toBe(bookingIn($this->ws, fn () => Appointment::query()->where('contact_id', $mine->id)->firstOrFail()->publicId()));
});

it('no acepta un rango enorme', function () {
    $this->actingAs($this->owner)->getJson("{$this->api}/appointment-days?".($this->range)('2027-01-01', '2027-12-31'))->assertUnprocessable();
});
