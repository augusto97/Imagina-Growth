<?php

use App\Domain\Bookings\Actions\AppointmentCalendar;
use App\Domain\Bookings\Google\BusyTimes;
use App\Domain\Bookings\Google\GoogleCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Connections\Support\ConnectionFixtures;
use Tests\Feature\Connections\Support\GoogleScopes;

require_once __DIR__.'/BookingFixtures.php';

/*
 * El calendario de una persona de la agenda (0.77.0): su estado real, volver a conectarlo sin duplicar eventos y
 * cambiarlo por otro sin que el cliente pierda el enlace de Meet o Teams que ya tiene.
 */

uses(ConnectionFixtures::class);

const SWITCH_MEET = 'https://meet.google.com/abc-defg-hij';
const SWITCH_API = 'www.googleapis.com/calendar/v3/calendars/primary/events';

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $this->setUpConnections();
    config(['igr-connections.microsoft.client_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'igr-connections.microsoft.client_secret' => 'ms-secret',
        'igr-connections.microsoft.tenant' => 'common', 'igr-connections.microsoft.login_url' => 'https://login.ms.test', 'igr-connections.microsoft.graph_url' => 'https://graph.ms.test/v1.0']);
    $this->connectedSite($this->ws);
    $this->fake = FakeMessageDispatcher::install();
    bookingHours($this->ws);
    $this->contact = bookingContact($this->ws);
    $this->laura = bookingStaff($this->ws);
    $this->service = bookingService($this->ws, ['location' => 'online', 'meeting_provider' => 'google_meet']);
});

/** Una cita ya agendada de Laura con esa hora, estado, evento y enlace. */
function switchAppointment($test, string $start, array $over = []): Appointment
{
    return bookingIn($test->ws, fn () => Appointment::query()->create($over + [
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'service_id' => $test->service->id, 'staff_id' => $test->laura->id,
        'starts_at' => CarbonImmutable::parse($start), 'ends_at' => CarbonImmutable::parse($start)->addMinutes(30), 'status' => 'booked',
        'channel' => 'page', 'manage_token' => Str::random(40),
    ]));
}

/** Conecta a Laura con esa cuenta por el flujo común de Google; `$fakes` son las respuestas del calendario. */
function switchToGoogle($test, string $email, array $fakes = []): void
{
    $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    // Cada cuenta de Google tiene su propio `sub`.
    $idToken = $b64('{"alg":"none"}').'.'.$b64((string) json_encode(['sub' => (string) crc32($email), 'email' => $email])).'.firma';
    $url = (string) $test->actingAs($test->owner)->postJson("{$test->api}/bookings/staff/{$test->laura->publicId()}/calendar/google")->assertOk()->json('url');
    expect($test->urlQuery($url)['prompt'])->toBe('select_account consent');
    $test->refake($fakes + [
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok-'.$email, 'refresh_token' => 'rt-'.$email, 'expires_in' => 3599, 'scope' => GoogleScopes::CALENDAR, 'id_token' => $idToken]),
        'oauth2.googleapis.com/revoke' => Http::response([]),
        SWITCH_API.'*' => fn (Request $r) => $r->method() === 'DELETE' ? Http::response('', 204) : Http::response(['id' => $r['id'] ?? basename((string) parse_url($r->url(), PHP_URL_PATH))]
            + (isset($r['conferenceData']) ? ['hangoutLink' => 'https://meet.google.com/nue-voen-lac'] : [])),
    ]);
    $test->actingAs($test->owner)->get('/oauth/google/callback?'.http_build_query(['state' => $test->urlQuery($url)['state'], 'code' => '4/cal']))
        ->assertRedirect("https://growth.test/w/{$test->ws->publicId()}/agenda?pestana=personas&google=ok");
}

function switchToMicrosoft($test, array $fakes = []): void
{
    $url = (string) $test->actingAs($test->owner)->postJson("{$test->api}/bookings/staff/{$test->laura->publicId()}/calendar/microsoft")->assertOk()->json('url');
    $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $test->refake($fakes + [
        'login.ms.test/common/oauth2/v2.0/token' => Http::response(['access_token' => 'eyJ.ms', 'refresh_token' => 'rt-ms', 'expires_in' => 3599, 'scope' => 'openid email offline_access https://graph.microsoft.com/User.Read https://graph.microsoft.com/Calendars.ReadWrite',
            'id_token' => $b64('{"alg":"none"}').'.'.$b64((string) json_encode(['oid' => 'ms-oid-7', 'preferred_username' => 'laura@clinica.co', 'tid' => 't1'])).'.f']),
        'graph.ms.test/v1.0/me/calendar?*' => Http::response(['allowedOnlineMeetingProviders' => ['teamsForBusiness']]),
        'graph.ms.test/v1.0/me/events*' => fn (Request $r) => Http::response(['id' => 'AAMk'.substr(sha1($r->url().$r->body()), 0, 8)], $r->method() === 'POST' ? 201 : 200),
        'oauth2.googleapis.com/revoke' => Http::response([]),
        SWITCH_API.'*' => Http::response('', 204),
    ]);
    $test->actingAs($test->owner)->get('/oauth/microsoft/callback?'.http_build_query(['state' => $test->urlQuery($url)['state'], 'code' => 'M.R3']))
        ->assertRedirect("https://growth.test/w/{$test->ws->publicId()}/agenda?pestana=personas&microsoft=ok");
}

/** @return list<string> «MÉTODO último-tramo» de lo que se pidió a ese calendario, con la cuenta que lo pidió */
function switchCalls(string $host, string $token): array
{
    return Http::recorded(fn (Request $r) => str_contains($r->url(), $host) && str_contains($r->url(), '/events') && $r->hasHeader('Authorization', 'Bearer '.$token))
        ->map(fn (array $pair) => $pair[0]->method().' '.basename((string) parse_url($pair[0]->url(), PHP_URL_PATH)))->values()->all();
}

function switchStaff($test): array
{
    return collect($test->actingAs($test->owner)->getJson("{$test->api}/bookings")->assertOk()->json('staff'))->firstWhere('id', $test->laura->publicId());
}

it('la agenda dice que hay que volver a conectar el calendario cuando Google dejó de aceptar el acceso', function () {
    expect(switchStaff($this)['calendar_status'])->toBeNull();
    switchToGoogle($this, 'laura@pinturas.co');
    expect(switchStaff($this)['calendar_status'])->toBe('ok');

    // La persona quitó el acceso en su cuenta de Google: la siguiente renovación falla.
    $this->travel(2)->hours();
    $this->refake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
    bookingIn($this->ws, fn () => app(BusyTimes::class)->forStaff(BookingStaff::query()->findOrFail($this->laura->id), CarbonImmutable::parse('2026-12-01T00:00:00Z'), CarbonImmutable::parse('2026-12-02T00:00:00Z')));

    expect(switchStaff($this))->toMatchArray(['calendar_connected' => true, 'calendar_status' => 'reconnect']);
    // La cita dice el motivo y no se llama a Google por gusto: al volver a conectar se copia.
    $a = switchAppointment($this, '2026-12-02T15:00:00Z');
    $this->refake([]);
    bookingIn($this->ws, fn () => app(AppointmentCalendar::class)->sync($a));
    Http::assertNothingSent();
    $this->actingAs($this->owner)->getJson("{$this->api}/bookings/appointments/{$a->publicId()}")->assertOk()->assertJsonPath('meeting_issue', 'reconnect');
    $cards = $this->actingAs($this->owner)->getJson("{$this->api}/connections")->assertOk();
    expect($cards->json('calendar_connections'))->toBe(1)->and($cards->json('calendar_problems'))->toBe(1);
});

it('una conexión de antes, con su propio cliente, también dice que hay que volver a conectar y deja de llamar a Google', function () {
    config(['igr-bookings.google.client_id' => 'cliente-viejo', 'igr-bookings.google.client_secret' => 'secreto-viejo']);
    bookingIn($this->ws, fn () => $this->laura->forceFill(['calendar' => ['access_token' => 'viejo', 'refresh_token' => 'rt-viejo', 'expires_at' => now()->getTimestamp() - 10, 'calendar_id' => 'primary']])->save());
    $busy = fn (string $day) => bookingIn($this->ws, fn () => app(BusyTimes::class)->forStaff(BookingStaff::query()->findOrFail($this->laura->id), CarbonImmutable::parse($day), CarbonImmutable::parse($day)->addDay()));

    // Una caída de Google no es lo mismo: sigue conectado.
    $this->refake(['oauth2.googleapis.com/token' => Http::response('', 503)]);
    $busy('2026-12-01');
    expect(switchStaff($this)['calendar_status'])->toBe('ok');

    // Después de una falla no se le vuelve a preguntar en un minuto (0.84.0).
    $this->travel(61)->seconds();
    $this->refake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
    $busy('2026-12-02');
    $busy('2026-12-03');
    expect(switchStaff($this)['calendar_status'])->toBe('reconnect');
    Http::assertSentCount(1);
});

it('al volver a conectar la misma cuenta, las citas futuras quedan al día en su mismo evento y las canceladas se borran', function () {
    switchToGoogle($this, 'laura@pinturas.co');
    $connection = OAuthConnection::withoutWorkspaceScope()->where('subject', 'staff:'.$this->laura->id)->firstOrFail();
    $moved = switchAppointment($this, '2026-12-02T15:00:00Z', ['external_calendar_event_id' => 'evt1', 'meeting_url' => SWITCH_MEET, 'meeting_provider' => 'google_meet']);
    $new = switchAppointment($this, '2026-12-03T15:00:00Z');
    $cancelled = switchAppointment($this, '2026-12-04T15:00:00Z', ['status' => 'cancelled', 'external_calendar_event_id' => 'evt3']);
    $past = switchAppointment($this, '2026-11-20T15:00:00Z', ['external_calendar_event_id' => 'evt0']);
    $connection->forceFill(['status' => OAuthConnection::EXPIRED])->save();

    switchToGoogle($this, 'laura@pinturas.co');

    $fresh = GoogleCalendar::eventId($new, $this->laura);
    // Un solo PATCH por el evento que ya estaba, un alta por la que faltaba y el borrado de la cancelada; nada más.
    expect(switchCalls('googleapis.com', 'tok-laura@pinturas.co'))->toEqualCanonicalizing(['PATCH evt1', 'POST events', 'DELETE evt3'])
        ->and($moved->refresh())->external_calendar_event_id->toBe('evt1')->meeting_url->toBe(SWITCH_MEET)
        ->and($new->refresh())->external_calendar_event_id->toBe($fresh)->meeting_url->toBe('https://meet.google.com/nue-voen-lac')
        ->and($cancelled->refresh()->external_calendar_event_id)->toBeNull()
        ->and($past->refresh()->external_calendar_event_id)->toBe('evt0')
        ->and($connection->fresh()?->status)->toBe('active')->and(switchStaff($this)['calendar_status'])->toBe('ok')
        // Al cliente no le llega nada: su enlace no cambió.
        ->and($this->fake->dispatched)->toBe([]);
});

it('al cambiar a otra cuenta de Google, las citas pasan al calendario nuevo y se quitan del anterior', function () {
    switchToGoogle($this, 'laura@pinturas.co');
    $plain = switchAppointment($this, '2026-12-02T15:00:00Z', ['external_calendar_event_id' => 'evt1']);
    $linked = switchAppointment($this, '2026-12-03T15:00:00Z', ['external_calendar_event_id' => 'evt2', 'meeting_url' => SWITCH_MEET, 'meeting_provider' => 'google_meet']);
    $cancelled = switchAppointment($this, '2026-12-04T15:00:00Z', ['status' => 'cancelled', 'external_calendar_event_id' => 'evt3']);

    switchToGoogle($this, 'laura.nueva@gmail.com');

    // Del anterior se quitan la cita sin enlace y la cancelada; la que ya tiene su Meet se queda: el enlace es de ese evento.
    expect(switchCalls('googleapis.com', 'tok-laura@pinturas.co'))->toEqualCanonicalizing(['DELETE evt1', 'DELETE evt3'])
        ->and(switchCalls('googleapis.com', 'tok-laura.nueva@gmail.com'))->toBe(['POST events', 'POST events']);
    expect($plain->refresh()->external_calendar_event_id)->toBe(GoogleCalendar::eventId($plain, $this->laura))
        ->and($linked->refresh())->external_calendar_event_id->toBe(GoogleCalendar::eventId($linked, $this->laura))->meeting_url->toBe(SWITCH_MEET)
        ->and($cancelled->refresh()->external_calendar_event_id)->toBeNull()
        ->and($this->fake->dispatched)->toBe([]);
    // En el nuevo va con el mismo enlace del cliente y sin pedir otra reunión.
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && ($r['id'] ?? null) === GoogleCalendar::eventId($linked, $this->laura)
        && $r['location'] === SWITCH_MEET && ! isset($r['conferenceData']));
    expect(switchStaff($this)['calendar_email'])->toBe('laura.nueva@gmail.com');
});

it('al cambiar de Google a Outlook conserva el Meet del cliente aunque el servicio ya pida Teams', function () {
    switchToGoogle($this, 'laura@pinturas.co');
    $linked = switchAppointment($this, '2026-12-03T15:00:00Z', ['external_calendar_event_id' => 'evt2', 'meeting_url' => SWITCH_MEET, 'meeting_provider' => 'google_meet']);
    $plain = switchAppointment($this, '2026-12-02T15:00:00Z', ['external_calendar_event_id' => 'evt1']);
    bookingIn($this->ws, fn () => BookingService::query()->whereKey($this->service->id)->update(['meeting_provider' => 'teams']));

    switchToMicrosoft($this, [
        'graph.ms.test/v1.0/me/events' => fn (Request $r) => Http::response(['id' => 'AAMk'.(isset($r['isOnlineMeeting']) ? 'T' : 'L')] + (isset($r['isOnlineMeeting']) ? ['isOnlineMeeting' => true, 'onlineMeeting' => ['joinUrl' => 'https://teams.microsoft.com/l/meetup-join/1']] : []), 201),
    ]);

    expect(switchCalls('googleapis.com', 'tok-laura@pinturas.co'))->toBe(['DELETE evt1'])
        ->and($linked->refresh())->external_calendar_event_id->toBe('AAMkL')->meeting_url->toBe(SWITCH_MEET)->meeting_provider->toBe('google_meet')
        // La que no tenía enlace recibe el suyo.
        ->and($plain->refresh())->external_calendar_event_id->toBe('AAMkT')->meeting_provider->toBe('teams');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/me/events') && ($r['location']['displayName'] ?? null) === SWITCH_MEET);
    // El acceso anterior se quita después de usarlo, no antes.
    $order = Http::recorded()->map(fn (array $p) => $p[0]->url())->values();
    expect($order->search(fn ($u) => str_contains($u, 'evt1')))->toBeLessThan($order->search(fn ($u) => str_contains($u, '/revoke')));
});

it('si el calendario anterior ya no sirve, el cambio sigue y las citas se copian al nuevo', function () {
    switchToMicrosoft($this);
    $a = switchAppointment($this, '2026-12-02T15:00:00Z', ['external_calendar_event_id' => 'AAMkOLD=']);
    OAuthConnection::withoutWorkspaceScope()->where('subject', 'staff:'.$this->laura->id)->update(['status' => OAuthConnection::EXPIRED]);

    switchToGoogle($this, 'laura@pinturas.co');

    expect($a->refresh()->external_calendar_event_id)->toBe(GoogleCalendar::eventId($a, $this->laura));
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'graph.ms.test'));
});

it('quitar el calendario de Outlook y conectar Google después no busca allí el evento de Outlook', function () {
    switchToMicrosoft($this);
    $a = switchAppointment($this, '2026-12-02T15:00:00Z', ['external_calendar_event_id' => 'AAMkOLD=']);
    $gone = switchAppointment($this, '2026-12-03T15:00:00Z', ['external_calendar_event_id' => 'AAMkOLD2=', 'status' => 'cancelled']);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/bookings/staff/{$this->laura->publicId()}/calendar")->assertOk();

    switchToGoogle($this, 'laura@pinturas.co');

    expect(switchCalls('googleapis.com', 'tok-laura@pinturas.co'))->toBe(['POST events'])
        ->and($a->refresh()->external_calendar_event_id)->toBe(GoogleCalendar::eventId($a, $this->laura))
        ->and($gone->refresh()->external_calendar_event_id)->toBeNull();
});

it('al mover una cita con Teams no reemplaza el texto del evento, donde Outlook guarda la reunión', function () {
    switchToMicrosoft($this);
    $a = switchAppointment($this, '2026-12-02T15:00:00Z', ['external_calendar_event_id' => 'AAMk1', 'meeting_url' => 'https://teams.microsoft.com/l/meetup-join/1', 'meeting_provider' => 'teams']);
    bookingIn($this->ws, fn () => app(AppointmentCalendar::class)->sync($a));
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/AAMk1') && isset($r['start']) && ! isset($r['body']));
});
