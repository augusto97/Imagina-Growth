<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Microsoft;

use App\Domain\Bookings\Calendars\BusyLookupFailed;
use App\Domain\Bookings\Calendars\CalendarDriver;
use App\Domain\Bookings\Calendars\CalendarEvent;
use App\Domain\Bookings\Calendars\EventContent;
use App\Domain\Bookings\Calendars\EventInvite;
use App\Domain\Bookings\Calendars\EventPool;
use App\Domain\Bookings\Google\BusyTimes;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Connections\Actions\DisconnectConnection;
use App\Domain\Connections\Actions\StartAuthorization;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\MicrosoftProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * El calendario de Outlook o Microsoft 365 de una persona de la agenda (0.60.0) por Microsoft Graph, con la conexión
 * común (`MicrosoftProvider`, sujeto `staff:{id}`): copia las citas, lee lo ocupado y, en los servicios en línea con
 * `meeting_provider = teams`, crea la reunión de Microsoft Teams con el evento
 * (https://learn.microsoft.com/graph/api/user-post-events, `isOnlineMeeting` y `onlineMeetingProvider = teamsForBusiness`).
 *
 * Teams solo sale de un calendario de Microsoft 365 de trabajo o escuela: `inspect` lo revisa al conectar con
 * `allowedOnlineMeetingProviders` del calendario, y también que la cuenta tenga un buzón de Exchange Online. Lo que dice el evento: `EventContent`.
 */
final class OutlookCalendar implements CalendarDriver
{
    /** Páginas de `calendarView` que se leen como máximo (100 eventos cada una). */
    private const BUSY_PAGES = 5;

    /** Lo que cuenta como ocupado en Outlook (`showAs`). */
    private const BUSY = ['busy', 'oof', 'tentative'];

    public static function configured(): bool
    {
        return (new MicrosoftProvider)->missing() === [];
    }

    public function connectUrl(BookingStaff $staff, string $userId): string
    {
        return app(StartAuthorization::class)->handle($staff->workspace_id, $userId, ConnectionProvider::Microsoft, 'calendar', 'staff:'.$staff->id, 'agenda');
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
        $url = self::api('/me/calendarView').'?'.http_build_query([
            'startDateTime' => $from->utc()->toIso8601ZuluString(),
            'endDateTime' => $to->utc()->toIso8601ZuluString(),
            '$select' => 'start,end,showAs,isCancelled',
            '$top' => 100,
        ], '', '&', PHP_QUERY_RFC3986);

        return fn (PendingRequest $http): mixed => self::inUtc($http->withToken($token)->acceptJson())->get($url);
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> */
    public function busyAnswer(BookingStaff $staff, Response $res): array
    {
        $out = [];
        for ($page = 1; ; $page++) {
            if (! $res->successful()) {
                throw new BusyLookupFailed('calendarView '.$res->status(), $res->status() === 403);
            }
            foreach ((array) $res->json('value', []) as $event) {
                if (! is_array($event) || ($event['isCancelled'] ?? false) === true || ! in_array($event['showAs'] ?? 'busy', self::BUSY, true)) {
                    continue;
                }
                $start = self::utc($event['start'] ?? null);
                $end = self::utc($event['end'] ?? null);
                if ($start !== null && $end !== null && $end > $start) {
                    $out[] = [$start, $end];
                }
            }
            $next = $res->json('@odata.nextLink');
            if ($page >= self::BUSY_PAGES || ! is_string($next) || ! str_starts_with($next, self::api('/'))) {
                return $out;
            }
            $res = self::inUtc($this->http($staff))->timeout(BusyTimes::SECONDS)->get($next);
        }
    }

    private static function inUtc(PendingRequest $http): PendingRequest
    {
        return $http->withHeaders(['Prefer' => 'outlook.timezone="UTC"']);
    }

    /** Crea o actualiza el evento de la cita y, con `$meeting = teams`, su reunión de Microsoft Teams. */
    public function upsert(BookingStaff $staff, Appointment $appointment, BookingService $service, ?string $meeting = null, bool $tell = false): CalendarEvent
    {
        $place = EventContent::place($service);
        $body = [
            'subject' => EventContent::title($appointment, $service),
            'body' => ['contentType' => 'text', 'content' => EventContent::body($appointment, $staff)],
            'start' => ['dateTime' => CarbonImmutable::instance($appointment->starts_at)->utc()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => CarbonImmutable::instance($appointment->ends_at)->utc()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
        ] + ($place !== null ? ['location' => ['displayName' => $place]] : []);
        $wantsTeams = $meeting === 'teams' && ($appointment->meeting_url === null || $appointment->meeting_provider !== 'teams');
        $withTeams = $wantsTeams ? $body + ['isOnlineMeeting' => true, 'onlineMeetingProvider' => 'teamsForBusiness'] : $body;

        // Un evento nuevo de una cita que ya tenía enlace (p. ej. al cambiar de calendario) lo lleva a la vista (0.77.0).
        $url = ! $wantsTeams && $place === null ? EventContent::link($appointment, $service) : null;
        // Los invitados no ven a los demás (0.80.0, `invite`).
        $link = ['hideAttendees' => true] + ($url !== null ? ['location' => ['displayName' => $url]] : []);
        $res = $this->write($staff, $appointment, $withTeams, $link);
        $error = null;
        if ($wantsTeams && $res->status() === 400 && self::aboutOnlineMeeting($res)) {
            Log::notice('igr.bookings.teams_not_allowed', ['staff' => $staff->id, 'appointment' => $appointment->publicId()]);
            $res = $this->write($staff, $appointment, $body, $link);
            $error = CalendarEvent::NOT_ALLOWED;
        }
        $id = $res->json('id');
        if (! $res->successful() || ! is_string($id) || $id === '') {
            throw new RuntimeException('event '.$res->status());
        }
        $url = null;
        if ($wantsTeams && $error === null) {
            $url = CalendarEvent::safeUrl($res->json('onlineMeeting.joinUrl'));
            if ($url === null && $res->json('isOnlineMeeting') === true) {
                // A veces Graph crea la reunión un instante después: se pregunta una vez más.
                $again = $this->http($staff)->get(self::api('/me/events/'.rawurlencode($id)).'?$select=isOnlineMeeting,onlineMeeting');
                $url = $again->successful() ? CalendarEvent::safeUrl($again->json('onlineMeeting.joinUrl')) : null;
                $error = $url === null ? CalendarEvent::PENDING : null;
            } elseif ($url === null) {
                // La cuenta no tiene Teams (p. ej. una cuenta personal): Graph deja el evento sin reunión.
                $error = CalendarEvent::NOT_ALLOWED;
            }
        }

        return new CalendarEvent($id, $url, $error);
    }

    /**
     * Como en Google: primero `calendarView` del rango, pidiendo solo ID, horas y si se canceló, con el permiso que ya hay
     * (https://learn.microsoft.com/graph/api/calendar-list-calendarview), y uno por uno los que no salieron ahí
     * (https://learn.microsoft.com/graph/api/event-get). El que quedó de todo el día no dice una hora: no se pregunta por él.
     */
    public function locate(BookingStaff $staff, array $eventIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $select = 'id,start,end,isAllDay,isCancelled';
        $utc = ['Prefer' => 'outlook.timezone="UTC"'];
        $wanted = array_flip($eventIds);
        $seen = [];
        $url = self::api('/me/calendarView').'?'.http_build_query(['startDateTime' => $from->utc()->toIso8601ZuluString(), 'endDateTime' => $to->utc()->toIso8601ZuluString(),
            '$select' => $select, '$top' => 1000], '', '&', PHP_QUERY_RFC3986);
        for ($page = 0; $page < self::BUSY_PAGES && $url !== null && $wanted !== []; $page++) {
            $res = $this->http($staff)->withHeaders($utc)->get($url);
            if (! $res->successful()) {
                throw new RuntimeException('calendarView '.$res->status());
            }
            foreach ((array) $res->json('value', []) as $event) {
                if (is_array($event) && isset($event['id'], $wanted[$event['id']])) {
                    $seen[(string) $event['id']] = $event;
                }
            }
            $next = $res->json('@odata.nextLink');
            $url = is_string($next) && str_starts_with($next, self::api('/')) ? $next : null;
        }
        foreach (array_slice(array_keys(array_diff_key($wanted, $seen)), 0, self::ONE_BY_ONE) as $id) {
            $res = $this->http($staff)->withHeaders($utc)->get(self::api('/me/events/'.rawurlencode((string) $id)).'?$select='.$select);
            if ($res->successful() || self::missing($res)) {
                $seen[(string) $id] = $res->successful() ? (array) $res->json() : ['isCancelled' => true];
            }
        }
        $out = [];
        foreach ($seen as $id => $event) {
            $start = self::utc($event['start'] ?? null);
            $end = self::utc($event['end'] ?? null);
            if (($event['isCancelled'] ?? false) === true) {
                $out[$id] = null;
            } elseif ($start !== null && $end !== null && ($event['isAllDay'] ?? false) !== true) {
                $out[$id] = [$start, $end];
            }
        }

        return $out;
    }

    /**
     * Un PATCH con solo `attendees` le manda la invitación a los nuevos y no a los que ya estaban
     * (https://learn.microsoft.com/graph/api/event-update); la lista se reemplaza, así que primero se lee la que hay.
     */
    public function invite(BookingStaff $staff, string $eventId, array $guests): bool
    {
        $url = self::api('/me/events/'.rawurlencode($eventId));
        $res = $this->http($staff)->get($url.'?$select=attendees,isCancelled');
        if ($res->successful() && $res->json('isCancelled') === true) {
            return false;
        }
        if ($res->successful()) {
            $there = array_values(array_filter((array) $res->json('attendees', []), 'is_array'));
            $new = EventInvite::missing($guests, array_map(fn (array $a) => $a['emailAddress']['address'] ?? null, $there));
            if ($new === []) {
                return true;
            }
            $res = $this->http($staff)->patch($url, ['attendees' => [...$there, ...array_map(fn (array $g) => [
                'type' => 'required', 'emailAddress' => ['address' => $g['email']] + ($g['name'] !== '' ? ['name' => $g['name']] : []),
            ], $new)]]);
        }

        return EventInvite::accepted($res, 'microsoft', $staff, (string) self::graphCode($res));
    }

    public function delete(BookingStaff $staff, string $eventId, bool $tell = false): void
    {
        $res = $this->http($staff)->delete(self::api('/me/events/'.rawurlencode($eventId)));
        if (! $res->successful() && ! self::missing($res)) {
            throw new RuntimeException('delete '.$res->status());
        }
    }

    public function deleteMany(BookingStaff $staff, array $eventIds): int
    {
        return EventPool::delete($this->token($staff), array_map(fn (string $id) => self::api('/me/events/'.rawurlencode($id)), $eventIds));
    }

    /**
     * Lo que se revisa al conectar, antes de guardar la conexión (0.69.7), con una sola llamada a `GET /me/calendar`:
     * - `mailbox`: false si la cuenta no tiene un buzón de Exchange Online (Graph responde 401, 403 o 404: una cuenta
     *   sin licencia de Exchange o con el buzón en un servidor propio de la empresa, que Graph ya no atiende desde julio
     *   de 2023). Null si no se pudo saber (se conecta igual).
     * - `teams`: si el calendario puede crear reuniones de Teams (`allowedOnlineMeetingProviders`). Null si no se supo.
     *
     * @return array{mailbox: bool|null, teams: bool|null}
     */
    public function inspect(string $accessToken): array
    {
        try {
            $res = Http::withToken($accessToken)->acceptJson()->timeout(8)->get(self::api('/me/calendar').'?$select=id,allowedOnlineMeetingProviders');
        } catch (ConnectionException) {
            return ['mailbox' => null, 'teams' => null];
        }
        if (in_array($res->status(), [401, 403, 404], true)) {
            Log::notice('igr.bookings.outlook_no_mailbox', ['status' => $res->status(), 'code' => self::graphCode($res)]);

            return ['mailbox' => false, 'teams' => null];
        }
        if (! $res->successful()) {
            return ['mailbox' => null, 'teams' => null];
        }

        return ['mailbox' => true, 'teams' => in_array('teamsForBusiness', array_map('strval', (array) $res->json('allowedOnlineMeetingProviders', [])), true)];
    }

    /**
     * POST del evento nuevo con `transactionId` (un reintento no lo duplica) o PATCH del que existe; si ya no está
     * (lo borraron o era de otro calendario), se crea otro. Con una reunión de Teams, el texto (`body`) no va en el
     * PATCH: reemplazarlo borra los datos de la reunión (https://learn.microsoft.com/graph/api/event-update, 0.77.0).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $onCreate  lo que solo va en un evento nuevo
     */
    private function write(BookingStaff $staff, Appointment $appointment, array $body, array $onCreate = []): Response
    {
        $id = $appointment->external_calendar_event_id;
        $teams = isset($body['isOnlineMeeting']) || $appointment->meeting_provider === 'teams';
        if ($id !== null) {
            $res = $this->http($staff)->patch(self::api('/me/events/'.rawurlencode($id)), $teams ? array_diff_key($body, ['body' => true]) : $body);
            if (! self::missing($res)) {
                return $res;
            }
        }

        // Con la fecha de la conexión: si la cita se quitó de este calendario y la persona vuelve a él, no es un reintento.
        $connected = (string) ($staff->calendar['connected_at'] ?? '');

        return $this->http($staff)->post(self::api('/me/events'), $body + $onCreate + [
            'transactionId' => 'igr-'.substr(hash('sha256', $appointment->id.':'.$staff->id.':'.($id ?? '').':'.$connected), 0, 32),
        ]);
    }

    private function http(BookingStaff $staff): PendingRequest
    {
        return Http::withToken($this->token($staff))->acceptJson()->timeout(8);
    }

    private function token(BookingStaff $staff): string
    {
        return app(ConnectionTokens::class)->accessToken($this->connection($staff) ?? throw ConnectionError::reconnect('Microsoft'));
    }

    private function connection(BookingStaff $staff): ?OAuthConnection
    {
        $id = $staff->calendar['connection_id'] ?? null;

        return is_string($id) && $id !== ''
            ? OAuthConnection::withoutWorkspaceScope()->where('workspace_id', $staff->workspace_id)->whereKey($id)->first()
            : null;
    }

    /** `{dateTime, timeZone}` de Graph (pedido en UTC con `Prefer`) a una fecha en UTC. */
    private static function utc(mixed $value): ?CarbonImmutable
    {
        if (! is_array($value) || ! is_string($value['dateTime'] ?? null)) {
            return null;
        }
        $zone = is_string($value['timeZone'] ?? null) && $value['timeZone'] !== '' ? $value['timeZone'] : 'UTC';
        try {
            return CarbonImmutable::parse($value['dateTime'], in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /** ¿El evento ya no está? 400 `ErrorInvalidIdMalformed`: el ID es de otro calendario (p. ej. de Google, antes de cambiar a Outlook). */
    private static function missing(Response $res): bool
    {
        return in_array($res->status(), [404, 410], true) || ($res->status() === 400 && self::graphCode($res) === 'ErrorInvalidIdMalformed');
    }

    /** El código de error de Graph (`error.code`), solo letras y números. */
    private static function graphCode(Response $res): ?string
    {
        $code = $res->json('error.code');

        return is_string($code) && preg_match('/^[A-Za-z0-9_]{1,80}$/', $code) === 1 ? $code : null;
    }

    private static function aboutOnlineMeeting(Response $res): bool
    {
        $text = mb_strtolower((string) json_encode($res->json('error') ?? $res->body()));

        return str_contains($text, 'onlinemeeting') || str_contains($text, 'online meeting') || str_contains($text, 'teams');
    }

    private static function api(string $path): string
    {
        return rtrim((string) config('igr-connections.microsoft.graph_url'), '/').$path;
    }
}
