<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Google;

use App\Domain\Bookings\Calendars\BusyLookupFailed;
use App\Domain\Bookings\Calendars\CalendarDriver;
use App\Domain\Bookings\Calendars\StaffCalendar;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Connections\Support\ConnectionError;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lo ocupado en el calendario de cada persona (Google o, desde la 0.60.0, Outlook), en caché 5 minutos.
 *
 * Con alguien mirando la página (0.84.0): se pregunta por todas las personas a la vez, con `SECONDS` de tope. Si un calendario no
 * responde no se vuelve a preguntar en un minuto y se usa lo último que respondió (hasta un día): antes la página esperaba 8 segundos por
 * persona en cada visita y ofrecía las horas ocupadas. Si sigue así media hora, la agenda lo dice (`problem`).
 */
final class BusyTimes
{
    /** Lo que se le espera a un calendario. */
    public const SECONDS = 3;

    private const FRESH = 300;

    /** Después de una falla, cuánto se espera para volver a preguntar. */
    private const REST = 60;

    /** Cuánto sirve lo último que respondió, y cuántos rangos se guardan (el mes de la página y los días de una hora elegida). */
    private const KEEP = 86400;

    private const WINDOWS = 6;

    /** Segundos sin responder para avisarlo. */
    private const DOWN_AFTER = 1800;

    /** Cuánto dura el aviso de «no ve tu disponibilidad» sin otra consulta que lo confirme. */
    private const PROBLEM_SECONDS = 86400;

    public function __construct(private readonly StaffCalendar $calendars) {}

    /**
     * `permission` si el calendario de la persona no deja leer su disponibilidad; `down` si lleva más de media hora sin responder
     * (0.84.0); null si no se sabe de un problema.
     */
    public static function problem(BookingStaff $staff): ?string
    {
        if (! $staff->calendarConnected()) {
            return null;
        }
        if (Cache::get(self::key($staff, 'busyproblem')) === 'permission') {
            return 'permission';
        }

        return self::downSince($staff) !== null ? 'down' : null;
    }

    /** Desde cuándo no responde su calendario, si ya lleva `DOWN_AFTER` y la última falla es de ahora. */
    public static function downSince(BookingStaff $staff): ?CarbonImmutable
    {
        [$since, $last] = self::down($staff);

        return $last - $since >= self::DOWN_AFTER && now()->getTimestamp() - $last < self::DOWN_AFTER ? CarbonImmutable::createFromTimestampUTC($since) : null;
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> */
    public function forStaff(BookingStaff $staff, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(fn (array $b) => [CarbonImmutable::createFromTimestampUTC($b[0]), CarbonImmutable::createFromTimestampUTC($b[1])],
            $this->forMany([$staff->id => [$staff, $from, $to]])[$staff->id]);
    }

    /**
     * @param  array<string, array{0: BookingStaff, 1: CarbonImmutable, 2: CarbonImmutable}>  $asks  por ID
     * @return array<string, list<array{0: int, 1: int}>> lo ocupado de cada una, en segundos
     */
    public function forMany(array $asks): array
    {
        $out = [];
        $drivers = [];
        foreach ($asks as $id => [$staff]) {
            $driver = $this->calendars->driver($staff);
            if ($driver === null) {
                $out[$id] = [];
            } else {
                $drivers[$id] = $driver;
            }
        }
        $asks = array_intersect_key($asks, $drivers);
        foreach ($asks as $id => [$staff, $from, $to]) {
            /** @var list<array{0: int, 1: int}>|null $known */
            $known = Cache::get(self::key($staff, 'busy').':'.$from->getTimestamp().':'.$to->getTimestamp());
            if ($known !== null || Cache::has(self::key($staff, 'busyrest'))) {
                $out[$id] = $known ?? self::lastKnown($staff, $from, $to);
                unset($asks[$id]);
            }
        }

        return $out + ($asks !== [] ? $this->ask($asks, $drivers) : []);
    }

    /**
     * @param  array<string, array{0: BookingStaff, 1: CarbonImmutable, 2: CarbonImmutable}>  $asks
     * @param  array<string, CalendarDriver>  $drivers
     * @return array<string, list<array{0: int, 1: int}>>
     */
    private function ask(array $asks, array $drivers): array
    {
        $questions = [];
        $failed = [];
        $until = microtime(true) + self::SECONDS;
        foreach ($asks as $id => [$staff, $from, $to]) {
            try {
                // Renovar el acceso también llama al calendario: si eso ya se llevó el tiempo, a los demás se les pregunta después.
                $questions[$id] = microtime(true) < $until ? $drivers[$id]->busyQuestion($staff, $from, $to) : throw new BusyLookupFailed('sin tiempo');
            } catch (Throwable $e) {
                $failed[$id] = $e;
            }
        }
        $answers = [];
        try {
            $answers = $questions === [] ? [] : Http::pool(fn (Pool $pool) => array_map(
                fn (string $id, Closure $question) => $question($pool->as($id)->connectTimeout(2)->timeout(self::SECONDS)), array_keys($questions), $questions));
        } catch (Throwable $e) {
            $failed += array_fill_keys(array_keys($questions), $e);
        }
        $out = [];
        foreach ($asks as $id => [$staff, $from, $to]) {
            try {
                $answer = $answers[$id] ?? null;
                $busy = $answer instanceof Response ? $drivers[$id]->busyAnswer($staff, $answer) : throw $failed[$id] ?? ($answer instanceof Throwable ? $answer : new BusyLookupFailed('sin respuesta'));
                $out[$id] = self::remember($staff, $from, $to, array_map(fn (array $b) => [$b[0]->getTimestamp(), $b[1]->getTimestamp()], $busy));
            } catch (Throwable $e) {
                $out[$id] = self::failed($staff, $from, $to, $e);
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $busy
     * @return list<array{0: int, 1: int}>
     */
    private static function remember(BookingStaff $staff, CarbonImmutable $from, CarbonImmutable $to, array $busy): array
    {
        [$a, $b] = [$from->getTimestamp(), $to->getTimestamp()];
        Cache::put(self::key($staff, 'busy').':'.$a.':'.$b, $busy, self::FRESH);
        $others = array_filter(self::windows($staff), fn (array $w): bool => $w[0] < $a || $w[1] > $b); // los que este ya cubre sobran
        Cache::put(self::key($staff, 'busylast'), array_slice([[$a, $b, $busy], ...$others], 0, self::WINDOWS), self::KEEP);
        foreach (['busyproblem', 'busyrest', 'busydown'] as $mark) {
            Cache::forget(self::key($staff, $mark));
        }

        return $busy;
    }

    /** @return list<array{0: int, 1: int}> lo que se sabía de esas fechas */
    private static function failed(BookingStaff $staff, CarbonImmutable $from, CarbonImmutable $to, Throwable $e): array
    {
        Log::warning('igr.bookings.busy_failed', ['staff' => $staff->id, 'error' => class_basename($e)]);
        if ($e instanceof BusyLookupFailed && $e->permission) {
            // La agenda lo dice en la persona: sin esto, ofrecería horarios encima de sus reuniones (0.69.8).
            Cache::put(self::key($staff, 'busyproblem'), 'permission', self::PROBLEM_SECONDS);
        } elseif (! ($e instanceof ConnectionError && $e->permanent)) {
            $now = now()->getTimestamp();
            [$since, $last] = self::down($staff);
            Cache::put(self::key($staff, 'busyrest'), 1, self::REST);
            Cache::put(self::key($staff, 'busydown'), [$last > 0 && $now - $last < self::DOWN_AFTER ? $since : $now, $now], self::KEEP);
        }

        return self::lastKnown($staff, $from, $to);
    }

    /**
     * Lo que se sabía de esas fechas la última vez que su calendario respondió: el rango más nuevo que las cubre o, si ninguno las
     * cubre, lo que haya de cada uno.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function lastKnown(BookingStaff $staff, CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$a, $b] = [$from->getTimestamp(), $to->getTimestamp()];
        $out = [];
        foreach (self::windows($staff) as [$start, $end, $busy]) {
            $inside = array_values(array_filter($busy, fn (array $x): bool => $x[0] < $b && $x[1] > $a));
            if ($start <= $a && $end >= $b) {
                return $inside;
            }
            $out = [...$out, ...$inside];
        }

        return $out;
    }

    /** @return list<array{0: int, 1: int, 2: list<array{0: int, 1: int}>}> desde, hasta y lo ocupado, el más nuevo primero */
    private static function windows(BookingStaff $staff): array
    {
        $saved = Cache::get(self::key($staff, 'busylast'));

        return is_array($saved) ? array_values($saved) : [];
    }

    /** @return array{0: int, 1: int} desde cuándo falla y la última falla; 0 y 0 si responde */
    private static function down(BookingStaff $staff): array
    {
        $down = Cache::get(self::key($staff, 'busydown'));

        return is_array($down) ? [(int) $down[0], (int) $down[1]] : [0, 0];
    }

    /** Lo guardado es del calendario conectado: al reconectarlo o cambiarlo (0.77.0) no se usa lo del anterior. */
    private static function key(BookingStaff $staff, string $what): string
    {
        $at = $staff->calendar['connected_at'] ?? null;

        return RedisKey::for($staff->workspace_id, $what.':'.$staff->id.(is_string($at) ? ':'.substr(sha1($at), 0, 8) : ''));
    }
}
