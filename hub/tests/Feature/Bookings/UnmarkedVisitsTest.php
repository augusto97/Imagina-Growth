<?php

use App\Domain\Bookings\Jobs\AnnounceMarkedVisits;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Flows\Models\Flow;
use App\Domain\Measurement\Queries\AdVisitsReport;
use App\Domain\Surveys\Actions\NpsSurvey;
use App\Domain\Surveys\Jobs\ScheduleServiceSurveys;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdVisitsFixtures;

/*
 * Las citas que ya pasaron y nadie dijo si la persona llegó (0.94.0, docs/diseno/para-la-agencia.md §4): se marcan varias a la vez, se puede
 * deshacer y a quienes tuvieron su cita hace más de una semana no se les escribe, salvo que lo pidan.
 */

uses(AdVisitsFixtures::class);

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    $this->useIngestInfrastructure();
    Queue::fake();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
    $this->visitService($this->ws);
    $this->path = "/api/w/{$this->ws->publicId()}/bookings/unmarked";
    // Una cita que terminó hace `$days` días y quedó en ese estado.
    $this->past = function (string $name, int $days, string $status = 'booked', array $over = []): Appointment {
        $start = CarbonImmutable::now()->subDays($days)->subHours(2);

        return $this->visit($this->visitContact($this->ws, $name), $start->subDays(2)->format('Y-m-d H:i:s'), $over + ['status' => $status], $start->format('Y-m-d H:i:s'));
    };
    $this->list = fn ($as = null) => $this->actingAs($as ?? $this->owner)->getJson($this->path);
    $this->mark = fn (array $marks, array $more = [], $as = null) => $this->actingAs($as ?? $this->owner)->postJson($this->path, $more + [
        'marks' => array_map(fn (array $m) => ['id' => $m[0]->publicId(), 'arrived' => $m[1]], $marks)]);
    $this->undo = fn (string $token, $as = null) => $this->actingAs($as ?? $this->owner)->postJson($this->path.'/undo', ['undo' => $token]);
    $this->statuses = fn (Appointment ...$all) => array_map(fn (Appointment $a) => (string) DB::table('appointments')->where('id', $a->id)->value('status'), $all);
    $this->said = fn (): array => DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'like', 'appointment.%')->orderBy('id')->pluck('action')->all();
    // Lo que se encoló para avisar corre como si ya hubiera pasado el rato para deshacer.
    $this->announce = function (): array {
        $sent = [];
        Event::listen(EventIngested::class, function (EventIngested $e) use (&$sent) {
            if (str_starts_with($e->event, 'appointment.')) {
                $sent[] = [$e->event, $e->startsFlows];
            }
        });
        foreach (Queue::pushed(AnnounceMarkedVisits::class) as $job) {
            app(CurrentWorkspace::class)->run($this->ws, fn () => app()->call([$job, 'handle']));
        }

        return $sent;
    };
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('trae las que ya pasaron y nadie marcó, de la más reciente a la más vieja', function () {
    $staff = app(CurrentWorkspace::class)->run($this->ws, fn () => BookingStaff::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Laura', 'timezone' => 'America/Bogota', 'active' => true]));
    ($this->past)('Ana', 3, 'booked', ['staff_id' => $staff->id]);
    ($this->past)('Beto', 1, 'no_show'); // la marcó la app sola
    ($this->past)('Caro', 40, 'confirmed');
    ($this->past)('Dani', 1, 'completed');
    ($this->past)('Eva', 1, 'cancelled');
    ($this->past)('Fer', 61); // ya no se marca
    $this->saidMissed(($this->past)('Gabi', 2, 'no_show'));
    $this->visit($this->visitContact($this->ws, 'Hugo'), '2026-12-14 15:00:00', ['status' => 'confirmed']); // es mañana

    $r = ($this->list)()->assertOk()->json();
    expect(array_map(fn ($a) => [$a['contact']['name'], $a['by_app'], $a['old'], $a['staff']], $r['data']))->toBe([['Beto', true, false, null], ['Ana', false, false, 'Laura'], ['Caro', false, true, null]])
        ->and($r['total'])->toBe(3)->and($r['data'][0]['service'])->toBe('Valoración')->and($r['old_days'])->toBe(7)->and($r['markable_days'])->toBe(60)
        ->and($r['sends'])->toBe(['arrived' => [], 'missed' => []]);
});

it('doce citas viejas se marcan juntas y no sale ninguna reseña; las de esta semana siguen como siempre', function () {
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(NpsSurvey::class)->for($this->ws, 'csat')->forceFill(['status' => 'active', 'trigger' => ['after' => 'appointment', 'days' => 1]])->save());
    $old = array_map(fn (int $i) => ($this->past)("V{$i}", 20 + $i), range(1, 12));
    [$new, $gone] = [($this->past)('Nueva', 2), ($this->past)('No fue', 2)];

    $r = ($this->mark)([...array_map(fn ($a) => [$a, true], $old), [$new, true], [$gone, false]])->assertOk()->json();
    expect($r['marked'])->toBe(14)->and($r['skipped'])->toBe(0)->and(array_unique(($this->statuses)(...$old, ...[$new])))->toBe(['completed'])->and(($this->statuses)($gone))->toBe(['no_show'])
        ->and(array_count_values(($this->said)()))->toBe(['appointment.complete' => 13, 'appointment.no-show' => 1])
        ->and(($this->list)()->json('total'))->toBe(0);
    // Todavía no salió nada: se puede deshacer.
    Queue::assertNotPushed(ScheduleServiceSurveys::class);

    $sent = ($this->announce)();
    expect(count(array_filter($sent, fn ($s) => $s === ['appointment.completed', false])))->toBe(12) // cuentan, pero no empiezan nada
        ->and($sent)->toContain(['appointment.completed', true])->toContain(['appointment.no_show', true]);
    Queue::assertPushed(ScheduleServiceSurveys::class, 1); // la de esta semana
    Queue::assertPushed(ScheduleServiceSurveys::class, fn ($job) => $job->subjectId === $new->publicId());
});

it('a las viejas también se les escribe si lo piden', function () {
    $old = ($this->past)('Vieja', 20);
    ($this->mark)([[$old, true]], ['write_old' => true])->assertOk();
    expect(($this->announce)())->toBe([['appointment.completed', true]]);
    Queue::assertPushed(ScheduleServiceSurveys::class, 1);
});

it('dice qué sale al marcarlas: las automatizaciones y las encuestas encendidas, por su nombre', function () {
    app(CurrentWorkspace::class)->run($this->ws, function () {
        foreach ([['Pedir la reseña', 'appointment.completed', 'active'], ['Volver a agendar', 'appointment.no_show', 'active'], ['Apagada', 'appointment.completed', 'paused'], ['Otra', 'appointment.booked', 'active']] as [$name, $event, $status]) {
            Flow::query()->forceCreate(['workspace_id' => $this->ws->id, 'name' => $name, 'status' => $status, 'trigger' => ['type' => 'event', 'event' => $event, 'filters' => []]]);
        }
        app(NpsSurvey::class)->for($this->ws, 'csat')->forceFill(['status' => 'active', 'trigger' => ['after' => 'appointment', 'days' => 1]])->save();
        app(NpsSurvey::class)->for($this->ws, 'nps')->forceFill(['status' => 'active', 'trigger' => ['after' => 'completed', 'days' => 1]])->save();
    });
    ($this->past)('Ana', 1);
    expect(($this->list)()->json('sends'))->toBe(['arrived' => [['kind' => 'flow', 'name' => 'Pedir la reseña'], ['kind' => 'survey', 'name' => 'csat']], 'missed' => [['kind' => 'flow', 'name' => 'Volver a agendar']]]);
});

it('deshacer las deja como estaban, no sale nada y el informe las vuelve a contar sin marcar', function () {
    $a = ($this->past)('Ana', 2, 'confirmed');
    $b = ($this->past)('Beto', 2, 'no_show');
    $c = ($this->past)('Caro', 2, 'no_show');
    $token = ($this->mark)([[$a, true], [$b, false], [$c, true]])->assertOk()->json('undo');
    $report = fn (): array => app(CurrentWorkspace::class)->run($this->ws, fn () => app(AdVisitsReport::class)->handle($this->ws, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-16')))['all'];
    expect(($this->statuses)($a, $b, $c))->toBe(['completed', 'no_show', 'completed'])->and($report())->toMatchArray(['arrived' => 2, 'missed' => 1, 'unmarked' => 0]);

    ($this->undo)($token)->assertOk()->assertJson(['undone' => 3]);
    expect(($this->statuses)($a, $b, $c))->toBe(['confirmed', 'no_show', 'no_show'])->and($report())->toMatchArray(['arrived' => 0, 'missed' => 0, 'unmarked' => 3])
        ->and(($this->list)()->json('total'))->toBe(3)->and(($this->announce)())->toBe([]);
    Queue::assertNotPushed(ScheduleServiceSurveys::class);
});

it('marcar, deshacer y volver a marcar avisa una sola vez', function () {
    $a = ($this->past)('Ana', 2);
    ($this->undo)(($this->mark)([[$a, true]])->json('undo'))->assertOk();
    ($this->mark)([[$a, true]])->assertOk();
    expect(Queue::pushed(AnnounceMarkedVisits::class))->toHaveCount(2)->and(($this->announce)())->toBe([['appointment.completed', true]]);
});

it('solo la deshace quien las marcó, a tiempo y si nadie cambió la cita después', function () {
    $other = $this->addMember($this->ws, WorkspaceRole::Admin, twoFactor: true);
    [$a, $b] = [($this->past)('Ana', 2), ($this->past)('Beto', 2)];
    $token = ($this->mark)([[$a, true], [$b, true]])->json('undo');
    ($this->undo)($token, $other)->assertUnprocessable();
    ($this->undo)('cualquier cosa')->assertUnprocessable();
    $this->actingAs($other)->postJson("/api/w/{$this->ws->publicId()}/bookings/appointments/{$b->publicId()}/no-show")->assertOk();
    ($this->undo)($token)->assertOk()->assertJson(['undone' => 1]);
    expect(($this->statuses)($a, $b))->toBe(['booked', 'no_show']);

    $token = ($this->mark)([[$a, true]])->json('undo');
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(6));
    ($this->undo)($token)->assertUnprocessable();
    expect(($this->statuses)($a))->toBe(['completed']);
});

it('la que ya marcó otra persona, la cancelada, la de hace más de 60 días y la que no ha pasado no se tocan', function () {
    $done = ($this->past)('Dani', 1, 'completed');
    $cancelled = ($this->past)('Eva', 1, 'cancelled');
    $tooOld = ($this->past)('Fer', 61);
    $tomorrow = $this->visit($this->visitContact($this->ws, 'Hugo'), '2026-12-14 15:00:00', ['status' => 'confirmed']);
    $ok = ($this->past)('Ana', 1);
    ($this->mark)([[$done, false], [$cancelled, true], [$tooOld, true], [$tomorrow, true], [$ok, true]])->assertOk()->assertJson(['marked' => 1, 'skipped' => 4]);
    expect(($this->statuses)($done, $cancelled, $tooOld, $tomorrow, $ok))->toBe(['completed', 'cancelled', 'booked', 'confirmed', 'completed']);
    ($this->mark)([[$ok, false]])->assertOk()->assertJson(['marked' => 0, 'skipped' => 1, 'undo' => null]);
});

it('un asesor ve y marca solo las de sus contactos, y quien solo mira no entra', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, twoFactor: true);
    $mine = ($this->past)('Ana', 1);
    $theirs = ($this->past)('Beto', 1);
    DB::table('contacts')->where('id', $mine->contact_id)->update(['first_source' => json_encode(['by' => 'usr_'.$agent->id])]);
    $names = array_column(array_column(($this->list)($agent)->assertOk()->json('data'), 'contact'), 'name');
    expect($names)->toBe(['Ana']);
    ($this->mark)([[$mine, true], [$theirs, true]], [], $agent)->assertOk()->assertJson(['marked' => 1, 'skipped' => 1]);
    expect(($this->statuses)($mine, $theirs))->toBe(['completed', 'booked']);
    ($this->list)($this->addMember($this->ws, WorkspaceRole::Viewer, twoFactor: true))->assertForbidden();
});

it('cien citas se leen y se marcan con las mismas consultas de lectura', function () {
    $count = function (callable $f): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $f();

        return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
    };
    foreach (range(1, 3) as $i) {
        ($this->past)("A{$i}", 1);
    }
    $few = $count(fn () => ($this->list)()->assertOk());
    foreach (range(1, 40) as $i) {
        ($this->past)("B{$i}", 2);
    }
    expect($count(fn () => ($this->list)()->assertOk()))->toBeLessThanOrEqual($few);
    $this->actingAs($this->owner)->postJson($this->path, ['marks' => []])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson($this->path, ['marks' => array_fill(0, 101, ['id' => 'ap_x', 'arrived' => true])])->assertUnprocessable();
});
