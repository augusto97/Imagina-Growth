<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use App\Domain\Bookings\Models\BookingStaff;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Lo que comparten Google y Outlook al invitar a alguien al evento de una cita (0.80.0). */
final class EventInvite
{
    /** Por qué Google dice 403 cuando solo hay que esperar (https://developers.google.com/workspace/calendar/api/guides/errors). */
    private const WAIT = ['rateLimitExceeded', 'userRateLimitExceeded'];

    /**
     * Los que todavía no están en el evento.
     *
     * @param  list<array{email: string, name: string}>  $guests
     * @param  array<int, mixed>  $there
     * @return list<array{email: string, name: string}>
     */
    public static function missing(array $guests, array $there): array
    {
        $emails = array_map(fn (mixed $email) => mb_strtolower(is_string($email) ? $email : ''), $there);

        return array_values(array_filter($guests, fn (array $g) => ! in_array($g['email'], $emails, true)));
    }

    /** ¿Aceptó la invitación? Lanza si falló por un rato, para que el trabajo lo reintente. */
    public static function accepted(Response $res, string $provider, BookingStaff $staff, string $reason): bool
    {
        if ($res->successful()) {
            return true;
        }
        if ($res->status() === 401 || $res->status() === 429 || $res->serverError() || in_array($reason, self::WAIT, true)) {
            throw new RuntimeException('invite '.$res->status());
        }
        Log::notice('igr.bookings.invite_refused', ['provider' => $provider, 'staff' => $staff->id, 'status' => $res->status(), 'reason' => mb_substr($reason, 0, 60)]);

        return false;
    }
}
