<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Google;

use App\Domain\Bookings\Calendars\BusyLookupFailed;
use App\Domain\Bookings\Calendars\CalendarDriver;
use App\Domain\Bookings\Calendars\CalendarEvent;
use App\Domain\Bookings\Calendars\CalendarSwitch;
use App\Domain\Bookings\Calendars\EventContent;
use App\Domain\Bookings\Calendars\EventInvite;
use App\Domain\Bookings\Calendars\EventPool;
use App\Domain\Bookings\Calendars\StaffCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Connections\Actions\DisconnectConnection;
use App\Domain\Connections\Actions\StartAuthorization;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\GoogleProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Connections\Support\OAuthStates;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Google Calendar por persona (M18) con OAuth 2.0. Las citas se crean, cambian y
 * borran en el calendario de la persona, y lo ocupado (freeBusy) bloquea horarios.
 *
 * - **Con la app de Google de la plataforma** (IGR_GOOGLE_CLIENT_ID, Conexiones con un
 *   clic): cada persona autoriza con el flujo común (state de un solo uso y PKCE) y
 *   `booking_staff.calendar` guarda solo `connection_id`; el token lo renueva ConnectionTokens.
 * - **Las conexiones de antes** (IGR_GOOGLE_CALENDAR_CLIENT_ID): el token sigue cifrado
 *   en `booking_staff.calendar` y se renueva con ese cliente, sin volver a conectar. Conectar con
 *   este cliente usa el mismo `state` de un solo uso amarrado a la persona (`OAuthStates`, clave
 *   `STATE_KEY`, 0.42.0) y la vuelta va con la sesión (`routes/web.php`).
 *
 * Sin ninguna de las dos apps configuradas, todo esto queda apagado.
 *
 * **Google Meet (0.60.0):** un servicio en línea con `meeting_provider = google_meet` crea la videollamada con el evento
 * (`conferenceData.createRequest` con `conferenceDataVersion=1`, el `requestId` fijo por cita y persona: repetirlo no crea
 * otra). Una cuenta que no deja crear reuniones (Google la rechaza con un 400) recibe el evento sin la reunión.
 */
final class GoogleCalendar implements CalendarDriver
{
    /** Páginas de `events.list` (hasta 2.500 eventos) que se leen como máximo al buscar los cambios de las citas. */
    private const LOCATE_PAGES = 4;

    /** Clave del `state` de OAuth del cliente propio de la agenda (OAuthStates). */
    public const STATE_KEY = 'google_calendar';

    public static function configured(): bool
    {
        return self::legacyConfigured() || (new GoogleProvider)->missing() === [];
    }

    /** El cliente propio de la agenda de antes (solo para las conexiones que ya existían o sin la app común). */
    public static function legacyConfigured(): bool
    {
        return (string) config('igr-bookings.google.client_id') !== '' && (string) config('igr-bookings.google.client_secret') !== '';
    }

    /** URL para que la persona autorice su calendario: con el flujo común si la app de la plataforma está, si no, el de antes. */
    public function connectUrl(BookingStaff $staff, string $userId): string
    {
        if ((new GoogleProvider)->missing() === []) {
            return app(StartAuthorization::class)->handle($staff->workspace_id, $userId, ConnectionProvider::Google, 'calendar', 'staff:'.$staff->id, 'agenda');
        }

        return $this->authUrl($staff, $userId);
    }

    /**
     * El `state` es de un solo uso, vence en minutos y solo lo acepta la sesión de quien empezó (OAuthStates). Lleva
     * PKCE S256 como el flujo común (0.67.0, auditoría C17): el verificador va cifrado en el `state` y sale en el canje,
     * así que un código robado en la vuelta no sirve sin él.
     */
    public function authUrl(BookingStaff $staff, string $userId): string
    {
        [$verifier, $challenge] = OAuthStates::pkce();
        $state = app(OAuthStates::class)->issue($staff->workspace_id, $userId, self::STATE_KEY, ['staff' => $staff->id, 'code_verifier' => $verifier]);

        return (string) config('igr-bookings.google.auth_url').'?'.http_build_query([
            'client_id' => config('igr-bookings.google.client_id'),
            'redirect_uri' => self::redirect(),
            'response_type' => 'code',
            'scope' => config('igr-bookings.google.scope'),
            'access_type' => 'offline',
            'prompt' => 'select_account consent',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);
    }

    /** Canjea el código; `$verifier` es el de PKCE que guardó el `state` (null en uno emitido antes de 0.67.0). */
    public function connect(BookingStaff $staff, string $code, ?string $verifier = null): void
    {
        $res = Http::asForm()->timeout(10)->post((string) config('igr-bookings.google.token_url'), array_filter([
            'code' => $code, 'client_id' => config('igr-bookings.google.client_id'), 'client_secret' => config('igr-bookings.google.client_secret'),
            'redirect_uri' => self::redirect(), 'grant_type' => 'authorization_code', 'code_verifier' => $verifier,
        ], fn ($v) => $v !== null));
        if (! $res->successful() || ! is_string($res->json('access_token'))) {
            throw new ConnectionError(__('Google no aceptó la conexión del calendario.'), 'exchange', false, ConnectionError::code($res->json('error')));
        }
        if ($staff->calendarProvider() === 'microsoft') {
            app(CalendarSwitch::class)->leave($staff);
            app(StaffCalendar::class)->disconnect($staff);
        }
        $staff->forceFill(['calendar' => [
            'access_token' => (string) $res->json('access_token'),
            'refresh_token' => (string) ($res->json('refresh_token') ?? ($staff->calendar['refresh_token'] ?? '')),
            'expires_at' => now()->getTimestamp() + (int) ($res->json('expires_in') ?? 3600) - 60,
            'calendar_id' => 'primary',
            'connected_at' => now()->toIso8601String(),
        ]])->save();
        app(CalendarSwitch::class)->arrive($staff);
    }

    public function disconnect(BookingStaff $staff): void
    {
        $connection = $this->connection($staff);
        if ($connection !== null) {
            app(DisconnectConnection::class)->handle($connection);
        }
        $staff->forceFill(['calendar' => null])->save();
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> */
    public function busy(BookingStaff $staff, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->busyAnswer($staff, $this->busyQuestion($staff, $from, $to)(Http::timeout(8)));
    }

    /** @return Closure(PendingRequest): mixed */
    public function busyQuestion(BookingStaff $staff, CarbonImmutable $from, CarbonImmutable $to): Closure
    {
        $token = $this->token($staff);

        return fn (PendingRequest $http): mixed => $http->withToken($token)->post(self::api('/freeBusy'), [
            'timeMin' => $from->utc()->toIso8601ZuluString(), 'timeMax' => $to->utc()->toIso8601ZuluString(), 'items' => [['id' => self::calendarId($staff)]],
        ]);
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> */
    public function busyAnswer(BookingStaff $staff, Response $res): array
    {
        $calendar = self::calendarId($staff);
        if (! $res->successful()) {
            // 403: el acceso no trae el permiso de disponibilidad (freeBusy no acepta `calendar.events`).
            throw new BusyLookupFailed('freeBusy '.$res->status(), $res->status() === 403);
        }
        // Google responde 200 con `errors` por calendario (no existe, sin acceso): no es «libre».
        $errors = $res->json("calendars.{$calendar}.errors");
        if (is_array($errors) && $errors !== []) {
            $reason = (string) ($errors[0]['reason'] ?? 'error');
            throw new BusyLookupFailed('freeBusy '.$reason, in_array($reason, ['notFound', 'forbidden'], true));
        }
        $out = [];
        foreach ((array) $res->json("calendars.{$calendar}.busy", []) as $b) {
            if (isset($b['start'], $b['end'])) {
                $out[] = [CarbonImmutable::parse((string) $b['start'])->utc(), CarbonImmutable::parse((string) $b['end'])->utc()];
            }
        }

        return $out;
    }

    private static function calendarId(BookingStaff $staff): string
    {
        return (string) ($staff->calendar['calendar_id'] ?? 'primary');
    }

    /** Crea o actualiza el evento de la cita y, con `$meeting = google_meet`, su reunión de Google Meet. */
    public function upsert(BookingStaff $staff, Appointment $appointment, BookingService $service, ?string $meeting = null, bool $tell = false): CalendarEvent
    {
        $calendar = rawurlencode((string) ($staff->calendar['calendar_id'] ?? 'primary'));
        $place = EventContent::place($service);
        $body = [
            'summary' => EventContent::title($appointment, $service),
            'description' => EventContent::body($appointment, $staff),
            'start' => ['dateTime' => CarbonImmutable::instance($appointment->starts_at)->utc()->toIso8601ZuluString()],
            'end' => ['dateTime' => CarbonImmutable::instance($appointment->ends_at)->utc()->toIso8601ZuluString()],
        ] + ($place !== null ? ['location' => $place] : []);
        $wantsMeet = $meeting === 'google_meet' && ($appointment->meeting_url === null || $appointment->meeting_provider !== 'google_meet');
        $withMeet = $wantsMeet ? $body + ['conferenceData' => ['createRequest' => [
            'requestId' => self::meetRequestId($appointment, $staff),
            'conferenceSolutionKey' => ['type' => 'hangoutsMeet'],
        ]]] : $body;

        $eventId = self::eventId($appointment, $staff);
        // Un evento nuevo de una cita que ya tenía enlace (p. ej. al cambiar de calendario) lo lleva a la vista (0.77.0).
        $url = ! $wantsMeet && $place === null ? EventContent::link($appointment, $service) : null;
        $link = $url !== null ? ['location' => $url] : [];
        $res = $this->write($staff, $calendar, $appointment->external_calendar_event_id, $eventId, $withMeet, $wantsMeet, $link, $tell);
        $error = null;
        if ($wantsMeet && $res->status() === 400 && self::aboutConference($res)) {
            // La cuenta no deja crear reuniones de Meet (o no las tiene): el evento va sin ella.
            Log::notice('igr.bookings.meet_not_allowed', ['staff' => $staff->id, 'appointment' => $appointment->publicId()]);
            $res = $this->write($staff, $calendar, $appointment->external_calendar_event_id, $eventId, $body, false, tell: $tell);
            $error = CalendarEvent::NOT_ALLOWED;
        }
        if (! $res->successful() || ! is_string($res->json('id'))) {
            throw new RuntimeException('event '.$res->status());
        }
        $url = null;
        if ($wantsMeet && $error === null) {
            $url = self::meetUrl($res);
            if ($url === null && $res->json('conferenceData.createRequest.status.statusCode') === 'failure') {
                $error = CalendarEvent::NOT_ALLOWED;
            } elseif ($url === null) {
                // Google crea la reunión aparte (`status.statusCode = pending`): se lee el evento una vez más.
                $url = $this->readMeetUrl($staff, $calendar, (string) $res->json('id'));
                $error = $url === null ? CalendarEvent::PENDING : null;
            }
        }

        return new CalendarEvent((string) $res->json('id'), $url, $error);
    }

    /**
     * PATCH del evento que ya existe; si ya no está (lo borraron o era de otro calendario), se crea otro.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $onCreate  lo que solo va en un evento nuevo
     */
    private function write(BookingStaff $staff, string $calendar, ?string $id, string $newId, array $body, bool $conference, array $onCreate = [], bool $tell = false): Response
    {
        $query = $conference ? '?conferenceDataVersion=1' : '';
        // Lo que no se dice, Google lo decide solo (hoy, un correo a los invitados de fuera de Google): siempre va escrito.
        $changes = '?'.($conference ? 'conferenceDataVersion=1&' : '').'sendUpdates='.($tell ? 'all' : 'none');
        // Un evento que la persona borró en Google queda «cancelled» y un PATCH no lo devuelve: se confirma (0.69.8).
        $body += ['status' => 'confirmed'];
        if ($id !== null && ! self::foreign($id)) {
            $res = Http::withToken($this->token($staff))->timeout(8)->patch(self::api("/calendars/{$calendar}/events/".rawurlencode($id).$changes), $body);
            if ($res->status() !== 404 && $res->status() !== 410) {
                return $res;
            }
        }
        // Con un ID fijo por cita y persona: si un reintento repite el alta, Google responde 409 y se actualiza ese
        // mismo evento en vez de crear otro (y otra reunión de Meet).
        $res = Http::withToken($this->token($staff))->timeout(8)->post(self::api("/calendars/{$calendar}/events".$query), ['id' => $newId] + $body + $onCreate);
        if ($res->status() === 409 && $newId !== $id) {
            return Http::withToken($this->token($staff))->timeout(8)->patch(self::api("/calendars/{$calendar}/events/".rawurlencode($newId).$changes), $body);
        }

        return $res;
    }

    /**
     * PATCH reemplaza la lista de invitados, así que primero se lee la que hay (con lo que cada quien respondió). Los
     * invitados no ven a los demás. Google rechaza con 400 un correo malo y con 403 `quotaExceeded` una cuenta que ya
     * invitó a demasiada gente (https://developers.google.com/workspace/calendar/api/guides/errors): no se insiste.
     */
    public function invite(BookingStaff $staff, string $eventId, array $guests): bool
    {
        $path = '/calendars/'.rawurlencode((string) ($staff->calendar['calendar_id'] ?? 'primary')).'/events/'.rawurlencode($eventId);
        $res = Http::withToken($this->token($staff))->timeout(8)->get(self::api($path), ['fields' => 'status,attendees']);
        if ($res->successful() && $res->json('status') === 'cancelled') {
            return false;
        }
        $there = array_values(array_filter((array) $res->json('attendees', []), 'is_array'));
        if ($res->successful()) {
            $new = EventInvite::missing($guests, array_map(fn (array $a) => $a['email'] ?? null, $there));
            if ($new === []) {
                return true;
            }
            $res = Http::withToken($this->token($staff))->timeout(8)->patch(self::api($path.'?sendUpdates=all'), [
                'attendees' => [...$there, ...array_map(fn (array $g) => ['email' => $g['email']] + ($g['name'] !== '' ? ['displayName' => $g['name']] : []), $new)],
                'guestsCanSeeOtherGuests' => false,
            ]);
        }

        return EventInvite::accepted($res, 'google', $staff, (string) $res->json('error.errors.0.reason', ''));
    }

    /**
     * El ID del evento de una cita en el calendario de una persona: base32hex (0-9 y a-v) de 5 a 1024 caracteres, único
     * por calendario (https://developers.google.com/workspace/calendar/api/v3/reference/events#id). El hexadecimal cabe.
     */
    public static function eventId(Appointment $appointment, BookingStaff $staff): string
    {
        return 'igr'.substr(hash('sha256', 'event:'.$appointment->id.':'.$staff->id), 0, 40);
    }

    /** ¿El ID es de un evento de Outlook? Los de Google no llevan mayúsculas (base32hex) y los de Graph sí. */
    private static function foreign(string $eventId): bool
    {
        return preg_match('/[A-Z]/', $eventId) === 1;
    }

    /** El enlace de Meet de un evento ya creado (la reunión puede tardar unos segundos), o null. */
    private function readMeetUrl(BookingStaff $staff, string $calendar, string $eventId): ?string
    {
        if ($eventId === '') {
            return null;
        }
        $res = Http::withToken($this->token($staff))->timeout(8)->get(self::api("/calendars/{$calendar}/events/".rawurlencode($eventId)), ['conferenceDataVersion' => 1]);

        return $res->successful() ? self::meetUrl($res) : null;
    }

    /** El mismo para la misma cita y persona: si Google ya creó la reunión, devuelve esa y no otra. */
    public static function meetRequestId(Appointment $appointment, BookingStaff $staff): string
    {
        return 'igr-'.substr(hash('sha256', $appointment->id.':'.$staff->id), 0, 32);
    }

    /** El enlace de Meet de la respuesta: `hangoutLink` o la entrada de video de `conferenceData`. */
    private static function meetUrl(Response $res): ?string
    {
        $url = CalendarEvent::safeUrl($res->json('hangoutLink'));
        if ($url !== null) {
            return $url;
        }
        foreach ((array) $res->json('conferenceData.entryPoints', []) as $entry) {
            if (is_array($entry) && ($entry['entryPointType'] ?? null) === 'video') {
                return CalendarEvent::safeUrl($entry['uri'] ?? null);
            }
        }

        return null;
    }

    private static function aboutConference(Response $res): bool
    {
        $text = mb_strtolower((string) json_encode($res->json('error') ?? $res->body()));

        return str_contains($text, 'conference');
    }

    /**
     * Primero los eventos del rango con `events.list` (el mismo permiso `calendar.events`), pidiendo solo ID, estado y horas
     * con `fields`; los que no salen ahí se buscan uno por uno, porque pudo moverlos fuera del rango. Un evento borrado
     * vuelve `cancelled` (https://developers.google.com/workspace/calendar/api/v3/reference/events#status) o 404 y 410. El
     * que quedó de todo el día (`start.date`) no dice una hora: no se pregunta por él.
     */
    public function locate(BookingStaff $staff, array $eventIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $path = '/calendars/'.rawurlencode((string) ($staff->calendar['calendar_id'] ?? 'primary')).'/events';
        $wanted = array_flip(array_filter($eventIds, fn (string $id) => ! self::foreign($id)));
        $seen = [];
        $token = null;
        for ($page = 0; $page < self::LOCATE_PAGES && $wanted !== []; $page++) {
            $res = Http::withToken($this->token($staff))->timeout(8)->get(self::api($path), array_filter([
                'timeMin' => $from->utc()->toIso8601ZuluString(), 'timeMax' => $to->utc()->toIso8601ZuluString(), 'singleEvents' => 'true',
                'maxResults' => 2500, 'fields' => 'items(id,status,start,end),nextPageToken', 'pageToken' => $token,
            ], fn ($v) => $v !== null));
            if (! $res->successful()) {
                throw new RuntimeException('events '.$res->status());
            }
            foreach ((array) $res->json('items', []) as $event) {
                if (is_array($event) && isset($event['id'], $wanted[$event['id']])) {
                    $seen[(string) $event['id']] = $event;
                }
            }
            $token = $res->json('nextPageToken');
            if (! is_string($token) || $token === '') {
                break;
            }
        }
        foreach (array_slice(array_keys(array_diff_key($wanted, $seen)), 0, self::ONE_BY_ONE) as $id) {
            $res = Http::withToken($this->token($staff))->timeout(8)->get(self::api($path.'/'.rawurlencode((string) $id)), ['fields' => 'id,status,start,end']);
            if ($res->successful() || in_array($res->status(), [404, 410], true)) {
                $seen[(string) $id] = $res->successful() ? (array) $res->json() : ['status' => 'cancelled'];
            }
        }
        $out = [];
        foreach ($seen as $id => $event) {
            if (($event['status'] ?? null) === 'cancelled') {
                $out[$id] = null;
            } elseif (is_string($event['start']['dateTime'] ?? null) && is_string($event['end']['dateTime'] ?? null)) {
                $out[$id] = [CarbonImmutable::parse($event['start']['dateTime'])->utc(), CarbonImmutable::parse($event['end']['dateTime'])->utc()];
            }
        }

        return $out;
    }

    public function delete(BookingStaff $staff, string $eventId, bool $tell = false): void
    {
        if (self::foreign($eventId)) {
            return;
        }
        $calendar = rawurlencode((string) ($staff->calendar['calendar_id'] ?? 'primary'));
        $res = Http::withToken($this->token($staff))->timeout(8)->delete(self::api("/calendars/{$calendar}/events/".rawurlencode($eventId).'?sendUpdates='.($tell ? 'all' : 'none')));
        if (! $res->successful() && $res->status() !== 404 && $res->status() !== 410) {
            throw new RuntimeException('delete '.$res->status());
        }
    }

    public function deleteMany(BookingStaff $staff, array $eventIds): int
    {
        $calendar = rawurlencode((string) ($staff->calendar['calendar_id'] ?? 'primary'));

        return EventPool::delete($this->token($staff), array_map(fn (string $id) => self::api("/calendars/{$calendar}/events/".rawurlencode($id).'?sendUpdates=externalOnly'), $eventIds));
    }

    private function token(BookingStaff $staff): string
    {
        $connection = $this->connection($staff);
        if ($connection !== null) {
            return app(ConnectionTokens::class)->accessToken($connection);
        }
        $cal = (array) $staff->calendar;
        if ((string) ($cal['access_token'] ?? '') !== '' && (int) ($cal['expires_at'] ?? 0) > now()->getTimestamp()) {
            return (string) $cal['access_token'];
        }
        if ((string) ($cal['refresh_token'] ?? '') === '' || ($cal['reconnect'] ?? false) === true) {
            throw new RuntimeException(__('Hay que volver a conectar el calendario de Google.'));
        }
        $res = Http::asForm()->timeout(10)->post((string) config('igr-bookings.google.token_url'), [
            'client_id' => config('igr-bookings.google.client_id'), 'client_secret' => config('igr-bookings.google.client_secret'),
            'refresh_token' => (string) ($cal['refresh_token'] ?? ''), 'grant_type' => 'refresh_token',
        ]);
        if (! $res->successful() || ! is_string($res->json('access_token'))) {
            Log::warning('igr.bookings.google_refresh_failed', ['staff' => $staff->id, 'status' => $res->status()]);
            if ($res->json('error') === 'invalid_grant') {
                // La persona quitó el acceso o venció: la agenda lo dice hasta que lo vuelva a conectar (0.77.0).
                $staff->forceFill(['calendar' => ['reconnect' => true] + $cal])->save();
            }

            throw new RuntimeException(__('Hay que volver a conectar el calendario de Google.'));
        }
        $cal['access_token'] = (string) $res->json('access_token');
        $cal['expires_at'] = now()->getTimestamp() + (int) ($res->json('expires_in') ?? 3600) - 60;
        $staff->forceFill(['calendar' => $cal])->save();

        return $cal['access_token'];
    }

    private function connection(BookingStaff $staff): ?OAuthConnection
    {
        $id = $staff->calendar['connection_id'] ?? null;

        return is_string($id) && $id !== ''
            ? OAuthConnection::withoutWorkspaceScope()->where('workspace_id', $staff->workspace_id)->whereKey($id)->first()
            : null;
    }

    public static function redirect(): string
    {
        return (string) (config('igr-bookings.google.redirect') ?: rtrim((string) config('app.url'), '/').'/p/_google/calendar/callback');
    }

    private static function api(string $path): string
    {
        return rtrim((string) config('igr-bookings.google.api'), '/').$path;
    }
}
