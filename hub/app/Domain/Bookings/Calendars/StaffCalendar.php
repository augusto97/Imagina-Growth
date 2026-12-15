<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use App\Domain\Bookings\Google\GoogleCalendar;
use App\Domain\Bookings\Microsoft\OutlookCalendar;
use App\Domain\Bookings\Models\BookingStaff;

/**
 * **El** calendario de una persona de la agenda (0.60.0): Google o Microsoft según lo que conectó
 * (`booking_staff.calendar.provider`, `BookingStaff::calendarProvider`) y solo si esa app de la plataforma está configurada.
 */
final class StaffCalendar
{
    public const PROVIDERS = ['google', 'microsoft'];

    public function __construct(private readonly GoogleCalendar $google, private readonly OutlookCalendar $outlook) {}

    /** @return array{google: bool, microsoft: bool} qué calendarios se pueden conectar en esta instalación */
    public static function available(): array
    {
        return ['google' => GoogleCalendar::configured(), 'microsoft' => OutlookCalendar::configured()];
    }

    public static function configured(string $provider): bool
    {
        return self::available()[$provider] ?? false;
    }

    /** El calendario conectado de la persona, o null si no tiene o su app ya no está configurada. */
    public function driver(BookingStaff $staff): ?CalendarDriver
    {
        $provider = $staff->calendarProvider();
        if ($provider === null || ! self::configured($provider)) {
            return null;
        }

        return $this->for($provider);
    }

    public function for(string $provider): CalendarDriver
    {
        return $provider === 'microsoft' ? $this->outlook : $this->google;
    }

    /** Quita el calendario de la persona sea cual sea (también revoca la conexión común). */
    public function disconnect(BookingStaff $staff): void
    {
        $this->for($staff->calendarProvider() ?? 'google')->disconnect($staff);
    }

    /** URL para conectar el calendario de ese proveedor. */
    public function connectUrl(string $provider, BookingStaff $staff, string $userId): string
    {
        return $provider === 'microsoft' ? $this->outlook->connectUrl($staff, $userId) : $this->google->connectUrl($staff, $userId);
    }
}
