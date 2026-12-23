<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/BookingFixtures.php';

/*
 * La página de reservas con la agenda llena (0.84.0, auditoría K9): con 10 personas y 16 citas al día cada visita ocupaba el servidor
 * 13 segundos. Los límites de tiempo son holgados: esto cuida que no vuelva a crecer con las citas.
 */

/** Un mes con esas personas y esas citas de 30 minutos al día, de lunes a sábado. */
function fullAgenda($test, int $people, int $perDay): void
{
    $test->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $test->ws = $test->workspaceFor($test->userWith2fa());
    $test->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    [$site] = $test->connectedSite($test->ws);
    $test->page = "/p/{$site->public_key}/reservar/valoracion";
    $test->service = bookingService($test->ws, ['duration_min' => 30, 'max_days_ahead' => 90]);
    $contact = bookingContact($test->ws);
    $rows = [];
    foreach (range(1, $people) as $i) {
        $staff = bookingStaff($test->ws, ['name' => "Persona $i"]);
        bookingHours($test->ws, $staff->id, [1, 2, 3, 4, 5, 6], '08:00', '18:00');
        foreach (range(0, 29) as $d) {
            foreach (range(0, $perDay - 1) as $n) {
                $at = CarbonImmutable::parse('2026-12-01 08:00', 'America/Bogota')->addDays($d)->addMinutes(30 * $n)->utc();
                $rows[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'service_id' => $test->service->id, 'staff_id' => $staff->id,
                    'starts_at' => $at, 'ends_at' => $at->addMinutes(30), 'status' => 'booked', 'channel' => 'manual', 'manage_token' => Str::random(40), 'created_at' => now(), 'updated_at' => now()];
            }
        }
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('appointments')->insert($chunk);
    }
}

it('la página abre rápido con la agenda llena y no consulta por persona', function (int $people, int $perDay, string $first) {
    fullAgenda($this, $people, $perDay);
    $this->get($this->page)->assertOk(); // calienta
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $from = hrtime(true);
    $page = $this->get($this->page.'?mes=2026-12&dia=2026-12-09')->assertOk();
    $ms = (int) ((hrtime(true) - $from) / 1e6);
    if (getenv('IGR_MEDIR')) {
        fwrite(STDERR, "\n$people personas × $perDay citas al día (".DB::table('appointments')->count()."): $ms ms, $queries consultas\n");
    }

    expect($page->getContent())->toContain($first)
        ->and($queries)->toBeLessThan(40)
        ->and($ms)->toBeLessThan(2000);
})->with([
    'una persona' => [1, 10, '1:00 pm'],
    '5 personas con 10 citas' => [5, 10, '1:00 pm'],
    '10 personas con 16 citas' => [10, 16, '4:00 pm'],
]);
