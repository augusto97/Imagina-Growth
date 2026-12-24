<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Workspaces\Models\Workspace;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * El único horario de atención del negocio (Configuración → Tu negocio), en `workspaces.settings.business_hours`. Desde
 * la 0.34.0 (A11) es **un horario por día**, en la hora local del espacio de trabajo, más «cerrado en festivos»:
 *
 *     {mon: "08:00-18:00", tue: …, sat: "09:00-13:00", sun: null, closed_holidays: true}
 *
 * Un día en null está cerrado. Lo usan el negocio y el agente por igual: cuándo atiende el agente «solo fuera de tu
 * horario», la bienvenida y la ausencia automáticas de la bandeja (y cuándo vuelve el equipo), «Mientras dormías» en
 * Inicio, el saludo del botón de WhatsApp y lo que el agente responde si le preguntan el horario. La ventana legal de
 * los envíos de marketing no sale de aquí: la fija la ley de cada país (`LegalWindow`) y este horario nunca la amplía.
 *
 * Lo guardado antes de la 0.34.0 (`{days, start, end}`: una franja para todos los días) se lee igual: cada día de la
 * lista con esa franja y los festivos cerrados, como funcionaba.
 */
final class BusinessHours
{
    /** Día ISO (1 = lunes … 7 = domingo) → llave guardada. */
    public const DAYS = [1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat', 7 => 'sun'];

    /** Lunes a viernes de 8:00 a 18:00, fines de semana y festivos cerrados. */
    public const DEFAULT = [
        'mon' => '08:00-18:00', 'tue' => '08:00-18:00', 'wed' => '08:00-18:00', 'thu' => '08:00-18:00', 'fri' => '08:00-18:00',
        'sat' => null, 'sun' => null, 'closed_holidays' => true,
    ];

    private const TIME = '([01]\d|2[0-3]):[0-5]\d';

    /**
     * Lo guardado, o null si el negocio todavía no lo definió.
     *
     * @return array<string, string|bool|null>|null
     */
    public static function of(Workspace $workspace): ?array
    {
        $saved = $workspace->setting('business_hours');

        return is_array($saved) ? self::normalize($saved) : null;
    }

    /**
     * Lo guardado o, sin nada, el de por defecto.
     *
     * @return array<string, string|bool|null>
     */
    public static function orDefault(Workspace $workspace): array
    {
        return self::of($workspace) ?? self::DEFAULT;
    }

    /**
     * Un horario por día con «cerrado en festivos». Acepta lo de antes (`{days, start, end}`) y franjas mal escritas o al
     * revés quedan como día cerrado.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<string, string|bool|null>
     */
    public static function normalize(array $value): array
    {
        if (self::isLegacy($value)) {
            return self::fromLegacy($value);
        }
        $out = [];
        foreach (self::DAYS as $key) {
            $out[$key] = self::range($value[$key] ?? null);
        }
        $out['closed_holidays'] = (bool) ($value['closed_holidays'] ?? true);

        return $out;
    }

    /** @param  array<array-key, mixed>  $value */
    public static function isLegacy(array $value): bool
    {
        return array_key_exists('days', $value) && array_intersect_key($value, array_flip(self::DAYS)) === [];
    }

    /**
     * La franja única de antes en cada día de la lista; los festivos, cerrados (así funcionaba).
     *
     * @param  array<array-key, mixed>  $value
     * @return array<string, string|bool|null>
     */
    public static function fromLegacy(array $value): array
    {
        $days = array_map('intval', (array) ($value['days'] ?? []));
        $valid = fn (mixed $v, string $fallback): string => is_string($v) && preg_match('/^'.self::TIME.'$/', $v) === 1 ? $v : $fallback;
        $range = self::range($valid($value['start'] ?? null, '08:00').'-'.$valid($value['end'] ?? null, '18:00'));
        $out = [];
        foreach (self::DAYS as $iso => $key) {
            $out[$key] = in_array($iso, $days, true) ? $range : null;
        }
        $out['closed_holidays'] = (bool) ($value['closed_holidays'] ?? true);

        return $out;
    }

    /**
     * La franja de un día ISO, o null si ese día está cerrado.
     *
     * @param  array<array-key, mixed>  $hours
     * @return array{start: string, end: string}|null
     */
    public static function on(array $hours, int $isoDay): ?array
    {
        $range = self::range($hours[self::DAYS[$isoDay] ?? ''] ?? null);
        if ($range === null) {
            return null;
        }
        [$start, $end] = explode('-', $range);

        return ['start' => $start, 'end' => $end];
    }

    /**
     * Los días que abre (1 = lunes … 7 = domingo).
     *
     * @param  array<array-key, mixed>  $hours
     * @return list<int>
     */
    public static function openDays(array $hours): array
    {
        return array_values(array_filter(array_keys(self::DAYS), fn (int $iso) => self::on($hours, $iso) !== null));
    }

    /**
     * La hora más temprana a la que abre y la más tarde a la que cierra en la semana (para quien solo entiende una
     * franja, como el botón de WhatsApp del plugin).
     *
     * @param  array<array-key, mixed>  $hours
     * @return array{start: string, end: string}|null
     */
    public static function span(array $hours): ?array
    {
        $ranges = array_values(array_filter(array_map(fn (int $iso) => self::on($hours, $iso), array_keys(self::DAYS))));
        if ($ranges === []) {
            return null;
        }

        return ['start' => min(array_column($ranges, 'start')), 'end' => max(array_column($ranges, 'end'))];
    }

    /** @param  array<array-key, mixed>  $hours */
    public static function closedOnHolidays(array $hours): bool
    {
        return (bool) ($hours['closed_holidays'] ?? true);
    }

    /**
     * ¿Ese día (local) está cerrado todo el día? Cerrado ese día de la semana o festivo con «cerrado en festivos».
     *
     * @param  array<array-key, mixed>  $hours
     */
    public static function closedAllDay(Workspace $workspace, array $hours, CarbonInterface $localDay): bool
    {
        if (self::on($hours, $localDay->dayOfWeekIso) === null) {
            return true;
        }

        return self::closedOnHolidays($hours) && Holidays::isHoliday((string) ($workspace->country ?: 'CO'), $localDay);
    }

    /**
     * ¿Atiende en ese momento? En la hora local del espacio de trabajo.
     *
     * @param  array<array-key, mixed>  $hours
     */
    public static function isOpen(Workspace $workspace, array $hours, ?CarbonInterface $now = null): bool
    {
        $local = CarbonImmutable::instance($now ?? now())->setTimezone(self::timezone($workspace));
        if (self::closedAllDay($workspace, $hours, $local)) {
            return false;
        }
        $range = self::on($hours, $local->dayOfWeekIso);
        $time = $local->format('H:i');

        return $range !== null && $time >= $range['start'] && $time < $range['end'];
    }

    /**
     * A qué hora cierra hoy si está abierto en ese momento; null si ya cerró o no abre hoy (0.78.0).
     *
     * @param  array<array-key, mixed>  $hours
     */
    public static function closing(Workspace $workspace, array $hours, ?CarbonInterface $now = null): ?CarbonImmutable
    {
        $local = CarbonImmutable::instance($now ?? now())->setTimezone(self::timezone($workspace));
        $range = self::isOpen($workspace, $hours, $local) ? self::on($hours, $local->dayOfWeekIso) : null;

        return $range === null ? null : $local->setTimeFromTimeString($range['end']);
    }

    /**
     * La próxima apertura después de `now` (hasta tres semanas), o null si no abre nunca.
     *
     * @param  array<array-key, mixed>  $hours
     */
    public static function nextOpening(Workspace $workspace, array $hours, CarbonInterface $now): ?CarbonImmutable
    {
        $local = CarbonImmutable::instance($now)->setTimezone(self::timezone($workspace));
        for ($i = 0; $i < 21; $i++) {
            $day = $local->startOfDay()->addDays($i);
            $range = self::on($hours, $day->dayOfWeekIso);
            if ($range === null || self::closedAllDay($workspace, $hours, $day)) {
                continue;
            }
            [$h, $m] = array_map('intval', explode(':', $range['start']));
            $open = $day->setTime($h, $m);
            if ($open->greaterThan($local)) {
                return $open;
            }
        }

        return null;
    }

    /**
     * El momento en que habrán pasado esos minutos de horario abierto (0.87.0, la espera de una pregunta al equipo): cerrado,
     * empieza a contar cuando abre, y lo que falte al cerrar sigue al abrir. Sin horario o sin ningún día de atención, corre
     * siempre.
     *
     * @param  array<array-key, mixed>|null  $hours
     */
    public static function openMinutesLater(Workspace $workspace, ?array $hours, CarbonInterface $from, int $minutes): CarbonImmutable
    {
        $start = CarbonImmutable::instance($from)->setTimezone(self::timezone($workspace));
        if ($hours === null || $minutes <= 0) {
            return $start->addMinutes(max(0, $minutes));
        }
        [$at, $left] = [$start, $minutes * 60];
        while (true) {
            $closing = self::closing($workspace, $hours, $at);
            if ($closing !== null) {
                $open = max(0, $closing->getTimestamp() - $at->getTimestamp());
                if ($left <= $open) {
                    return $at->addSeconds($left);
                }
                [$at, $left] = [$closing, $left - $open];
            }
            $next = self::nextOpening($workspace, $hours, $at);
            if ($next === null) {
                return $start->addMinutes($minutes);
            }
            $at = $next;
        }
    }

    /**
     * Lo contrario de `openMinutesLater` (0.93.0): el inicio más tardío con el que, a esta hora, ya pasaron esos minutos de horario
     * abierto. Con él la base busca lo que ya cumplió su tiempo comparando una fecha, sin calcular la de cada fila: algo venció a esta
     * hora si, y solo si, empezó en ese momento o antes.
     *
     * @param  array<array-key, mixed>|null  $hours
     */
    public static function openMinutesEarlier(Workspace $workspace, ?array $hours, CarbonInterface $at, int $minutes): CarbonImmutable
    {
        $end = CarbonImmutable::instance($at)->setTimezone(self::timezone($workspace));
        if ($hours === null || $minutes <= 0) {
            return $end->subMinutes(max(0, $minutes));
        }
        $left = $minutes * 60;
        // Los mismos 21 días seguidos sin abrir con los que `nextOpening` se da por vencido: sin días de atención, corre siempre.
        for ($i = 0, $shut = 0; $shut <= 21; $i++) {
            $day = $end->startOfDay()->subDays($i);
            $range = self::on($hours, $day->dayOfWeekIso);
            if ($range === null || self::closedAllDay($workspace, $hours, $day)) {
                $shut++;

                continue;
            }
            $shut = 0;
            [$sh, $sm] = array_map('intval', explode(':', $range['start']));
            [$eh, $em] = array_map('intval', explode(':', $range['end']));
            $from = $day->setTime($sh, $sm);
            $to = $day->setTime($eh, $em)->min($end);
            $open = $to->getTimestamp() - $from->getTimestamp();
            if ($open <= 0) {
                continue; // hoy todavía no ha abierto
            }
            if ($left <= $open) {
                return $to->subSeconds($left);
            }
            $left -= $open;
        }

        return $end->subMinutes($minutes);
    }

    /**
     * Las franjas de atención de los últimos días hasta hoy (en la zona del espacio de trabajo), de la más vieja a la más
     * nueva.
     *
     * @param  array<array-key, mixed>  $hours
     * @return list<array{from: CarbonImmutable, to: CarbonImmutable}>
     */
    public static function intervals(Workspace $workspace, array $hours, CarbonImmutable $now, int $days): array
    {
        $now = $now->setTimezone(self::timezone($workspace));
        $out = [];
        for ($i = $days; $i >= 0; $i--) {
            $day = $now->startOfDay()->subDays($i);
            $range = self::on($hours, $day->dayOfWeekIso);
            if ($range === null || self::closedAllDay($workspace, $hours, $day)) {
                continue;
            }
            [$sh, $sm] = array_map('intval', explode(':', $range['start']));
            [$eh, $em] = array_map('intval', explode(':', $range['end']));
            $out[] = ['from' => $day->setTime($sh, $sm), 'to' => $day->setTime($eh, $em)];
        }

        return $out;
    }

    /**
     * El horario en palabras, agrupando los días seguidos con la misma franja: «lunes a viernes de 8:00 a 18:00;
     * sábado de 9:00 a 13:00; domingo cerrado. Los festivos, cerrado». Lo lee el agente con IA (y sus cifras cuentan como
     * hechos al revisar lo que responde) y el perfil de WhatsApp Business.
     *
     * @param  array<array-key, mixed>  $hours
     */
    public static function describe(array $hours): string
    {
        // Los días seguidos con la misma franja (o cerrados) van juntos.
        $parts = [];
        $from = 1;
        foreach (array_keys(self::DAYS) as $iso) {
            $range = self::on($hours, $iso);
            if ($iso < 7 && self::on($hours, $iso + 1) === $range) {
                continue;
            }
            $parts[] = self::groupWords($from, $iso, $range);
            $from = $iso + 1;
        }
        $text = ucfirst(implode('; ', $parts)).'.';

        return $text.' '.(self::closedOnHolidays($hours) ? __('Los festivos, cerrado.') : __('Los festivos se atiende en el horario normal.'));
    }

    /**
     * Un grupo de días en palabras: «lunes a jueves de 8:00 a 18:00», «sábado y domingo cerrado».
     *
     * @param  array{start: string, end: string}|null  $range
     */
    private static function groupWords(int $from, int $to, ?array $range): string
    {
        $days = match (true) {
            $from === $to => self::dayName($from),
            $to - $from === 1 => __(':a y :b', ['a' => self::dayName($from), 'b' => self::dayName($to)]),
            default => __(':a a :b', ['a' => self::dayName($from), 'b' => self::dayName($to)]),
        };

        return $range === null
            ? __(':dias cerrado', ['dias' => $days])
            : __(':dias de :desde a :hasta', ['dias' => $days, 'desde' => self::clock($range['start']), 'hasta' => self::clock($range['end'])]);
    }

    /** «08:00» → «8:00». */
    public static function clock(string $hhmm): string
    {
        return ltrim(substr($hhmm, 0, 2), '0') === '' ? '0'.substr($hhmm, 2) : ltrim(substr($hhmm, 0, 2), '0').substr($hhmm, 2);
    }

    public static function dayName(int $iso): string
    {
        return match ($iso) {
            1 => __('lunes'), 2 => __('martes'), 3 => __('miércoles'), 4 => __('jueves'), 5 => __('viernes'), 6 => __('sábado'), default => __('domingo'),
        };
    }

    public static function timezone(Workspace $workspace): string
    {
        return (string) ($workspace->timezone ?: 'America/Bogota');
    }

    /** «HH:MM-HH:MM» con la apertura antes del cierre, o null. */
    private static function range(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = ($value['open'] ?? true) === false ? null : ($value['start'] ?? '').'-'.($value['end'] ?? '');
        }
        if (! is_string($value) || preg_match('/^('.self::TIME.')-('.self::TIME.')$/', $value, $m) !== 1) {
            return null;
        }

        return $m[1] < $m[3] ? $m[1].'-'.$m[3] : null;
    }
}
