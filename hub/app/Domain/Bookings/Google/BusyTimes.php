<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Google;

use App\Domain\Bookings\Calendars\BusyLookupFailed;
use App\Domain\Bookings\Calendars\StaffCalendar;
use App\Domain\Bookings\Models\BookingStaff;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lo ocupado en el calendario de una persona (Google o, desde la 0.60.0, Outlook), en caché 5 minutos; si el calendario
 * falla, no bloquea nada.
 */
final class BusyTimes
{
    /** Cuánto dura el aviso de «no ve tu disponibilidad» sin otra consulta que lo confirme. */
    private const PROBLEM_SECONDS = 86400;

    public function __construct(private readonly StaffCalendar $calendars) {}

    /** `permission` si el calendario de la persona no deja leer su disponibilidad; null si no se sabe de un problema. */
    public static function problem(BookingStaff $staff): ?string
    {
        if (! $staff->calendarConnected()) {
            return null;
        }
        $value = Cache::get(self::problemKey($staff));

        return $value === 'permission' ? 'permission' : null;
    }

    private static function problemKey(BookingStaff $staff): string
    {
        return RedisKey::for($staff->workspace_id, 'busyproblem:'.$staff->id.self::mark($staff));
    }

    /** Lo guardado es del calendario conectado: al reconectarlo o cambiarlo (0.77.0) no se usa lo del anterior. */
    private static function mark(BookingStaff $staff): string
    {
        $at = $staff->calendar['connected_at'] ?? null;

        return is_string($at) ? ':'.substr(sha1($at), 0, 8) : '';
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> */
    public function forStaff(BookingStaff $staff, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $driver = $this->calendars->driver($staff);
        if ($driver === null) {
            return [];
        }
        $key = RedisKey::for($staff->workspace_id, 'busy:'.$staff->id.self::mark($staff).':'.$from->getTimestamp().':'.$to->getTimestamp());
        try {
            $rows = Cache::remember($key, 300, fn () => array_map(fn (array $b) => [$b[0]->toIso8601String(), $b[1]->toIso8601String()],
                $driver->busy($staff, $from, $to)));
        } catch (Throwable $e) {
            Log::warning('igr.bookings.busy_failed', ['staff' => $staff->id, 'error' => class_basename($e)]);
            if ($e instanceof BusyLookupFailed && $e->permission) {
                // La agenda lo dice en la persona: sin esto, ofrecería horarios encima de sus reuniones (0.69.8).
                Cache::put(self::problemKey($staff), 'permission', self::PROBLEM_SECONDS);
            }

            return [];
        }
        Cache::forget(self::problemKey($staff));

        return array_map(fn (array $b) => [CarbonImmutable::parse($b[0]), CarbonImmutable::parse($b[1])], (array) $rows);
    }
}
