<?php

use App\Domain\Bookings\Actions\AppointmentCalendar;
use App\Domain\Bookings\Actions\BookAppointment;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Calendars\MeetingLinks;
use App\Domain\Bookings\Google\BusyTimes;
use App\Domain\Bookings\Google\GoogleCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Connections\Support\ConnectionFixtures;
use Tests\Feature\Connections\Support\GoogleScopes;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Google Meet y Microsoft Teams en la agenda (0.60.0, M18): un servicio en línea pide la reunión, el calendario de
 * quien atiende la crea con el evento (Meet con Google Calendar, Teams con Outlook de Microsoft 365) y el enlace va
 * en la cita, en la confirmación y en el panel. Si no se puede, la cita queda igual y el panel dice por qué.
 */

uses(ConnectionFixtures::class);

const MEETING_TEAMS_URL = 'https://teams.microsoft.com/l/meetup-join/19%3ameeting_abc%40thread.v2/0';
const MEETING_MEET_URL = 'https://meet.google.com/abc-defg-hij';

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $this->setUpConnections();
    config([
        'igr-connections.microsoft.client_id' => '0f8fad5b-d9cb-469f-a165-70867728950e',
        'igr-connections.microsoft.client_secret' => 'ms-secret',
        'igr-connections.microsoft.tenant' => 'common',
        'igr-connections.microsoft.login_url' => 'https://login.ms.test',
        'igr-connections.microsoft.graph_url' => 'https://graph.ms.test/v1.0',
    ]);
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $this->connectedSite($this->ws);
    $this->fake = FakeMessageDispatcher::install();
    bookingFakeLeads();
    bookingHours($this->ws);
    $this->contact = bookingContact($this->ws);
});

/** id_token de Microsoft de prueba (el `oid` y el correo de la cuenta de trabajo). */
function meetingIdToken(string $email): string
{
    $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');

    return $b64('{"alg":"none"}').'.'.$b64((string) json_encode(['oid' => 'ms-oid-7', 'preferred_username' => $email, 'tid' => 'tenant-1'])).'.firma';
}

/**
 * Conecta el calendario de Microsoft de la persona por el flujo común; devuelve la URL a la que volvió el panel.
 *
 * @param  array<string, mixed>|int  $calendar  respuesta de `GET /me/calendar` (o su código de error)
 * @param  array<string, mixed>  $graph  más respuestas de Graph para lo que sigue
 */
function meetingConnectMicrosoft($test, BookingStaff $staff, array|int $calendar = ['allowedOnlineMeetingProviders' => ['teamsForBusiness']], array $graph = []): string
{
    $url = (string) $test->actingAs($test->owner)->postJson("{$test->api}/bookings/staff/{$staff->publicId()}/calendar/microsoft")->assertOk()->json('url');
    $test->refake($graph + [
        'login.ms.test/common/oauth2/v2.0/token' => Http::response(['access_token' => 'eyJ.ms', 'refresh_token' => 'rt-ms', 'expires_in' => 3599, 'token_type' => 'Bearer',
            'scope' => 'openid email offline_access https://graph.microsoft.com/User.Read https://graph.microsoft.com/Calendars.ReadWrite',
            'id_token' => meetingIdToken('laura@clinica.co')]),
        'graph.ms.test/v1.0/me/calendar?*' => is_int($calendar) ? Http::response(['error' => ['code' => 'x']], $calendar) : Http::response($calendar),
    ]);

    return (string) $test->actingAs($test->owner)->get('/oauth/microsoft/callback?'.http_build_query(['state' => $test->urlQuery($url)['state'], 'code' => 'M.R3_BAY']))->headers->get('Location');
}

function meetingBook($test, BookingService $service, string $startUtc, string $staffId): Appointment
{
    return bookingIn($test->ws, fn () => app(BookAppointment::class)->handle($test->ws, $service, CarbonImmutable::parse($startUtc), $staffId, $test->contact->id));
}

function meetingStaff($test, string $id): BookingStaff
{
    return bookingIn($test->ws, fn () => BookingStaff::query()->findOrFail($id));
}

/** @return list<OutboundMessage> los avisos de la cita que salieron */
function meetingNotices($test): array
{
    return array_values(array_filter($test->fake->dispatched, fn (OutboundMessage $m) => isset($m->context['cita'])));
}

it('conecta el calendario de Outlook con la app de Microsoft de la plataforma y sabe si tiene Teams', function () {
    $laura = bookingStaff($this->ws);
    $url = (string) $this->actingAs($this->owner)->postJson("{$this->api}/bookings/staff/{$laura->publicId()}/calendar/microsoft")->assertOk()->json('url');
    expect($url)->toStartWith('https://login.ms.test/common/oauth2/v2.0/authorize?');
    $q = $this->urlQuery($url);
    expect($q)->toMatchArray(['client_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'redirect_uri' => 'https://growth.test/oauth/microsoft/callback',
        'response_type' => 'code', 'code_challenge_method' => 'S256', 'prompt' => 'select_account'])
        ->and(explode(' ', $q['scope']))->toContain('offline_access', 'Calendars.ReadWrite');

    expect(meetingConnectMicrosoft($this, $laura))->toBe("https://growth.test/w/{$this->ws->publicId()}/agenda?pestana=personas&microsoft=ok");
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/oauth2/v2.0/token') && $r['grant_type'] === 'authorization_code'
        && $r['client_secret'] === 'ms-secret' && is_string($r['code_verifier']) && $r['code_verifier'] !== '');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/me/calendar?') && $r->hasHeader('Authorization', 'Bearer eyJ.ms'));

    $connection = OAuthConnection::withoutWorkspaceScope()->where('subject', 'staff:'.$laura->id)->firstOrFail();
    expect($connection->provider->value)->toBe('microsoft')->and($connection->external_id)->toBe('ms-oid-7')
        ->and($connection->scopes)->toContain('Calendars.ReadWrite', 'offline_access');
    $laura = meetingStaff($this, $laura->id);
    expect($laura->calendarProvider())->toBe('microsoft')
        ->and($laura->calendar)->toMatchArray(['provider' => 'microsoft', 'connection_id' => $connection->id, 'email' => 'laura@clinica.co', 'teams' => true])
        ->and($laura->calendar)->not->toHaveKey('refresh_token');

    $overview = $this->actingAs($this->owner)->getJson("{$this->api}/bookings")->assertOk();
    expect($overview->json('calendars'))->toBe(['google' => true, 'microsoft' => true])
        ->and(collect($overview->json('staff'))->firstWhere('id', $laura->publicId()))
        ->toMatchArray(['calendar_connected' => true, 'calendar_provider' => 'microsoft', 'calendar_email' => 'laura@clinica.co', 'teams' => true]);
    // Microsoft es solo de la agenda: no aparece en Conexiones.
    expect(collect($this->actingAs($this->owner)->getJson("{$this->api}/connections")->json('providers'))->pluck('key'))->not->toContain('microsoft');

    // Lo ocupado de Outlook cuenta al ofrecer horarios (en UTC, sin los cancelados ni los libres).
    $this->refake(['graph.ms.test/v1.0/me/calendarView*' => Http::response(['value' => [
        ['start' => ['dateTime' => '2026-12-01T15:00:00.0000000', 'timeZone' => 'UTC'], 'end' => ['dateTime' => '2026-12-01T16:00:00.0000000', 'timeZone' => 'UTC'], 'showAs' => 'busy', 'isCancelled' => false],
        ['start' => ['dateTime' => '2026-12-01T17:00:00.0000000', 'timeZone' => 'UTC'], 'end' => ['dateTime' => '2026-12-01T18:00:00.0000000', 'timeZone' => 'UTC'], 'showAs' => 'free', 'isCancelled' => false],
        ['start' => ['dateTime' => '2026-12-01T19:00:00.0000000', 'timeZone' => 'UTC'], 'end' => ['dateTime' => '2026-12-01T20:00:00.0000000', 'timeZone' => 'UTC'], 'showAs' => 'busy', 'isCancelled' => true],
    ]])]);
    $busy = bookingIn($this->ws, fn () => app(BusyTimes::class)->forStaff($laura, CarbonImmutable::parse('2026-12-01T00:00:00Z'), CarbonImmutable::parse('2026-12-02T00:00:00Z')));
    expect($busy)->toHaveCount(1)->and($busy[0][0]->toIso8601ZuluString())->toBe('2026-12-01T15:00:00Z');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/me/calendarView?') && $r->hasHeader('Prefer', 'outlook.timezone="UTC"'));

    // Quitarlo desde la agenda desconecta la conexión.
    $this->actingAs($this->owner)->deleteJson("{$this->api}/bookings/staff/{$laura->publicId()}/calendar")->assertOk()
        ->assertJson(['calendar_connected' => false, 'calendar_provider' => null]);
    expect($connection->fresh()?->status)->toBe('revoked');
});

it('una persona tiene un solo calendario: conectar Outlook desconecta el de Google', function () {
    $laura = bookingStaff($this->ws);
    $url = (string) $this->actingAs($this->owner)->postJson("{$this->api}/bookings/staff/{$laura->publicId()}/calendar/google")->assertOk()->json('url');
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.cal', 'refresh_token' => 'rt-cal', 'expires_in' => 3599,
        'scope' => GoogleScopes::CALENDAR, 'id_token' => $this->idToken('laura@gmail.com')])]);
    $this->actingAs($this->owner)->get('/oauth/google/callback?'.http_build_query(['state' => $this->urlQuery($url)['state'], 'code' => '4/cal']))
        ->assertRedirect("https://growth.test/w/{$this->ws->publicId()}/agenda?pestana=personas&google=ok");
    $google = OAuthConnection::withoutWorkspaceScope()->where('provider', 'google')->where('subject', 'staff:'.$laura->id)->firstOrFail();
    expect(meetingStaff($this, $laura->id)->calendarProvider())->toBe('google');

    meetingConnectMicrosoft($this, $laura, graph: ['oauth2.googleapis.com/revoke' => Http::response([])]);
    expect($google->fresh()?->status)->toBe('revoked')->and(meetingStaff($this, $laura->id)->calendarProvider())->toBe('microsoft');
});

it('la cita de un servicio con Teams lleva su reunión en la confirmación y en el panel', function () {
    $service = bookingService($this->ws, ['location' => 'online', 'meeting_provider' => 'teams']);
    $laura = bookingStaff($this->ws);
    meetingConnectMicrosoft($this, $laura, graph: [
        'graph.ms.test/v1.0/me/calendarView*' => Http::response(['value' => []]),
        'graph.ms.test/v1.0/me/events' => Http::response(['id' => 'AAMk1', 'isOnlineMeeting' => true, 'onlineMeeting' => ['joinUrl' => MEETING_TEAMS_URL]], 201),
        'graph.ms.test/v1.0/me/events/AAMk1*' => fn (Request $r) => $r->method() === 'DELETE' ? Http::response(null, 204) : Http::response(['id' => 'AAMk1', 'isOnlineMeeting' => true]),
    ]);
    $this->fake->dispatched = [];

    $a = meetingBook($this, $service, '2026-11-30T15:00:00Z', $laura->id)->refresh();
    expect($a->external_calendar_event_id)->toBe('AAMk1')->and($a->meeting_url)->toBe(MEETING_TEAMS_URL)->and($a->meeting_provider)->toBe('teams')
        ->and((string) DB::table('appointments')->where('id', $a->id)->value('meeting_url'))->not->toContain('teams.microsoft.com');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/me/events') && $r['isOnlineMeeting'] === true
        && $r['onlineMeetingProvider'] === 'teamsForBusiness' && $r['subject'] === 'Valoración inicial · Ana Ruiz' && str_starts_with((string) $r['transactionId'], 'igr-')
        && $r['start'] === ['dateTime' => '2026-11-30T15:00:00', 'timeZone' => 'UTC'] && ! isset($r['attendees']) && $r['hideAttendees'] === true
        && $r->hasHeader('Authorization', 'Bearer eyJ.ms'));

    // La confirmación ya sale con el enlace de Teams.
    $notices = meetingNotices($this);
    expect($notices)->not->toBe([])
        ->and($notices[0]->context['cita'])->toMatchArray(['reunion' => MEETING_TEAMS_URL, 'lugar' => 'en línea por Microsoft Teams']);

    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/bookings/appointments/{$a->publicId()}")->assertOk();
    expect($detail->json('meeting'))->toBe(['url' => MEETING_TEAMS_URL, 'provider' => 'teams'])
        ->and($detail->json('meeting_issue'))->toBeNull()->and($detail->json('location_detail'))->toBe(MEETING_TEAMS_URL);

    // Moverla actualiza el mismo evento sin crear otra reunión; cancelarla lo borra.
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->reschedule($this->ws, $a, CarbonImmutable::parse('2026-11-30T16:00:00Z'), 'staff'));
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/me/events/AAMk1') && ! isset($r['isOnlineMeeting'])
        && ($r['start']['dateTime'] ?? '') === '2026-11-30T16:00:00');
    expect($a->refresh()->meeting_url)->toBe(MEETING_TEAMS_URL);
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, $a->refresh(), 'staff'));
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/me/events/AAMk1'));
    expect($a->refresh()->external_calendar_event_id)->toBeNull();
});

it('si Graph crea la reunión un instante después, la pide otra vez antes de confirmar', function () {
    $service = bookingService($this->ws, ['location' => 'online', 'meeting_provider' => 'teams']);
    $laura = bookingStaff($this->ws);
    meetingConnectMicrosoft($this, $laura, graph: [
        'graph.ms.test/v1.0/me/calendarView*' => Http::response(['value' => []]),
        'graph.ms.test/v1.0/me/events' => Http::response(['id' => 'AAMk9', 'isOnlineMeeting' => true, 'onlineMeeting' => null], 201),
        'graph.ms.test/v1.0/me/events/AAMk9*' => Http::response(['id' => 'AAMk9', 'isOnlineMeeting' => true, 'onlineMeeting' => ['joinUrl' => MEETING_TEAMS_URL]]),
    ]);

    $a = meetingBook($this, $service, '2026-11-30T15:00:00Z', $laura->id)->refresh();
    expect($a->meeting_url)->toBe(MEETING_TEAMS_URL);
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/me/events/AAMk9?') && str_contains(urldecode($r->url()), 'onlineMeeting'));
});

it('una cuenta de Microsoft sin Teams agenda igual, sin reunión, y la agenda lo dice', function () {
    $service = bookingService($this->ws, ['location' => 'online', 'meeting_provider' => 'teams', 'location_detail' => 'https://zoom.us/j/123']);
    $laura = bookingStaff($this->ws);
    $creates = 0;
    // No se pudo saber al conectar si tiene Teams: se intenta y Graph lo rechaza.
    meetingConnectMicrosoft($this, $laura, 503, [
        'graph.ms.test/v1.0/me/calendarView*' => Http::response(['value' => []]),
        'graph.ms.test/v1.0/me/events' => function (Request $r) use (&$creates) {
            if (($r['isOnlineMeeting'] ?? false) === true) {
                return Http::response(['error' => ['code' => 'ErrorInvalidRequest', 'message' => 'Online meeting is not allowed for this account.']], 400);
            }
            $creates++;

            return Http::response(['id' => 'AAMk'.$creates], 201);
        },
        // El evento ya no está en su calendario: se crea otro.
        'graph.ms.test/v1.0/me/events/AAMk1*' => Http::response(['error' => ['code' => 'ErrorItemNotFound']], 404),
        'graph.ms.test/v1.0/me/events/AAMk2*' => Http::response(['id' => 'AAMk2']),
    ]);
    expect(meetingStaff($this, $laura->id)->calendar)->not->toHaveKey('teams');
    $this->fake->dispatched = [];

    $a = meetingBook($this, $service, '2026-11-30T15:00:00Z', $laura->id)->refresh();
    expect($a->external_calendar_event_id)->toBe('AAMk1')->and($a->meeting_url)->toBeNull()
        ->and(meetingStaff($this, $laura->id)->calendar['teams'] ?? null)->toBeFalse();
    // La confirmación lleva el enlace fijo del servicio.
    expect(meetingNotices($this)[0]->context['cita'])->toMatchArray(['reunion' => '', 'lugar' => 'en línea']);

    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/bookings/appointments/{$a->publicId()}")->assertOk();
    expect($detail->json('meeting'))->toBeNull()->and($detail->json('meeting_issue'))->toBe('teams_unavailable')
        ->and($detail->json('location_detail'))->toBe('https://zoom.us/j/123');
    expect(collect($this->actingAs($this->owner)->getJson("{$this->api}/bookings")->json('staff'))->firstWhere('id', $laura->publicId())['teams'])->toBeFalse();

    // Ya se sabe que no tiene Teams: al moverla no se vuelve a intentar, y como el evento ya no está se crea otro.
    $before = count(Http::recorded(fn (Request $r) => ($r['isOnlineMeeting'] ?? false) === true));
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->reschedule($this->ws, $a, CarbonImmutable::parse('2026-11-30T16:00:00Z'), 'staff'));
    expect(count(Http::recorded(fn (Request $r) => ($r['isOnlineMeeting'] ?? false) === true)))->toBe($before)
        ->and($a->refresh()->external_calendar_event_id)->toBe('AAMk2');
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/me/events/AAMk1'));
});

it('la cita de un servicio con Google Meet lleva su reunión, y sin Meet se agenda igual', function () {
    config(['igr-bookings.google.client_id' => 'cid', 'igr-bookings.google.client_secret' => 'secret']);
    $meet = bookingService($this->ws, ['location' => 'online', 'meeting_provider' => 'google_meet']);
    $laura = bookingStaff($this->ws, ['calendar' => ['access_token' => 'tok', 'refresh_token' => 'ref', 'expires_at' => now()->getTimestamp() + 3600, 'calendar_id' => 'primary']]);
    Http::fake([
        'www.googleapis.com/calendar/v3/freeBusy' => Http::response(['calendars' => ['primary' => ['busy' => []]]]),
        'www.googleapis.com/calendar/v3/calendars/primary/events?conferenceDataVersion=1' => Http::response(['id' => 'evtMeet', 'hangoutLink' => MEETING_MEET_URL,
            'conferenceData' => ['entryPoints' => [['entryPointType' => 'video', 'uri' => MEETING_MEET_URL]]]]),
        'www.googleapis.com/calendar/v3/calendars/primary/events*' => Http::response(['id' => 'evtMeet']),
    ]);

    $a = meetingBook($this, $meet, '2026-11-30T15:00:00Z', $laura->id)->refresh();
    expect($a->external_calendar_event_id)->toBe('evtMeet')->and($a->meeting_url)->toBe(MEETING_MEET_URL)->and($a->meeting_provider)->toBe('google_meet');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/events?conferenceDataVersion=1')
        && $r['conferenceData']['createRequest']['conferenceSolutionKey']['type'] === 'hangoutsMeet'
        && $r['conferenceData']['createRequest']['requestId'] === GoogleCalendar::meetRequestId($a, $laura));
    expect(meetingNotices($this)[0]->context['cita'])->toMatchArray(['reunion' => MEETING_MEET_URL, 'lugar' => 'en línea por Google Meet']);

    // La cuenta no deja crear reuniones de Meet: el evento va sin ella y la cita sale con el enlace fijo.
    $fixed = bookingService($this->ws, ['name' => 'Seguimiento', 'slug' => 'seguimiento', 'location' => 'online', 'meeting_provider' => 'google_meet',
        'location_detail' => 'https://meet.example.com/sala']);
    $this->refake([
        'www.googleapis.com/calendar/v3/freeBusy' => Http::response(['calendars' => ['primary' => ['busy' => []]]]),
        'www.googleapis.com/calendar/v3/calendars/primary/events?conferenceDataVersion=1' => Http::response(['error' => ['code' => 400, 'message' => 'Invalid conference type value.']], 400),
        'www.googleapis.com/calendar/v3/calendars/primary/events' => Http::response(['id' => 'evtSolo']),
        'www.googleapis.com/calendar/v3/calendars/primary/events/*' => Http::response(['id' => 'evtSolo']),
    ]);
    $this->fake->dispatched = [];
    $b = meetingBook($this, $fixed, '2026-12-01T15:00:00Z', $laura->id)->refresh();
    expect($b->external_calendar_event_id)->toBe('evtSolo')->and($b->meeting_url)->toBeNull();
    expect(meetingNotices($this)[0]->context['cita'])->toMatchArray(['reunion' => '', 'lugar' => 'en línea'])
        ->and((string) meetingNotices($this)[0]->context['text'])->toContain('https://meet.example.com/sala');
    expect($this->actingAs($this->owner)->getJson("{$this->api}/bookings/appointments/{$b->publicId()}")->json('location_detail'))->toBe('https://meet.example.com/sala');
});

it('Google (0.69.8): un reintento no duplica el evento y la reunión que tarda se lee otra vez', function () {
    config(['igr-bookings.google.client_id' => 'cid', 'igr-bookings.google.client_secret' => 'secret']);
    $meet = bookingService($this->ws, ['location' => 'online', 'meeting_provider' => 'google_meet']);
    $laura = bookingStaff($this->ws, ['calendar' => ['access_token' => 'tok', 'refresh_token' => 'ref', 'expires_at' => now()->getTimestamp() + 3600, 'calendar_id' => 'primary']]);
    // El alta ya existía (la respuesta anterior se perdió): Google responde 409 y se actualiza ese mismo evento.
    Http::fake([
        'www.googleapis.com/calendar/v3/freeBusy' => Http::response(['calendars' => ['primary' => ['busy' => []]]]),
        'www.googleapis.com/calendar/v3/calendars/primary/events*' => fn (Request $r) => $r->method() === 'POST'
            ? Http::response(['error' => ['code' => 409, 'message' => 'The requested identifier already exists.']], 409)
            : Http::response(['id' => basename((string) parse_url($r->url(), PHP_URL_PATH)), 'hangoutLink' => MEETING_MEET_URL]),
    ]);
    $a = meetingBook($this, $meet, '2026-11-30T15:00:00Z', $laura->id)->refresh();
    $id = GoogleCalendar::eventId($a, $laura);
    expect($id)->toMatch('/^[0-9a-v]{5,1024}$/')
        ->and($a->external_calendar_event_id)->toBe($id)->and($a->meeting_url)->toBe(MEETING_MEET_URL);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/events')
        && ($r->data()['id'] ?? null) === $id && ($r->data()['status'] ?? null) === 'confirmed');
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains($r->url(), '/events/'.$id.'?conferenceDataVersion=1'));

    // Google responde que la reunión está «pending»: se lee el evento una vez más y la cita sale con el enlace.
    $this->refake([
        'www.googleapis.com/calendar/v3/freeBusy' => Http::response(['calendars' => ['primary' => ['busy' => []]]]),
        'www.googleapis.com/calendar/v3/calendars/primary/events*' => fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['id' => 'evtTarde', 'hangoutLink' => MEETING_MEET_URL])
            : Http::response(['id' => 'evtTarde', 'conferenceData' => ['createRequest' => ['status' => ['statusCode' => 'pending']]]]),
    ]);
    $this->fake->dispatched = [];
    $b = meetingBook($this, $meet, '2026-12-01T15:00:00Z', $laura->id)->refresh();
    expect($b->external_calendar_event_id)->toBe('evtTarde')->and($b->meeting_url)->toBe(MEETING_MEET_URL);
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/events/evtTarde?') && str_contains($r->url(), 'conferenceDataVersion=1'));
    expect(meetingNotices($this)[0]->context['cita'])->toMatchArray(['reunion' => MEETING_MEET_URL]);
});

it('dice por qué una cita no tendría su reunión', function () {
    $meet = bookingService($this->ws, ['location' => 'online', 'meeting_provider' => 'google_meet']);
    $teams = bookingService($this->ws, ['name' => 'Teams', 'slug' => 'teams', 'location' => 'online', 'meeting_provider' => 'teams']);
    $fixed = bookingService($this->ws, ['name' => 'Fijo', 'slug' => 'fijo', 'location' => 'online']);
    $google = bookingStaff($this->ws, ['calendar' => ['provider' => 'google', 'connection_id' => 'con_1']]);
    $outlook = bookingStaff($this->ws, ['calendar' => ['provider' => 'microsoft', 'connection_id' => 'con_2', 'teams' => true]]);
    $noTeams = bookingStaff($this->ws, ['calendar' => ['provider' => 'microsoft', 'connection_id' => 'con_3', 'teams' => false]]);
    $none = bookingStaff($this->ws);

    expect(MeetingLinks::blocker($fixed, null))->toBeNull()
        ->and(MeetingLinks::blocker($meet, null))->toBe('no_staff')
        ->and(MeetingLinks::blocker($meet, $none))->toBe('no_calendar')
        ->and(MeetingLinks::blocker($meet, $outlook))->toBe('other_calendar')
        ->and(MeetingLinks::blocker($teams, $google))->toBe('other_calendar')
        ->and(MeetingLinks::blocker($teams, $noTeams))->toBe('teams_unavailable')
        ->and(MeetingLinks::blocker($meet, $google))->toBeNull()
        ->and(MeetingLinks::blocker($teams, $outlook))->toBeNull();
    // Un servicio presencial nunca pide reunión, aunque haya quedado guardada.
    expect(bookingService($this->ws, ['name' => 'Local', 'slug' => 'local', 'location' => 'onsite', 'meeting_provider' => 'teams'])->meetingProvider())->toBeNull();

    // Sin la app de Microsoft configurada, Teams no se puede crear.
    config(['igr-connections.microsoft.client_id' => '']);
    expect(MeetingLinks::blocker($teams, $outlook))->toBe('no_calendar');
});

it('el servicio guarda la reunión solo si es en línea', function () {
    $base = "{$this->api}/bookings/services";
    $id = (string) $this->actingAs($this->owner)->postJson($base, ['name' => 'Asesoría', 'duration_min' => 30, 'location' => 'online', 'meeting_provider' => 'teams'])
        ->assertSuccessful()->json('id');
    $service = bookingIn($this->ws, fn () => BookingService::findByPublicId($id));
    expect($service?->meeting_provider)->toBe('teams');

    $this->actingAs($this->owner)->patchJson("{$base}/{$id}", ['meeting_provider' => 'zoom'])->assertStatus(422)->assertJsonValidationErrors('meeting_provider');
    $this->actingAs($this->owner)->patchJson("{$base}/{$id}", ['meeting_provider' => 'google_meet'])->assertSuccessful()->assertJson(['meeting_provider' => 'google_meet']);
    // Pasarlo a presencial quita la reunión.
    $this->actingAs($this->owner)->patchJson("{$base}/{$id}", ['location' => 'onsite', 'location_detail' => 'Calle 10 # 20-30'])->assertSuccessful()
        ->assertJson(['meeting_provider' => null]);
    expect(bookingIn($this->ws, fn () => BookingService::findByPublicId($id))?->meeting_provider)->toBeNull();
});

it('sin la app de Microsoft configurada no se ofrece ni se deja conectar', function () {
    config(['igr-connections.microsoft.client_id' => '', 'igr-connections.microsoft.client_secret' => '']);
    $laura = bookingStaff($this->ws);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/bookings")->json('calendars.microsoft'))->toBeFalse();
    $this->actingAs($this->owner)->postJson("{$this->api}/bookings/staff/{$laura->publicId()}/calendar/microsoft")->assertStatus(422)
        ->assertJsonPath('message', 'La conexión con el calendario de Microsoft todavía no está disponible en esta instalación. Escríbenos para activarla.');
    $this->actingAs($this->owner)->postJson("{$this->api}/bookings/staff/{$laura->publicId()}/calendar/zoom")->assertNotFound();
    // Un calendario de Microsoft que ya estaba conectado deja de usarse (no se llama a Graph).
    Http::fake();
    $outlook = bookingStaff($this->ws, ['calendar' => ['provider' => 'microsoft', 'connection_id' => 'con_x', 'teams' => true]]);
    $service = bookingService($this->ws, ['location' => 'online', 'meeting_provider' => 'teams']);
    meetingBook($this, $service, '2026-11-30T15:00:00Z', $outlook->id);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'graph.ms.test'));
});

/*
 * 0.69.7: lo que dice la documentación vigente de Microsoft y no hacíamos.
 */

it('una cuenta de Microsoft sin buzón de Exchange Online no se enlaza y no toca el calendario de antes', function () {
    $laura = bookingStaff($this->ws, ['calendar' => ['provider' => 'google', 'connection_id' => 'con_x', 'email' => 'laura@gmail.com']]);
    $back = meetingConnectMicrosoft($this, $laura, 404);

    expect($back)->toContain('microsoft=error')->toContain('motivo=asset')->toContain('detalle=no_mailbox')
        ->and(OAuthConnection::withoutWorkspaceScope()->where('provider', 'microsoft')->count())->toBe(0)
        ->and(meetingStaff($this, $laura->id)->calendar)->toMatchArray(['provider' => 'google', 'connection_id' => 'con_x']);

    // Con Outlook ya conectado, intentar con otra cuenta sin buzón no daña la conexión que funciona.
    meetingConnectMicrosoft($this, $laura);
    $connection = OAuthConnection::withoutWorkspaceScope()->where('provider', 'microsoft')->where('subject', 'staff:'.$laura->id)->firstOrFail();
    expect(meetingConnectMicrosoft($this, $laura, 404))->toContain('detalle=no_mailbox');
    expect($connection->refresh()->status)->toBe('active')->and($connection->secret('refresh_token'))->toBe('rt-ms')
        ->and(meetingStaff($this, $laura->id)->calendar)->toMatchArray(['provider' => 'microsoft', 'connection_id' => $connection->id]);
});

it('al cambiar de Google a Outlook, las citas futuras dejan el evento de Google y se copian al calendario nuevo', function () {
    $service = bookingService($this->ws);
    $laura = bookingStaff($this->ws, ['calendar' => ['provider' => 'google', 'connection_id' => 'con_x', 'email' => 'laura@gmail.com']]);
    $make = fn (string $start, string $status, ?string $event) => bookingIn($this->ws, fn () => Appointment::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $service->id, 'staff_id' => $laura->id,
        'starts_at' => CarbonImmutable::parse($start), 'ends_at' => CarbonImmutable::parse($start)->addMinutes(30), 'status' => $status,
        'channel' => 'page', 'manage_token' => str_repeat('a', 40), 'external_calendar_event_id' => $event,
    ]));
    $future = $make('2026-12-02T15:00:00Z', 'booked', 'google-evt-1');
    $past = $make('2026-11-20T15:00:00Z', 'completed', 'google-evt-0');

    meetingConnectMicrosoft($this, $laura, graph: [
        'graph.ms.test/v1.0/me/events' => Http::response(['id' => 'AAMkNEW'], 201),
    ]);

    expect($future->refresh()->external_calendar_event_id)->toBe('AAMkNEW')
        ->and($past->refresh()->external_calendar_event_id)->toBe('google-evt-0');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'google-evt'));
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/me/events') && $r['subject'] === $service->name.' · Ana Ruiz');
    // Copiar las citas a otro calendario no le escribe a nadie.
    Http::assertNotSent(fn (Request $r) => isset($r['attendees']));
});

it('un ID de otro calendario no deja trabada la cita: Outlook lo da por inexistente y crea el evento', function () {
    $service = bookingService($this->ws);
    $laura = bookingStaff($this->ws);
    meetingConnectMicrosoft($this, $laura, graph: [
        'graph.ms.test/v1.0/me/events/google-evt-9' => Http::response(['error' => ['code' => 'ErrorInvalidIdMalformed', 'message' => 'Id is malformed.']], 400),
        'graph.ms.test/v1.0/me/events' => Http::response(['id' => 'AAMk5'], 201),
    ]);
    $a = bookingIn($this->ws, fn () => Appointment::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $service->id, 'staff_id' => $laura->id,
        'starts_at' => CarbonImmutable::parse('2026-12-02T15:00:00Z'), 'ends_at' => CarbonImmutable::parse('2026-12-02T15:30:00Z'),
        'status' => 'booked', 'channel' => 'page', 'manage_token' => str_repeat('b', 40), 'external_calendar_event_id' => 'google-evt-9',
    ]));

    bookingIn($this->ws, fn () => app(AppointmentCalendar::class)->sync($a));
    expect($a->refresh()->external_calendar_event_id)->toBe('AAMk5');
});

it('si la empresa exige la aprobación de un administrador, la agenda lo dice y da el enlace para aprobar', function () {
    $laura = bookingStaff($this->ws);
    $url = (string) $this->actingAs($this->owner)->postJson("{$this->api}/bookings/staff/{$laura->publicId()}/calendar/microsoft")->assertOk()->json('url');
    $back = (string) $this->actingAs($this->owner)->get('/oauth/microsoft/callback?'.http_build_query([
        'state' => $this->urlQuery($url)['state'], 'error' => 'access_denied',
        'error_description' => 'AADSTS90094: The grant requires admin permission. Trace ID: x Correlation ID: y',
    ]))->headers->get('Location');
    expect($back)->toContain('microsoft=error')->toContain('detalle=admin_consent_required');

    $consent = (string) $this->actingAs($this->owner)->getJson("{$this->api}/bookings")->assertOk()->json('microsoft_admin_consent_url');
    expect($consent)->toStartWith('https://login.ms.test/organizations/v2.0/adminconsent?');
    $q = $this->urlQuery($consent);
    expect($q)->toMatchArray(['client_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'redirect_uri' => 'https://growth.test/oauth/microsoft/callback', 'state' => 'igr_admin_consent'])
        ->and(explode(' ', $q['scope']))->toBe(['https://graph.microsoft.com/User.Read', 'https://graph.microsoft.com/Calendars.ReadWrite']);

    // La vuelta del administrador: una página que no usa la sesión ni guarda nada.
    $ok = $this->get('/oauth/microsoft/callback?admin_consent=True&tenant=11111111-2222-3333-4444-555555555555&scope=x&state=igr_admin_consent')
        ->assertOk()->assertSee('tu empresa aprobó', false);
    expect((string) $ok->headers->get('Cache-Control'))->toContain('no-store');
    $this->get('/oauth/microsoft/callback?admin_consent=True&error=consent_required&error_description=AADSTS65004%3A+User+declined&state=igr_admin_consent')
        ->assertStatus(400)->assertSee('No se aprobó la app');
    $this->get('/oauth/microsoft/callback?error=invalid_request&error_description=AADSTS90008%3A+x&state=igr_admin_consent')
        ->assertStatus(400)->assertSee('AADSTS90008');
    expect(OAuthConnection::withoutWorkspaceScope()->where('provider', 'microsoft')->count())->toBe(0);
});

it('la revisión diaria renueva el token de Microsoft y guarda el refresh token nuevo; un secreto vencido no la vence', function () {
    $laura = bookingStaff($this->ws);
    meetingConnectMicrosoft($this, $laura);
    $connection = OAuthConnection::withoutWorkspaceScope()->where('subject', 'staff:'.$laura->id)->firstOrFail();

    $this->refake(['login.ms.test/common/oauth2/v2.0/token' => Http::response(['access_token' => 'eyJ.ms2', 'refresh_token' => 'rt-ms-2', 'expires_in' => 3599,
        'scope' => 'https://graph.microsoft.com/Calendars.ReadWrite https://graph.microsoft.com/User.Read offline_access'])]);
    $this->artisan('igr:connections:check')->assertSuccessful();
    $connection->refresh();
    expect($connection->secret('refresh_token'))->toBe('rt-ms-2')->and($connection->status)->toBe('active');
    Http::assertSent(fn (Request $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'rt-ms');

    $this->refake(['login.ms.test/common/oauth2/v2.0/token' => Http::response(['error' => 'invalid_client',
        'error_description' => 'AADSTS7000222: The provided client secret keys for app x are expired.'], 401)]);
    $this->artisan('igr:connections:check')->assertSuccessful();
    $connection->refresh();
    expect($connection->status)->toBe('active')->and($connection->secret('refresh_token'))->toBe('rt-ms-2')
        ->and($connection->last_error)->toContain('Certificados y secretos');

    $this->refake(['login.ms.test/common/oauth2/v2.0/token' => Http::response(['error' => 'invalid_grant',
        'error_description' => 'AADSTS700082: The refresh token has expired due to inactivity.'], 400)]);
    $this->artisan('igr:connections:check')->assertSuccessful();
    expect($connection->refresh()->status)->toBe('expired');
});
