<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Microsoft;

use App\Domain\Bookings\Calendars\BusyLookupFailed;
use App\Domain\Bookings\Calendars\CalendarDriver;
use App\Domain\Bookings\Calendars\CalendarEvent;
use App\Domain\Bookings\Calendars\EventPool;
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
 * `allowedOnlineMeetingProviders` del calendario, y también que la cuenta tenga un buzón de Exchange Online. Sin datos del cliente en el evento: el servicio y el ID de la cita.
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
        $url = self::api('/me/calendarView').'?'.http_build_query([
            'startDateTime' => $from->utc()->toIso8601ZuluString(),
            'endDateTime' => $to->utc()->toIso8601ZuluString(),
            '$select' => 'start,end,showAs,isCancelled',
            '$top' => 100,
        ], '', '&', PHP_QUERY_RFC3986);
        $out = [];
        for ($page = 0; $page < self::BUSY_PAGES && $url !== null; $page++) {
            $res = $this->http($staff)->withHeaders(['Prefer' => 'outlook.timezone="UTC"'])->get($url);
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
            $url = is_string($next) && str_starts_with($next, self::api('/')) ? $next : null;
        }

        return $out;
    }

    /** Crea o actualiza el evento de la cita y, con `$meeting = teams`, su reunión de Microsoft Teams. */
    public function upsert(BookingStaff $staff, Appointment $appointment, BookingService $service, ?string $meeting = null): CalendarEvent
    {
        $body = [
            'subject' => $service->name,
            'body' => ['contentType' => 'text', 'content' => __('Cita agendada con Imagina Growth (:id).', ['id' => $appointment->publicId()])],
            'start' => ['dateTime' => CarbonImmutable::instance($appointment->starts_at)->utc()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => CarbonImmutable::instance($appointment->ends_at)->utc()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
        ];
        $wantsTeams = $meeting === 'teams' && ($appointment->meeting_url === null || $appointment->meeting_provider !== 'teams');
        $withTeams = $wantsTeams ? $body + ['isOnlineMeeting' => true, 'onlineMeetingProvider' => 'teamsForBusiness'] : $body;

        // Un evento nuevo de una cita que ya tenía enlace (p. ej. al cambiar de calendario) lo lleva a la vista (0.77.0).
        $link = ! $wantsTeams && $appointment->meeting_url !== null ? ['location' => ['displayName' => $appointment->meeting_url]] : [];
        $res = $this->write($staff, $appointment, $withTeams, $link);
        $error = null;
        if ($wantsTeams && $res->status() === 400 && self::aboutOnlineMeeting($res)) {
            Log::notice('igr.bookings.teams_not_allowed', ['staff' => $staff->id, 'appointment' => $appointment->publicId()]);
            $res = $this->write($staff, $appointment, $body);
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

    public function delete(BookingStaff $staff, string $eventId): void
    {
        $res = $this->http($staff)->delete(self::api('/me/events/'.rawurlencode($eventId)));
        if (! $res->successful() && $res->status() !== 404 && $res->status() !== 410 && ! ($res->status() === 400 && self::graphCode($res) === 'ErrorInvalidIdMalformed')) {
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
     * (lo borraron o era de otro calendario), se crea otro. El texto (`body`) no va en el PATCH: siempre es el mismo y
     * reemplazarlo borra los datos de la reunión de Teams (https://learn.microsoft.com/graph/api/event-update, 0.77.0).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $onCreate  lo que solo va en un evento nuevo
     */
    private function write(BookingStaff $staff, Appointment $appointment, array $body, array $onCreate = []): Response
    {
        $id = $appointment->external_calendar_event_id;
        if ($id !== null) {
            $res = $this->http($staff)->patch(self::api('/me/events/'.rawurlencode($id)), array_diff_key($body, ['body' => true]));
            // 400 ErrorInvalidIdMalformed: el ID es de otro calendario (p. ej. de Google, antes de cambiar a Outlook).
            if ($res->status() !== 404 && $res->status() !== 410 && ! ($res->status() === 400 && self::graphCode($res) === 'ErrorInvalidIdMalformed')) {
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
