<?php

use App\Domain\Bookings\Actions\BookAppointment;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Calendars\CalendarSwitch;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Mail\TeamNoticeMail;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

require_once __DIR__.'/BookingFixtures.php';

/*
 * La cita y el calendario de quien atiende (0.80.0): si la persona la mueve o la borra en su Google Calendar u Outlook, la
 * agenda lo pregunta, sin cambiarla ni avisarle al cliente sola; y lo que dice el evento.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    Mail::fake();
    config(['igr-bookings.google.client_id' => 'cid', 'igr-bookings.google.client_secret' => 'secret', 'igr-connections.microsoft.client_id' => 'ms-client',
        'igr-connections.microsoft.client_secret' => 'ms-secret', 'igr-connections.microsoft.graph_url' => 'https://graph.ms.test/v1.0', 'app.url' => 'https://growth.test',
        'mail.default' => 'array', 'mail.from.address' => 'no-responder@imagina.test', 'mail.from.name' => 'Imagina Growth']);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Clínica Sonrisas');
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $this->connectedSite($this->ws);
    $this->fake = FakeMessageDispatcher::install();
    bookingFakeLeads();
    bookingHours($this->ws, null, [1, 2, 3, 4, 5], '09:00', '18:00');
    $this->service = bookingService($this->ws, ['location_detail' => 'Calle 10 # 20-30, Medellín']);
    $this->contact = bookingContact($this->ws);
    $this->laura = bookingStaff($this->ws, ['email' => 'laura@clinica.co', 'calendar' => ['access_token' => 'tok', 'refresh_token' => 'ref',
        'expires_at' => now()->addYear()->getTimestamp(), 'calendar_id' => 'primary', 'connected_at' => now()->subMonth()->toIso8601String()]]);
    $this->api = '/api/w/'.$this->ws->publicId();
    $this->refuse = false; // el Google de mentira no acepta invitados
    $this->calendar = changesGoogle();
});

/** Un Google Calendar de mentira: guarda los eventos y contesta como la API; la prueba los mueve o los borra a mano. */
function changesGoogle(): ArrayObject
{
    $events = new ArrayObject;
    $one = fn (array $e): array => array_intersect_key($e, array_flip(['id', 'status', 'start', 'end']));
    Http::swap(new Factory(app('events')));
    Http::fake([
        '*/freeBusy' => fn () => Http::response(['calendars' => ['primary' => ['busy' => array_values(array_map(fn (array $e) => ['start' => $e['start']['dateTime'], 'end' => $e['end']['dateTime']],
            array_filter($events->getArrayCopy(), fn (array $e) => $e['status'] !== 'cancelled' && isset($e['start']['dateTime']))))]]]),
        '*/calendars/primary/events*' => function (Request $r) use ($events, $one) {
            $id = basename((string) parse_url($r->url(), PHP_URL_PATH));
            if ($r->method() === 'GET' && $id === 'events') {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                $in = array_filter($events->getArrayCopy(), fn (array $e) => $e['status'] !== 'cancelled'
                    && CarbonImmutable::parse($e['start']['dateTime'] ?? $e['start']['date'])->lt(CarbonImmutable::parse($q['timeMax']))
                    && CarbonImmutable::parse($e['end']['dateTime'] ?? $e['end']['date'])->gt(CarbonImmutable::parse($q['timeMin'])));

                return Http::response(['items' => array_values(array_map($one, $in))]);
            }
            if ($r->method() === 'POST') {
                $events[$r['id']] = $r->data() + ['status' => 'confirmed'];

                return Http::response(['id' => $r['id']]);
            }
            if (! isset($events[$id])) {
                return Http::response(['error' => ['code' => 404]], 404);
            }
            if ($r->method() === 'GET' && str_contains($r->url(), 'attendees')) {
                return Http::response(array_intersect_key($events[$id], array_flip(['status', 'attendees'])));
            }
            if ($r->method() === 'PATCH' && isset($r['attendees']) && test()->refuse) {
                return Http::response(['error' => ['code' => 403, 'errors' => [['domain' => 'usageLimits', 'reason' => 'quotaExceeded']]]], 403);
            }
            if ($r->method() === 'PATCH') {
                $events[$id] = array_replace($events[$id], $r->data());
            } elseif ($r->method() === 'DELETE') {
                $events[$id] = ['status' => 'cancelled'] + $events[$id];

                return Http::response('', 204);
            }

            return Http::response($one($events[$id]));
        },
    ]);

    return $events;
}

function changesBook($test, string $start): Appointment
{
    return bookingIn($test->ws, fn () => app(BookAppointment::class)->handle($test->ws, $test->service, CarbonImmutable::parse($start), $test->laura->id, $test->contact->id))->refresh();
}

/** La persona cambia el evento en su calendario. */
function changesEdit($test, Appointment $a, array $change): void
{
    $id = (string) $a->external_calendar_event_id;
    $test->calendar[$id] = array_replace($test->calendar[$id], $change);
}

/** @return array{start: array{dateTime: string}, end: array{dateTime: string}} */
function changesAt(string $start, int $min = 60): array
{
    return ['start' => ['dateTime' => $start], 'end' => ['dateTime' => CarbonImmutable::parse($start)->addMinutes($min)->toIso8601ZuluString()]];
}

function changesCheck($test): void
{
    $test->artisan('igr:bookings:calendar-changes')->assertSuccessful();
}

/** @return list<array<string, mixed>> */
function changesList($test): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/bookings/calendar-changes")->assertOk()->json('data');
}

it('pregunta en la agenda si la persona movió la cita, sin cambiarla ni escribirle al cliente', function () {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    $other = changesBook($this, '2026-12-02T15:00:00Z');
    expect($a->calendar_start_at?->toIso8601ZuluString())->toBe('2026-12-01T15:00:00Z');
    $this->fake->dispatched = [];
    changesCheck($this);
    expect(changesList($this))->toBe([]);

    changesEdit($this, $a, changesAt('2026-12-03T14:30:00-05:00'));
    changesCheck($this);

    expect($a->refresh())->status->toBe('booked')->and($a->starts_at->toIso8601ZuluString())->toBe('2026-12-01T15:00:00Z')
        ->and($this->fake->dispatched)->toBe([])->and($other->refresh()->calendar_change)->toBeNull();
    $rows = changesList($this);
    expect($rows)->toHaveCount(1)->and($rows[0]['id'])->toBe($a->publicId())
        ->and($rows[0]['calendar_change'])->toMatchArray(['kind' => 'moved', 'start' => '2026-12-03T19:30:00Z', 'end' => '2026-12-03T20:30:00Z', 'new_link' => false]);
    // Le avisa a quien la atiende y al dueño, una sola vez aunque se siga revisando.
    changesCheck($this);
    Mail::assertSent(TeamNoticeMail::class, fn (TeamNoticeMail $m) => $m->hasTo('laura@clinica.co') && $m->title === '¿Muevo la cita de Ana Ruiz?');
    expect(Mail::sent(TeamNoticeMail::class, fn (TeamNoticeMail $m) => $m->hasTo('laura@clinica.co') && str_starts_with($m->title, '¿Muevo')))->toHaveCount(1);
    // De su calendario solo se leen el ID y las horas.
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/events?') && $r['fields'] === 'items(id,status,start,end),nextPageToken');

    // La devolvió a su hora: ya no hay nada que preguntar.
    changesEdit($this, $a, changesAt('2026-12-01T15:00:00Z'));
    changesCheck($this);
    expect(changesList($this))->toBe([]);
});

it('«Moverla y avisar» la lleva a la hora del calendario y le avisa al cliente', function () {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    changesEdit($this, $a, changesAt('2026-12-01T16:00:00Z'));
    changesCheck($this);
    $this->fake->dispatched = [];

    // Su propio evento ya ocupa esa hora en Google: no cuenta como otro compromiso.
    $this->actingAs($this->owner)->postJson("{$this->api}/bookings/appointments/{$a->publicId()}/reschedule", ['start' => changesList($this)[0]['calendar_change']['start'], 'other_time' => true])
        ->assertOk()->assertJsonPath('starts_at', '2026-12-01T16:00:00Z')->assertJsonPath('calendar_change', null);
    expect($this->fake->dispatched)->not->toBe([])->and($a->refresh()->calendar_start_at?->toIso8601ZuluString())->toBe('2026-12-01T16:00:00Z');
    changesCheck($this);
    expect(changesList($this))->toBe([]);
});

it('«Dejarla como está» devuelve el evento a su hora y no le escribe al cliente', function (array $edit, string $kind) {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    changesEdit($this, $a, $edit);
    changesCheck($this);
    expect(changesList($this)[0]['calendar_change']['kind'])->toBe($kind);
    // Mientras nadie decide, nada en segundo plano borra lo que hizo la persona.
    bookingIn($this->ws, fn () => app(CalendarSwitch::class)->arrive($this->laura->refresh()));
    expect(array_intersect_key($this->calendar[$a->external_calendar_event_id], $edit))->toBe($edit);
    $this->fake->dispatched = [];

    $this->actingAs($this->owner)->postJson("{$this->api}/bookings/appointments/{$a->publicId()}/calendar-keep")->assertOk()->assertJsonPath('calendar_change', null);

    $event = $this->calendar[$a->refresh()->external_calendar_event_id];
    expect($event['start']['dateTime'])->toBe('2026-12-01T15:00:00Z')->and($event['status'])->toBe('confirmed')
        ->and($a->status)->toBe('booked')->and($this->fake->dispatched)->toBe([])
        ->and(AuditLog::query()->where('action', 'appointment.calendar_kept')->count())->toBe(1);
    changesCheck($this);
    expect(changesList($this))->toBe([]);
    $this->actingAs($this->owner)->postJson("{$this->api}/bookings/appointments/{$a->publicId()}/calendar-keep")->assertNotFound();
})->with([
    'movida' => [changesAt('2026-12-04T15:00:00Z'), 'moved'],
    'borrada' => [['status' => 'cancelled'], 'deleted'],
]);

it('encuentra la que se movió lejos y la que se borró del todo, y no pregunta por la que quedó de todo el día', function () {
    $far = changesBook($this, '2026-12-01T15:00:00Z');
    $gone = changesBook($this, '2026-12-01T17:00:00Z');
    $day = changesBook($this, '2026-12-01T19:00:00Z');
    changesEdit($this, $far, changesAt('2027-02-01T15:00:00Z'));
    unset($this->calendar[$gone->external_calendar_event_id]);
    changesEdit($this, $day, ['start' => ['date' => '2026-12-02'], 'end' => ['date' => '2026-12-03']]);
    changesCheck($this);

    expect($far->refresh()->calendar_change)->toMatchArray(['kind' => 'moved', 'start' => '2027-02-01T15:00:00Z'])
        ->and($gone->refresh()->calendar_change)->toMatchArray(['kind' => 'deleted', 'start' => null])
        ->and($day->refresh()->calendar_change)->toBeNull();
    Mail::assertSent(TeamNoticeMail::class, fn (TeamNoticeMail $m) => $m->title === '¿Cancelo la cita de Ana Ruiz?' && str_contains((string) $m->body, 'ya no está en el calendario de Laura Gómez'));
});

it('si la que cambió es la cita y no llegó al calendario, la vuelve a copiar en vez de preguntar', function () {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    // La cita se movió aquí y Google no respondió: el evento sigue a la hora de antes.
    bookingIn($this->ws, fn () => $a->forceFill(['starts_at' => '2026-12-01 17:00:00', 'ends_at' => '2026-12-01 18:00:00'])->save());
    changesCheck($this);
    expect($this->calendar[$a->external_calendar_event_id]['start']['dateTime'])->toBe('2026-12-01T15:00:00Z');
    $this->travel(15)->minutes();
    changesCheck($this);
    expect($this->calendar[$a->external_calendar_event_id]['start']['dateTime'])->toBe('2026-12-01T17:00:00Z')
        ->and($a->refresh()->calendar_change)->toBeNull();
});

it('las citas de antes de actualizar que ya no coincidían salen en la agenda sin mandar avisos', function () {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    DB::table('appointments')->where('id', $a->id)->update(['calendar_start_at' => null, 'updated_at' => now()->subDays(3)]);
    changesEdit($this, $a, changesAt('2026-12-01T16:00:00Z'));
    changesCheck($this);
    expect(changesList($this))->toHaveCount(1);
    Mail::assertNotSent(TeamNoticeMail::class, fn (TeamNoticeMail $m) => str_starts_with($m->title, '¿Muevo'));
});

it('sin respuesta, la cita no se da por perdida sola; cancelarla cierra la pregunta', function () {
    $a = changesBook($this, '2026-11-30T15:00:00Z');
    $b = changesBook($this, '2026-12-02T15:00:00Z');
    changesEdit($this, $a, changesAt('2026-12-01T15:00:00Z'));
    changesEdit($this, $b, ['status' => 'cancelled']);
    changesCheck($this);
    $this->artisan('igr:bookings:tick', ['--now' => '2026-11-30T17:00:00Z'])->assertSuccessful();
    expect($a->refresh()->status)->toBe('booked');
    $this->actingAs($this->owner)->postJson("{$this->api}/bookings/appointments/{$b->publicId()}/cancel")->assertOk();
    expect($b->refresh())->status->toBe('cancelled')->calendar_change->toBeNull()
        ->and(collect(changesList($this))->pluck('id')->all())->toBe([$a->publicId()]);
});

it('si el calendario no responde o hay que reconectarlo, no pregunta nada', function () {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    Http::swap(new Factory(app('events')));
    Http::fake(['*/calendars/primary/events*' => Http::response(['error' => ['code' => 503]], 503)]);
    changesCheck($this);
    expect($a->refresh()->calendar_change)->toBeNull();
    bookingIn($this->ws, fn () => $this->laura->forceFill(['calendar' => ['reconnect' => true] + (array) $this->laura->calendar])->save());
    Http::swap(new Factory(app('events')));
    Http::fake();
    changesCheck($this);
    Http::assertNothingSent();
});

it('en Outlook también: lee solo ID y horas en UTC, y si borró la que tenía Teams, dejarla le da otro enlace al cliente', function () {
    $connection = OAuthConnection::withoutWorkspaceScope()->forceCreate(['workspace_id' => $this->ws->id, 'provider' => 'microsoft', 'subject' => 'staff:'.$this->laura->id,
        'external_id' => 'oid-1', 'status' => OAuthConnection::ACTIVE, 'credentials' => ['access_token' => 'ms', 'refresh_token' => 'rt'], 'expires_at' => now()->addDays(30)]);
    bookingIn($this->ws, fn () => $this->laura->forceFill(['calendar' => ['provider' => 'microsoft', 'connection_id' => $connection->id, 'teams' => true, 'connected_at' => now()->subMonth()->toIso8601String()]])->save());
    bookingIn($this->ws, fn () => $this->service->forceFill(['location' => 'online', 'location_detail' => null, 'meeting_provider' => 'teams'])->save());
    $n = 0;
    $view = [];
    Http::swap(new Factory(app('events')));
    Http::fake([
        'graph.ms.test/v1.0/me/calendarView*' => function () use (&$view) {
            return Http::response(['value' => $view]);
        },
        'graph.ms.test/v1.0/me/events' => function () use (&$n) {
            $n++;

            return Http::response(['id' => "AAMk{$n}=", 'isOnlineMeeting' => true, 'onlineMeeting' => ['joinUrl' => "https://teams.microsoft.com/l/{$n}"]], 201);
        },
        'graph.ms.test/v1.0/me/events/*' => Http::response(['error' => ['code' => 'ErrorItemNotFound']], 404),
    ]);
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    expect($a->external_calendar_event_id)->toBe('AAMk1=')->and($a->meeting_url)->toBe('https://teams.microsoft.com/l/1');

    $graph = fn (string $at) => ['dateTime' => $at.'.0000000', 'timeZone' => 'UTC'];
    $view = [['id' => 'AAMk1=', 'start' => $graph('2026-12-01T16:00:00'), 'end' => $graph('2026-12-01T17:00:00'), 'isAllDay' => false, 'isCancelled' => false]];
    changesCheck($this);
    expect($a->refresh()->calendar_change)->toMatchArray(['kind' => 'moved', 'start' => '2026-12-01T16:00:00Z']);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/me/calendarView') && str_contains(urldecode($r->url()), '$select=id,start,end,isAllDay,isCancelled') && $r->hasHeader('Prefer', 'outlook.timezone="UTC"'));

    $view = [];
    changesCheck($this);
    expect(changesList($this)[0]['calendar_change'])->toMatchArray(['kind' => 'deleted', 'new_link' => true]);
    $this->fake->dispatched = [];
    $this->actingAs($this->owner)->postJson("{$this->api}/bookings/appointments/{$a->publicId()}/calendar-keep")->assertOk();
    expect($a->refresh())->external_calendar_event_id->toBe('AAMk2=')->meeting_url->toBe('https://teams.microsoft.com/l/2')
        ->and($this->fake->dispatched)->not->toBe([]);
});

it('cada quien decide solo sobre las citas que ve', function () {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    changesEdit($this, $a, changesAt('2026-12-01T16:00:00Z'));
    changesCheck($this);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson("{$this->api}/bookings/calendar-changes")->assertOk()->assertJsonPath('data', []);
    $this->actingAs($agent)->postJson("{$this->api}/bookings/appointments/{$a->publicId()}/calendar-keep")->assertNotFound();
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other, 'Otro');
    $this->actingAs($other)->getJson('/api/w/'.$otherWs->publicId().'/bookings/calendar-changes')->assertOk()->assertJsonPath('data', []);
    $this->actingAs($other)->postJson('/api/w/'.$otherWs->publicId()."/bookings/appointments/{$a->publicId()}/calendar-keep")->assertNotFound();
});

it('el evento dice con quién es, cómo contactarlo, quién atiende y la dirección', function () {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    $event = $this->calendar[$a->external_calendar_event_id];
    expect($event['summary'])->toBe('Valoración inicial · Ana Ruiz')->and($event['location'])->toBe('Calle 10 # 20-30, Medellín')
        ->and($event['description'])->toBe("Cita con Clínica Sonrisas\n\nCliente: Ana Ruiz\nTeléfono: {$this->contact->phone}\nCorreo: {$this->contact->email}\nAtiende: {$this->laura->name}\n\n"
            .'Para confirmar, cambiar o cancelar: '.BookingSettings::manageUrl($this->ws, (string) $a->manage_token)."\n"
            ."Si eres del equipo, ábrela en tu agenda: https://growth.test/w/{$this->ws->publicId()}/agenda?cita={$a->publicId()}");
});

it('invita al cliente y a quien atiende, y se enteran si la cita se mueve o se cancela', function () {
    $this->laura->forceFill(['calendar' => ['email' => 'clinica@gmail.com'] + (array) $this->laura->calendar])->save();
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    $event = $this->calendar[$a->external_calendar_event_id];
    expect(array_column($event['attendees'], 'email'))->toBe([$this->contact->email, 'laura@clinica.co'])->and($event['guestsCanSeeOtherGuests'])->toBeFalse()
        ->and($a->calendar_invited_at)->not->toBeNull();
    $notice = DB::table('notice_log')->where('subject_id', $a->id)->where('channel', 'calendar')->get();
    expect($notice)->toHaveCount(1)->and($notice[0]->event)->toBe('invitation')->and($notice[0]->status)->toBe('sent')->and($notice[0]->recipient)->not->toContain((string) $this->contact->email);

    // La persona agrega a alguien a mano y el cliente responde: moverla no los toca.
    changesEdit($this, $a, ['attendees' => [['email' => $this->contact->email, 'responseStatus' => 'accepted'], ['email' => 'laura@clinica.co'], ['email' => 'socio@clinica.co']]]);
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->reschedule($this->ws, $a, CarbonImmutable::parse('2026-12-02T15:00:00Z'), 'staff'));
    expect($this->calendar[$a->external_calendar_event_id]['attendees'])->toHaveCount(3)->and($this->calendar[$a->external_calendar_event_id]['attendees'][0]['responseStatus'])->toBe('accepted');
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && ! isset($r['attendees']) && str_contains($r->url(), 'sendUpdates=all'));
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, $a->refresh(), 'staff'));
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'sendUpdates=all'));
});

it('sin saber de quién es el calendario no invita a quien atiende, y a la dueña de la cuenta tampoco', function () {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    expect(array_column($this->calendar[$a->external_calendar_event_id]['attendees'], 'email'))->toBe([$this->contact->email]);
    $this->laura->forceFill(['calendar' => ['email' => 'Laura@clinica.co'] + (array) $this->laura->calendar])->save();
    $b = changesBook($this, '2026-12-02T15:00:00Z');
    expect(array_column($this->calendar[$b->external_calendar_event_id]['attendees'], 'email'))->toBe([$this->contact->email]);
});

it('si Google no acepta la invitación, la cita queda igual en el calendario y el registro lo dice', function () {
    $this->refuse = true;
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    expect($this->calendar[$a->external_calendar_event_id])->toHaveKey('summary')->not->toHaveKey('attendees')->and($a->calendar_invited_at)->toBeNull()
        ->and(DB::table('notice_log')->where('subject_id', $a->id)->where('channel', 'calendar')->first(['status', 'reason']))->toEqual((object) ['status' => 'skipped', 'reason' => 'calendar_refused']);
});

it('el negocio elige cuánto dice: cambiarlo no le escribe a nadie', function () {
    bookingIn($this->ws, fn () => BookingSettings::save($this->ws, ['calendar_event' => 'service']));
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    $event = fn () => $this->calendar[$a->external_calendar_event_id];
    expect($event()['summary'])->toBe('Valoración inicial')->and($event())->not->toHaveKey('attendees')
        ->and(json_encode($event()))->not->toContain('Ana')->not->toContain('3001234567')->not->toContain((string) $a->manage_token);

    $put = fn (string $value) => $this->actingAs($this->owner)->putJson("{$this->api}/bookings/settings", ['calendar_event' => $value]);
    $put('todo')->assertUnprocessable();
    $put('details')->assertOk()->assertJsonPath('settings.calendar_event', 'details');
    expect($event()['summary'])->toBe('Valoración inicial · Ana Ruiz')->and($event())->not->toHaveKey('attendees')->and($event()['description'])->not->toContain((string) $a->manage_token);
    $put('invite')->assertOk();
    expect($event())->not->toHaveKey('attendees')->and($event()['description'])->toContain((string) $a->manage_token);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'sendUpdates=all'));
    // Las nuevas y las que se mueven sí invitan.
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->reschedule($this->ws, $a->refresh(), CarbonImmutable::parse('2026-12-02T15:00:00Z'), 'staff'));
    expect($event()['attendees'][0]['email'])->toBe($this->contact->email);
});

it('las citas de antes de la 0.80.0 dicen con quién son en la primera revisión, sin invitar a nadie', function () {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    $id = (string) $a->external_calendar_event_id;
    unset($this->calendar[$id]['attendees']);
    changesEdit($this, $a, ['summary' => 'Valoración inicial', 'description' => 'Cita agendada']);
    DB::table('appointments')->where('id', $a->id)->update(['calendar_start_at' => null, 'calendar_invited_at' => null]);
    $before = count(Http::recorded(fn (Request $r) => str_contains($r->url(), 'sendUpdates=all')));
    changesCheck($this);
    changesCheck($this);
    expect($this->calendar[$id]['summary'])->toBe('Valoración inicial · Ana Ruiz')->and($this->calendar[$id])->not->toHaveKey('attendees')
        ->and(count(Http::recorded(fn (Request $r) => str_contains($r->url(), 'sendUpdates=all'))))->toBe($before);
});

it('al borrar los datos de la persona, también salen de Google las citas que ya pasaron', function () {
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    $this->travelTo(CarbonImmutable::parse('2026-12-05T15:00:00Z'));
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->mark($this->ws, $a, 'completed'));
    bookingIn($this->ws, fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact));
    expect($this->calendar[$a->external_calendar_event_id]['status'])->toBe('cancelled');
});

it('en Outlook invita aparte, con la reunión ya creada, y no toca el texto de la cita con Teams', function () {
    $event = ['id' => 'AAMk1', 'isOnlineMeeting' => true, 'onlineMeeting' => ['joinUrl' => 'https://teams.microsoft.com/l/1']];
    Http::swap(new Factory(app('events')));
    Http::fake([
        'graph.ms.test/v1.0/me/calendarView*' => Http::response(['value' => []]),
        'graph.ms.test/v1.0/me/events' => Http::response($event, 201),
        'graph.ms.test/v1.0/me/events/AAMk1*' => fn (Request $r) => Http::response($r->method() === 'GET'
            ? ['isCancelled' => false, 'attendees' => [['emailAddress' => ['address' => 'socio@clinica.co'], 'type' => 'optional']]] : $event),
    ]);
    $connection = OAuthConnection::withoutWorkspaceScope()->forceCreate(['workspace_id' => $this->ws->id, 'provider' => 'microsoft', 'subject' => 'staff:'.$this->laura->id, 'account_name' => 'clinica@outlook.com',
        'external_id' => 'oid-1', 'status' => OAuthConnection::ACTIVE, 'credentials' => ['access_token' => 'ms', 'refresh_token' => 'rt'], 'expires_at' => now()->addDays(30)]);
    bookingIn($this->ws, fn () => $this->laura->forceFill(['calendar' => ['provider' => 'microsoft', 'connection_id' => $connection->id, 'teams' => true, 'connected_at' => now()->subMonth()->toIso8601String()]])->save());
    bookingIn($this->ws, fn () => $this->service->forceFill(['location' => 'online', 'location_detail' => null, 'meeting_provider' => 'teams'])->save());
    $a = changesBook($this, '2026-12-01T15:00:00Z');
    expect($a->meeting_url)->toBe('https://teams.microsoft.com/l/1')->and($a->calendar_invited_at)->not->toBeNull();
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/me/events') && ! isset($r['attendees']) && $r['hideAttendees'] === true
        && str_contains((string) $r['body']['content'], 'Cliente: Ana Ruiz'));
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && array_keys($r->data()) === ['attendees']
        && array_map(fn (array $g) => $g['emailAddress']['address'], $r['attendees']) === ['socio@clinica.co', $this->contact->email, 'laura@clinica.co']);
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->reschedule($this->ws, $a, CarbonImmutable::parse('2026-12-02T15:00:00Z'), 'staff'));
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['start']) && ! isset($r['body']) && ! isset($r['attendees']));
});
