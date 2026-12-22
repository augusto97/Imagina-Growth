<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use Carbon\CarbonImmutable;

/**
 * El calendario de una persona de la agenda (M18): Google Calendar (`GoogleCalendar`) o el de Outlook y Microsoft 365
 * (`OutlookCalendar`, 0.60.0). `StaffCalendar` elige cuál según lo que conectó la persona.
 */
interface CalendarDriver
{
    /**
     * Lo ocupado entre las dos fechas, en UTC. Lanza si el calendario no responde (quien llama decide).
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function busy(BookingStaff $staff, CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * Crea o actualiza el evento de la cita. Con `$meeting` (`google_meet` o `teams`, de `BookingService::MEETING_PROVIDERS`)
     * pide además la reunión en línea si la cita todavía no tiene su enlace.
     */
    public function upsert(BookingStaff $staff, Appointment $appointment, BookingService $service, ?string $meeting = null): CalendarEvent;

    /** Borra el evento; si ya no existe, no es error. */
    public function delete(BookingStaff $staff, string $eventId): void;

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
