<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * El calendario de una persona de la agenda (M18): Google Calendar (`GoogleCalendar`) o el de Outlook y Microsoft 365
 * (`OutlookCalendar`, 0.60.0). `StaffCalendar` elige cuál según lo que conectó la persona.
 */
interface CalendarDriver
{
    /** Eventos que `locate` busca uno por uno en cada pasada: los que no salieron en el rango. */
    public const ONE_BY_ONE = 20;

    /**
     * Lo ocupado entre las dos fechas, en UTC. Lanza si el calendario no responde (quien llama decide).
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function busy(BookingStaff $staff, CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * La pregunta de `busy`, para mandarla junto con las de otras personas (0.84.0, `BusyTimes`): renueva el acceso si hace falta y
     * devuelve cómo se manda. Lanza si no hay acceso.
     *
     * @return Closure(PendingRequest): mixed
     */
    public function busyQuestion(BookingStaff $staff, CarbonImmutable $from, CarbonImmutable $to): Closure;

    /**
     * Lo ocupado, según esa respuesta. Lanza si el calendario no la dio.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function busyAnswer(BookingStaff $staff, Response $res): array;

    /**
     * Crea o actualiza el evento de la cita. Con `$meeting` (`google_meet` o `teams`, de `BookingService::MEETING_PROVIDERS`)
     * pide además la reunión en línea si la cita todavía no tiene su enlace. `$tell` (0.80.0): si el evento ya tiene
     * invitados, que se enteren del cambio; false cuando solo se actualiza el texto. Microsoft les avisa siempre.
     */
    public function upsert(BookingStaff $staff, Appointment $appointment, BookingService $service, ?string $meeting = null, bool $tell = false): CalendarEvent;

    /**
     * Invita a esas personas al evento que ya está escrito (0.80.0), sin quitar a las que alguien agregó a mano. Devuelve
     * false si el calendario no lo acepta (un correo malo, el tope de invitados de la cuenta, el evento ya no está); lanza
     * si falla por un rato.
     *
     * @param  list<array{email: string, name: string}>  $guests
     */
    public function invite(BookingStaff $staff, string $eventId, array $guests): bool;

    /**
     * Dónde están ahora esos eventos (0.80.0): `[inicio, fin]` en UTC o null si la persona lo borró. El que no se pudo
     * saber no viene. Solo se leen el ID y las horas: nada más de lo que la persona tiene en su calendario. Lanza si el
     * calendario no responde.
     *
     * @param  list<string>  $eventIds
     * @return array<string, array{0: CarbonImmutable, 1: CarbonImmutable}|null>
     */
    public function locate(BookingStaff $staff, array $eventIds, CarbonImmutable $from, CarbonImmutable $to): array;

    /** Borra el evento; si ya no existe, no es error. Con `$tell`, sus invitados reciben la cancelación (Microsoft la manda siempre). */
    public function delete(BookingStaff $staff, string $eventId, bool $tell = false): void;

    /**
     * Borra varios eventos a la vez, al cambiar de calendario (0.77.0). Lanza solo si el acceso ya no sirve.
     *
     * @param  list<string>  $eventIds
     * @return int cuántos ya no están
     */
    public function deleteMany(BookingStaff $staff, array $eventIds): int;

    /** Quita el calendario de la persona (y la conexión común, si la hay). */
    public function disconnect(BookingStaff $staff): void;
}
