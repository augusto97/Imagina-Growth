<?php

use App\Domain\Bookings\Models\BookingAvailability;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Un solo horario del negocio (0.84.0, U5; modulos.md M18 «Personas y horarios»): la agenda usa el de Tu negocio, con sus
 * festivos, salvo que el negocio ponga otro para las citas. Las fechas especiales de la agenda valen con los dos, y el
 * agente dice los dos si no coinciden. Fechas fijas (Bogotá): el viernes 25 de diciembre de 2026 es festivo.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->service = bookingService($this->ws, ['min_notice_hours' => 0, 'slot_interval_min' => 60]);
    // Lunes a viernes de 8:00 a 12:00 y sábado de 9:00 a 11:00.
    $this->week = ['mon' => '08:00-12:00', 'tue' => '08:00-12:00', 'wed' => '08:00-12:00', 'thu' => '08:00-12:00', 'fri' => '08:00-12:00',
        'sat' => '09:00-11:00', 'sun' => null, 'closed_holidays' => true];
});

/** Guarda el horario de Tu negocio sin pasar por la API. */
function agendaHoursGeneral(Workspace $ws, ?array $hours): Workspace
{
    $ws->forceFill(['settings' => array_replace((array) $ws->fresh()?->settings, ['business_hours' => $hours])])->save();

    return $ws->fresh() ?? $ws;
}

/** Las horas libres de un día, «HH:MM» en Bogotá. */
function agendaHoursOn(Workspace $ws, BookingService $service, string $day, ?string $staffId = null): array
{
    return app(CurrentWorkspace::class)->run($ws, fn () => array_map(
        fn (array $s) => $s['start']->setTimezone('America/Bogota')->format('H:i'),
        app(SlotFinder::class)->slots($ws, $service, CarbonImmutable::parse($day, 'America/Bogota'), 1, $staffId),
    ));
}

it('sin otro horario para las citas, la agenda ofrece el de Tu negocio', function () {
    // Sin nada puesto no se inventa un horario.
    expect(agendaHoursOn($this->ws, $this->service, '2026-12-21'))->toBe([]);

    $ws = agendaHoursGeneral($this->ws, $this->week);
    expect(agendaHoursOn($ws, $this->service, '2026-12-21'))->toBe(['08:00', '09:00', '10:00', '11:00'])
        ->and(agendaHoursOn($ws, $this->service, '2026-12-26'))->toBe(['09:00', '10:00'])
        ->and(agendaHoursOn($ws, $this->service, '2026-12-27'))->toBe([])
        ->and(agendaHoursOn($ws, $this->service, '2026-12-25'))->toBe([]); // festivo

    // «Cerrado en festivos» apagado: ese día se agenda como cualquier viernes.
    $ws = agendaHoursGeneral($ws, ['closed_holidays' => false] + $this->week);
    expect(agendaHoursOn($ws, $this->service, '2026-12-25'))->toBe(['08:00', '09:00', '10:00', '11:00']);
});

it('una persona sin horario propio sigue el de Tu negocio; con uno propio, el suyo y sin festivos', function () {
    $ws = agendaHoursGeneral($this->ws, ['closed_holidays' => false] + $this->week);
    $laura = bookingStaff($ws);
    $andres = bookingStaff($ws, ['name' => 'Andrés Restrepo']);
    bookingHours($ws, $andres->id, [1, 5], '15:00', '17:00');

    expect(agendaHoursOn($ws, $this->service, '2026-12-21', $laura->id))->toBe(['08:00', '09:00', '10:00', '11:00'])
        ->and(agendaHoursOn($ws, $this->service, '2026-12-21', $andres->id))->toBe(['15:00', '16:00'])
        ->and(agendaHoursOn($ws, $this->service, '2026-12-25', $laura->id))->toBe(['08:00', '09:00', '10:00', '11:00'])
        ->and(agendaHoursOn($ws, $this->service, '2026-12-25', $andres->id))->toBe([]);
});

it('cambiar el horario en Tu negocio cambia el de la agenda', function () {
    $ws = agendaHoursGeneral($this->ws, $this->week);
    $this->actingAs($this->owner)->patchJson($this->api, ['business_hours' => ['mon' => '14:00-16:00', 'sat' => null] + $this->week])->assertOk();

    expect(agendaHoursOn($ws->fresh(), $this->service, '2026-12-21'))->toBe(['14:00', '15:00'])
        ->and(agendaHoursOn($ws->fresh(), $this->service, '2026-12-26'))->toBe([]);
});

it('«Otro para las citas» manda, y al volver al de Tu negocio las fechas especiales siguen', function () {
    $ws = agendaHoursGeneral($this->ws, $this->week);
    $this->actingAs($this->owner);
    $first = $this->getJson("{$this->api}/bookings")->assertOk();
    expect($first->json('hours'))->toMatchArray(['own' => false, 'differs' => false])
        ->and($first->json('hours.general'))->toBe($this->week)
        ->and($first->json('availability'))->toHaveCount(6)
        ->and($first->json('availability.0'))->toMatchArray(['staff_id' => null, 'weekday' => 1, 'start' => '08:00', 'end' => '12:00']);

    $dates = [['date' => '2026-12-22', 'closed' => true], ['date' => '2026-12-27', 'start' => '10:00', 'end' => '12:00']];
    $own = $this->putJson("{$this->api}/bookings/availability", ['rows' => [['weekday' => 1, 'start' => '15:00', 'end' => '17:00']], 'exceptions' => $dates])->assertOk();
    expect($own->json('hours'))->toMatchArray(['own' => true, 'differs' => true])
        ->and($own->json('availability'))->toHaveCount(1)
        ->and(agendaHoursOn($ws, $this->service, '2026-12-21'))->toBe(['15:00', '16:00'])
        ->and(agendaHoursOn($ws, $this->service, '2026-12-23'))->toBe([]);

    $back = $this->putJson("{$this->api}/bookings/availability", ['rows' => [], 'exceptions' => $dates])->assertOk();
    expect($back->json('hours'))->toMatchArray(['own' => false, 'differs' => false])
        ->and(collect($back->json('availability'))->flatMap(fn (array $r) => $r['exceptions'])->all())->toBe($dates)
        ->and(agendaHoursOn($ws, $this->service, '2026-12-21'))->toBe(['08:00', '09:00', '10:00', '11:00'])
        ->and(agendaHoursOn($ws, $this->service, '2026-12-22'))->toBe([])                  // cerrado ese día
        ->and(agendaHoursOn($ws, $this->service, '2026-12-27'))->toBe(['10:00', '11:00']);  // un domingo abierto

    // Sin fechas especiales no queda ninguna fila.
    $this->putJson("{$this->api}/bookings/availability", ['rows' => [], 'exceptions' => []])->assertOk();
    expect(BookingAvailability::withoutWorkspaceScope()->where('workspace_id', $ws->id)->count())->toBe(0);
});

it('Tu negocio sabe si las citas usan otro horario, y cuál', function () {
    $ws = agendaHoursGeneral($this->ws, $this->week);
    $this->actingAs($this->owner)->getJson("{$this->api}/bookings/hours")->assertOk()
        ->assertJson(['own' => false, 'differs' => false, 'text' => null, 'in_use' => true]);

    bookingHours($ws, null, [1, 2, 3, 4, 5], '08:00', '12:00');
    bookingHours($ws, null, [1, 2, 3, 4, 5], '14:00', '18:00');
    bookingHours($ws, null, [6], '08:00', '12:00');
    $this->getJson("{$this->api}/bookings/hours")->assertOk()
        ->assertJson(['own' => true, 'differs' => true, 'text' => 'Lunes a viernes de 8:00 a 12:00 y de 14:00 a 18:00; sábado de 8:00 a 12:00.']);

    // Quien no agenda no lo ve, y el rol de solo ver tampoco lo cambia.
    $viewer = $this->addMember($ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->putJson("{$this->api}/bookings/availability", ['rows' => []])->assertForbidden();
});

it('el agente dice los dos horarios si no coinciden', function () {
    $ws = agendaHoursGeneral($this->ws, $this->week);
    $says = fn () => app(CurrentWorkspace::class)->run($ws, fn () => PromptBuilder::schedule($ws));
    $general = 'Lunes a viernes de 8:00 a 12:00; sábado de 9:00 a 11:00; domingo cerrado. Los festivos, cerrado.';
    expect($says())->toBe($general);

    // El mismo horario escrito aparte no se repite.
    bookingHours($ws, null, [1, 2, 3, 4, 5], '08:00', '12:00');
    bookingHours($ws, null, [6], '09:00', '11:00');
    expect($says())->toBe($general);

    bookingHours($ws, null, [1, 2, 3, 4, 5], '14:00', '18:00');
    $both = $general.' Las citas se agendan en este horario: lunes a viernes de 8:00 a 12:00 y de 14:00 a 18:00; sábado de 9:00 a 11:00.';
    expect($says())->toBe($both);

    // Sin servicios que se puedan agendar, no confunde con un horario de citas.
    app(CurrentWorkspace::class)->run($ws, fn () => BookingService::query()->update(['active' => false]));
    expect($says())->toBe($general);
});

it('al actualizar, solo sigue a Tu negocio la agenda que ya tenía el mismo horario', function () {
    $dates = [['date' => '2026-12-22', 'closed' => true]];
    $same = agendaHoursGeneral($this->ws, $this->week);
    bookingHours($same, null, [1, 2, 3, 4, 5], '08:00', '12:00', $dates);
    bookingHours($same, null, [6], '09:00', '11:00');

    // Otro horario, uno que abre en festivos en Tu negocio (la agenda no) y uno sin horario en Tu negocio: se quedan con el suyo.
    $others = [];
    foreach (['distinto' => $this->week, 'festivos' => ['closed_holidays' => false] + $this->week, 'sin horario' => null] as $name => $hours) {
        $others[$name] = agendaHoursGeneral($this->workspaceFor($this->owner, $name), $hours);
        bookingHours($others[$name], null, [1, 2, 3, 4, 5], '08:00', $name === 'distinto' ? '13:00' : '12:00');
        bookingHours($others[$name], null, [6], '09:00', '11:00');
    }

    (require base_path('database/migrations/2027_11_09_840505_link_agenda_hours_to_business.php'))->up();

    $own = fn (Workspace $ws) => $this->actingAs($this->owner)->getJson("/api/w/{$ws->publicId()}/bookings")->assertOk()->json('hours.own');
    expect($own($same))->toBeFalse()
        ->and(array_map($own, $others))->toBe(['distinto' => true, 'festivos' => true, 'sin horario' => true])
        // Nada cambia ese día: mismas horas y mismas fechas especiales; y la versión anterior todavía encuentra su semana.
        ->and(agendaHoursOn($same, $this->service, '2026-12-21'))->toBe(['08:00', '09:00', '10:00', '11:00'])
        ->and(agendaHoursOn($same, $this->service, '2026-12-22'))->toBe([])
        ->and(BookingAvailability::withoutWorkspaceScope()->where('workspace_id', $same->id)->count())->toBe(6);

    // Desde ahora, cambiar Tu negocio cambia su agenda.
    expect(agendaHoursOn(agendaHoursGeneral($same, ['mon' => '14:00-16:00'] + $this->week), $this->service, '2026-12-21'))->toBe(['14:00', '15:00']);
});
