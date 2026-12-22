<?php

use App\Domain\Bookings\Jobs\FinishHandOver;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\NotifyAppointmentTeam;
use App\Domain\Notices\Models\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Quién atiende una cita (0.78.0): se cambia en la cita, y al quitar a alguien de la agenda sus citas pasan a otra
 * persona. El evento sale de un calendario y entra al otro, y el cliente recibe el enlace nuevo si lo había.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    config(['igr-bookings.google.client_id' => 'cliente', 'igr-bookings.google.client_secret' => 'secreto']);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $this->connectedSite($this->ws);
    $this->fake = FakeMessageDispatcher::install();
    bookingFakeLeads();
    $this->service = bookingService($this->ws);
    bookingHours($this->ws);
    $this->contact = bookingContact($this->ws, ['phone' => null]); // por correo, para leer lo que dice
    $this->laura = bookingStaff($this->ws);
    $this->carlos = bookingStaff($this->ws, ['name' => 'Carlos Pérez']);
    $this->api = "/api/w/{$this->ws->publicId()}/bookings";
});

function staffCalendar($test, BookingStaff $staff, string $token): void
{
    bookingIn($test->ws, fn () => $staff->forceFill(['calendar' => ['access_token' => $token, 'refresh_token' => 'rt-'.$token, 'expires_at' => now()->addDay()->getTimestamp(), 'calendar_id' => 'primary']])->save());
}

function staffAppointment($test, string $start, array $over = []): Appointment
{
    return bookingIn($test->ws, fn () => Appointment::query()->create($over + [
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'service_id' => $test->service->id, 'staff_id' => $test->laura->id,
        'starts_at' => CarbonImmutable::parse($start), 'ends_at' => CarbonImmutable::parse($start)->addMinutes(60), 'status' => 'confirmed',
        'channel' => 'page', 'manage_token' => Str::random(40),
    ]));
}

/** @return list<string> «cuenta MÉTODO último-tramo» de los eventos que se tocaron en Google */
function staffCalls(): array
{
    return Http::recorded(fn (Request $r) => str_contains($r->url(), '/events'))
        ->map(fn (array $p) => substr($p[0]->header('Authorization')[0] ?? '', 7).' '.$p[0]->method().' '.basename((string) parse_url($p[0]->url(), PHP_URL_PATH)))->values()->all();
}

function staffGoogle(array $busy = []): void
{
    Http::fake([
        '*/freeBusy' => fn (Request $r) => Http::response(['calendars' => ['primary' => ['busy' => $busy]]]),
        '*/events*' => fn (Request $r) => $r->method() === 'DELETE' ? Http::response('', 204)
            : Http::response(['id' => 'evt-carlos'] + (isset($r['conferenceData']) ? ['hangoutLink' => 'https://meet.google.com/car-los-nue'] : [])),
        '*' => Http::response([]),
    ]);
}

it('cambia quién atiende: sale de un calendario, entra al otro y la cita conserva su hora y su estado', function () {
    staffCalendar($this, $this->laura, 'tok-laura');
    staffCalendar($this, $this->carlos, 'tok-carlos');
    staffGoogle();
    $a = staffAppointment($this, '2026-12-02T15:00:00Z', ['external_calendar_event_id' => 'evt-laura']);

    $this->actingAs($this->owner)->postJson("{$this->api}/appointments/{$a->publicId()}/staff", ['staff_id' => $this->carlos->publicId()])->assertOk()
        ->assertJsonPath('staff_id', $this->carlos->publicId())->assertJsonPath('status', 'confirmed')->assertJsonPath('starts_at', '2026-12-02T15:00:00Z');

    expect(staffCalls())->toContain('tok-laura DELETE evt-laura');
    expect(collect(staffCalls())->filter(fn (string $c) => str_starts_with($c, 'tok-carlos ') && ! str_contains($c, 'DELETE')))->toHaveCount(1);
    expect(bookingIn($this->ws, fn () => $a->refresh()->external_calendar_event_id))->toBe('evt-carlos');
    // Sin videollamada, para el cliente no cambia nada: no se le escribe.
    expect($this->fake->dispatched)->toBe([]);
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'appointment.staff')->count())->toBe(1);
});

it('si la cita es por videollamada, el cliente recibe el enlace de quien la atiende ahora', function () {
    bookingIn($this->ws, fn () => $this->service->forceFill(['location' => 'online', 'meeting_provider' => 'google_meet'])->save());
    staffCalendar($this, $this->laura, 'tok-laura');
    staffCalendar($this, $this->carlos, 'tok-carlos');
    staffGoogle();
    $a = staffAppointment($this, '2026-12-02T15:00:00Z', ['external_calendar_event_id' => 'evt-laura', 'meeting_url' => 'https://meet.google.com/lau-ra-vie', 'meeting_provider' => 'google_meet']);

    $this->actingAs($this->owner)->postJson("{$this->api}/appointments/{$a->publicId()}/staff", ['staff_id' => $this->carlos->publicId()])->assertOk();

    expect(bookingIn($this->ws, fn () => $a->refresh()->meeting_url))->toBe('https://meet.google.com/car-los-nue')
        ->and($this->fake->dispatched)->toHaveCount(1)
        ->and($this->fake->dispatched[0]->context['subject'])->toContain('Cambió el enlace')
        ->and($this->fake->dispatched[0]->context['text'])->toContain('sigue a la misma hora')->toContain('https://meet.google.com/car-los-nue')->not->toContain('lau-ra-vie');
});

it('no deja pasarla a quien ya tiene algo a esa hora ni a quien no da el servicio, y avisa a quien la recibe', function () {
    $a = staffAppointment($this, '2026-12-02T15:00:00Z');
    $busy = staffAppointment($this, '2026-12-02T15:30:00Z', ['staff_id' => $this->carlos->id]);
    $to = fn (BookingStaff $s) => $this->actingAs($this->owner)->postJson("{$this->api}/appointments/{$a->publicId()}/staff", ['staff_id' => $s->publicId()]);
    expect($to($this->carlos)->assertStatus(422)->json('errors.status.0'))->toContain('Carlos Pérez ya tiene otra cita');

    bookingIn($this->ws, fn () => $busy->delete());
    bookingIn($this->ws, fn () => $this->service->forceFill(['staff_ids' => [$this->laura->id]])->save());
    expect($to($this->carlos)->assertStatus(422)->json('errors.status.0'))->toContain('no atiende');

    bookingIn($this->ws, fn () => $this->service->forceFill(['staff_ids' => null])->save());
    Queue::fake();
    $to($this->carlos)->assertOk();
    Queue::assertPushed(NotifyAppointmentTeam::class, fn (NotifyAppointmentTeam $j) => $j->what === 'reassigned' && $j->actorUserId === $this->owner->id);
    $notice = bookingIn($this->ws, fn () => NotifyAppointmentTeam::notice($this->ws, $a->refresh(), 'reassigned', 'staff', null));
    expect($notice->body)->toContain('Ana Ruiz')->toContain('con Carlos Pérez');
});

it('al quitar a alguien, sus citas pasan a quien se elija y dice cuáles no se pudieron', function () {
    $member = $this->userWith2fa();
    $this->ws->users()->attach($member->id, ['role' => 'agent']);
    bookingIn($this->ws, fn () => $this->carlos->forceFill(['user_id' => $member->id])->save());
    staffCalendar($this, $this->laura, 'tok-laura');
    staffGoogle();
    $other = bookingService($this->ws, ['name' => 'Cirugía', 'slug' => 'cirugia', 'staff_ids' => [$this->laura->id]]);
    $moves = staffAppointment($this, '2026-12-02T15:00:00Z', ['external_calendar_event_id' => 'evt-1']);
    $clash = staffAppointment($this, '2026-12-03T15:00:00Z', ['external_calendar_event_id' => 'evt-2']);
    staffAppointment($this, '2026-12-03T15:00:00Z', ['staff_id' => $this->carlos->id]);
    $only = staffAppointment($this, '2026-12-04T15:00:00Z', ['service_id' => $other->id]);
    $late = staffAppointment($this, '2027-01-28T15:00:00Z');                       // otro tramo del calendario
    $past = staffAppointment($this, '2026-11-27T15:00:00Z', ['status' => 'completed']);
    $upcoming = fn (BookingStaff $s) => collect($this->actingAs($this->owner)->getJson($this->api)->assertOk()->json('staff'))->firstWhere('id', $s->publicId())['upcoming'];
    expect([$upcoming($this->laura), $upcoming($this->carlos)])->toBe([4, 1]);

    Queue::fake();
    $res = $this->actingAs($this->owner)->deleteJson("{$this->api}/staff/{$this->laura->publicId()}?move_to={$this->carlos->publicId()}")->assertOk();
    expect($res->json('moved'))->toBe(2)->and(collect($res->json('left'))->pluck('reason', 'id')->all())->toBe([$clash->publicId() => 'busy', $only->publicId() => 'service'])
        ->and($res->json('left.0.contact.name'))->toBe('Ana Ruiz');

    $staff = fn (Appointment $a) => bookingIn($this->ws, fn () => $a->refresh()->staff_id);
    expect([$staff($moves), $staff($late)])->toBe([$this->carlos->id, $this->carlos->id])
        ->and([$staff($clash), $staff($only), $staff($past)])->toBe([$this->laura->id, $this->laura->id, $this->laura->id]);
    // El evento de la que se movió sale del calendario de Laura antes de desconectarlo; lo demás sigue en segundo plano.
    expect(staffCalls())->toBe(['tok-laura DELETE evt-1']);
    Queue::assertPushed(FinishHandOver::class, 2);
    expect(bookingIn($this->ws, fn () => $this->laura->refresh()->active))->toBeFalse();
    // Un solo aviso para quien las recibe.
    expect(bookingIn($this->ws, fn () => Notice::query()->where('user_id', $member->id)->get()->pluck('title')->all()))->toBe(['Carlos Pérez recibió 2 citas']);

    bookingIn($this->ws, fn () => app()->call([new FinishHandOver($this->ws->id, $moves->id, false), 'handle']));
    Queue::assertPushed(SyncAppointmentCalendar::class, fn (SyncAppointmentCalendar $j) => $j->appointmentId === $moves->id);
});

it('una cita de quien ya no atiende se puede mover: la toma quien pueda, también desde el enlace del cliente', function () {
    $a = staffAppointment($this, '2026-12-02T15:00:00Z');
    $this->actingAs($this->owner)->deleteJson("{$this->api}/staff/{$this->laura->publicId()}")->assertNoContent();
    $site = $this->connectedSite($this->ws)[0];
    $page = '/p/'.$site->public_key.'/cita/'.$a->manage_token;

    $this->get($page.'?reprogramar=1&hora=2026-12-03T15:00:00Z')->assertOk()->assertSee('Cambiar a este horario');
    $this->post($page.'/reprogramar', ['start' => '2026-12-03T15:00:00Z'])->assertStatus(303);
    expect(bookingIn($this->ws, fn () => $a->refresh()->staff_id))->toBe($this->carlos->id);
});

it('el cliente puede elegir a otra persona al cambiar su cita de hora', function () {
    $a = staffAppointment($this, '2026-12-02T15:00:00Z');
    $site = $this->connectedSite($this->ws)[0];
    $page = '/p/'.$site->public_key.'/cita/'.$a->manage_token;

    $this->get($page.'?reprogramar=1&hora=2026-12-03T15:00:00Z&persona='.$this->carlos->publicId())->assertOk()
        ->assertSee('name="persona" value="'.$this->carlos->publicId().'"', false);
    $this->post($page.'/reprogramar', ['start' => '2026-12-03T15:00:00Z', 'persona' => $this->carlos->publicId()])->assertStatus(303);
    expect(bookingIn($this->ws, fn () => $a->refresh()->staff_id))->toBe($this->carlos->id);
});

it('no se pasa una cita a alguien de otro negocio', function () {
    $other = $this->workspaceFor($this->owner);
    $foreign = bookingStaff($other, ['name' => 'Ajena']);
    $a = staffAppointment($this, '2026-12-02T15:00:00Z');
    $this->actingAs($this->owner)->postJson("{$this->api}/appointments/{$a->publicId()}/staff", ['staff_id' => $foreign->publicId()])->assertNotFound();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/staff/{$this->laura->publicId()}?move_to={$foreign->publicId()}")->assertNotFound();
    expect(bookingIn($this->ws, fn () => [$a->refresh()->staff_id, $this->laura->refresh()->active]))->toBe([$this->laura->id, true]);
});
