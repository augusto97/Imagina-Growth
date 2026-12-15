<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

/**
 * El evento de una cita en el calendario de la persona y, si se pidió, el enlace de su reunión en línea.
 * `meetingError`: `not_allowed` (la cuenta no deja crear reuniones de ese tipo: el evento se creó sin ella) o
 * `pending` (el proveedor todavía la está creando: se vuelve a pedir en la siguiente sincronización).
 */
final readonly class CalendarEvent
{
    public const NOT_ALLOWED = 'not_allowed';

    public const PENDING = 'pending';

    public function __construct(
        public string $id,
        public ?string $meetingUrl = null,
        public ?string $meetingError = null,
    ) {}

    /** Solo enlaces https: lo que no lo sea no se manda a nadie. */
    public static function safeUrl(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && mb_strlen($url) <= 2000 && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }
}
