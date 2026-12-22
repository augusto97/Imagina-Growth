<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Una fecha o una hora dicha en palabras, sin IA (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.6): «hoy», «mañana en
 * la tarde», «el viernes a las 3», «el 15 de enero», «la otra semana». Todo en la hora del negocio.
 */
final readonly class SpokenMoment
{
    private const DAYS = ['lunes' => 1, 'martes' => 2, 'miercoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sabado' => 6, 'domingo' => 7];

    private const MONTHS = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7, 'agosto' => 8,
        'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];

    private const DAY = '(lunes|martes|miercoles|jueves|viernes|sabado|domingo)';

    /** «el viernes no puedo»: el día que nombra es justo el que no quiere. */
    private const REFUSES = '/\bno\s+(?:me\s+)?(?:puedo|sirven?|queda|alcanzo|estoy|tengo\s+(?:tiempo|espacio))\b|\bmenos\s+(?:el|los)\b/';

    private const OTHERS = '/\b(?:otr[oa]s?\s+(?:dias?|fechas?|horas?|horarios?|opcion(?:es)?)|mas\s+(?:adelante|horarios|opciones|dias)|ningun[oa]?(?:\s+de\s+es[oa]s)?|no\s+me\s+sirven?)\b/';

    /**
     * @param  string|null  $date  el día (`AAAA-MM-DD`) o, con `$until`, el primero del rango; null: sin día
     * @param  string|null  $until  el día después del último («esta semana»)
     * @param  'any'|'morning'|'afternoon'|'evening'  $part
     * @param  string|null  $time  `HH:MM`
     * @param  bool  $others  quiere ver otros horarios, sin decir cuándo
     */
    public function __construct(
        public ?string $date = null,
        public ?string $until = null,
        public string $part = 'any',
        public ?string $time = null,
        public bool $others = false,
    ) {}

    /** ¿Habla de un día que no le sirve? Entonces hay que entender qué quiere, no tomar ese día. */
    public static function refuses(string $text): bool
    {
        return preg_match(self::REFUSES, self::plain($text)) === 1;
    }

    /** Lo que pidió, o null si no dice nada de cuándo. `$now` va en la hora del negocio. */
    public static function read(string $text, CarbonImmutable $now): ?self
    {
        $t = self::plain($text);
        [$time, $t] = self::time($t);
        [$part, $t] = self::part($t);
        if ($time !== null && in_array($part, ['afternoon', 'evening'], true) && (int) substr($time, 0, 2) < 12) {
            $time = sprintf('%02d:%s', (int) substr($time, 0, 2) + 12, substr($time, 3)); // «en la noche, a las 8»
        }
        if ($time !== null) {
            $part = 'any'; // la hora ya dice la parte del día
        }
        $range = self::range($t, $now);
        if ($range !== null) {
            return new self($range[0]->toDateString(), $range[1]->toDateString(), $part, $time);
        }
        $day = self::day($t, $now);
        if ($day !== null) {
            return new self($day->toDateString(), null, $part, $time);
        }
        if ($time !== null || $part !== 'any') {
            return new self(part: $part, time: $time);
        }
        if (preg_match(self::OTHERS, $t) === 1) {
            return new self(others: true);
        }

        return preg_match('/\b(?:cualquier\s+(?:dia|hora|horario|momento)|cuando\s+(?:sea|puedan|haya)|lo\s+(?:mas\s+pronto|antes\s+posible)|cuanto\s+antes|el\s+primero\s+que)\b/', $t) === 1 ? new self : null;
    }

    /**
     * La fecha de una respuesta («¿para cuándo lo necesitas?», «¿desde cuándo pasa?»): a diferencia de una cita, puede ser
     * de antes. Null si no hay una.
     */
    public static function date(string $text, CarbonImmutable $now): ?string
    {
        $t = self::plain($text);
        [, $t] = self::part(self::time($t)[1]);
        $today = $now->startOfDay();
        if (preg_match('/\bant(?:es\s+de\s+)?ayer\b/', $t) === 1) {
            return $today->subDays(2)->toDateString();
        }
        if (preg_match('/\bayer\b/', $t) === 1) {
            return $today->subDay()->toDateString();
        }
        if (preg_match('/\bhace\s+(\d{1,3}|un[oa]?)\s+(dia|semana|mes|ano)(?:s|es)?\b/', $t, $m) === 1) {
            $n = is_numeric($m[1]) ? (int) $m[1] : 1;

            $day = match ($m[2]) {
                'dia' => $today->subDays($n), 'semana' => $today->subWeeks($n), 'mes' => $today->subMonthsNoOverflow($n), default => $today->subYearsNoOverflow($n),
            };

            return $day->toDateString();
        }
        // «desde el lunes», «el viernes pasado»: el último, no el que viene.
        if (preg_match('/\b(?:desde|pasad[oa])\b/', $t) === 1 && preg_match('/\b'.self::DAY.'\b/', $t, $m) === 1) {
            return $today->subDays((($today->dayOfWeekIso - self::DAYS[$m[1]] + 6) % 7) + 1)->toDateString();
        }

        return self::day($t, $now, nearest: true)?->toDateString();
    }

    private static function plain(string $text): string
    {
        $t = Str::lower(Str::ascii($text));
        $t = (string) preg_replace('/\b([ap])\s*\.?\s*m\b\.?/', '$1m', $t);

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9:\/\-. ]+/', ' ', $t)));
    }

    /**
     * La hora y el texto sin ella («a las 3 de la mañana» no es «mañana»).
     *
     * @return array{0: string|null, 1: string}
     */
    private static function time(string $t): array
    {
        $of = '(?:\s*(am|pm|(?:de|en|por)\s+la\s+(?:manana|tarde|noche)|del\s+dia))?';
        foreach ([
            '/\b(?:a|sobre|desde|despues\s+de|tipo|como\s+a)\s+las?\s+(\d{1,2})(?:(?::|\.|\s+y\s+)(\d{2}|media|cuarto))?\b'.$of.'/',
            '/\b(\d{1,2})(?::(\d{2}))?\s*(am|pm)\b/',
            '/\b(\d{1,2}):(\d{2})\b'.$of.'/',
        ] as $pattern) {
            if (preg_match($pattern, $t, $m) !== 1) {
                continue;
            }
            $hour = (int) $m[1];
            $minute = match ($m[2] ?? '') {
                '' => 0, 'media' => 30, 'cuarto' => 15, default => (int) $m[2],
            };
            $of = $m[3] ?? '';
            $late = $of === 'pm' || str_ends_with($of, 'tarde') || str_ends_with($of, 'noche');
            $early = $of === 'am' || str_ends_with($of, 'manana');
            if ($hour > 23 || $minute > 59) {
                continue;
            }
            // Sin «am» ni «pm», de 1 a 6 es la tarde: nadie agenda de madrugada.
            if ($hour < 12 && ($late || (! $early && $hour >= 1 && $hour <= 6))) {
                $hour += 12;
            } elseif ($hour === 12 && $early) {
                $hour = 0;
            }

            return [sprintf('%02d:%02d', $hour, $minute), trim(str_replace($m[0], ' ', $t))];
        }
        if (preg_match('/\b(?:al\s+)?medio\s?dia\b/', $t, $m) === 1) {
            return ['12:00', trim(str_replace($m[0], ' ', $t))];
        }

        return [null, $t];
    }

    /**
     * La parte del día y el texto sin ella («mañana en la mañana» es mañana, en la mañana).
     *
     * @return array{0: 'any'|'morning'|'afternoon'|'evening', 1: string}
     */
    private static function part(string $t): array
    {
        foreach (['morning' => '/\b(?:en\s+|por\s+|de\s+)?las?\s+mananas?\b|\btemprano\b/', 'afternoon' => '/(?<!mas )\btardes?\b/', 'evening' => '/(?<!medi[ao] )\bnoches?\b/'] as $part => $pattern) {
            if (preg_match($pattern, $t) === 1) {
                // «esta tarde» es hoy.
                $today = preg_match('/\best[ae]\s+(?:manana|tarde|noche)\b/', $t) === 1 ? ' hoy' : '';

                return [$part, trim((string) preg_replace($pattern, ' ', $t, 1)).$today];
            }
        }

        return preg_match('/\besta\s+manana\b/', $t) === 1 ? ['morning', trim((string) preg_replace('/\besta\s+manana\b/', ' ', $t)).' hoy'] : ['any', $t];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable}|null desde ese día y hasta antes de este */
    private static function range(string $t, CarbonImmutable $now): ?array
    {
        $today = $now->startOfDay();
        $monday = $today->startOfWeek(CarbonImmutable::MONDAY);
        if (preg_match('/\b'.self::DAY.'\b/', $t) === 1) {
            return null; // «el jueves de la otra semana» es un día
        }

        return match (true) {
            preg_match('/\bfin\s+de\s+semana\b/', $t) === 1 => [$today->max($monday->addDays(5)), $monday->addWeek()],
            preg_match('/\b(?:(?:proxima|otra|siguiente)\s+semana|semana\s+(?:que\s+viene|entrante|proxima|siguiente))\b/', $t) === 1 => [$monday->addWeek(), $monday->addWeeks(2)],
            preg_match('/\besta\s+(?:misma\s+)?semana\b/', $t) === 1 => [$today, $monday->addWeek()],
            default => null,
        };
    }

    /** `$nearest`: sin año, la más cercana a hoy aunque haya pasado; si no, la que viene. */
    private static function day(string $t, CarbonImmutable $now, bool $nearest = false): ?CarbonImmutable
    {
        $today = $now->startOfDay();
        if (preg_match('/\bpasado\s+manana\b/', $t) === 1) {
            return $today->addDays(2);
        }
        if (preg_match('/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/', $t, $m) === 1) {
            return self::on((int) $m[3], (int) $m[2], (int) $m[1], $today, $nearest);
        }
        if (preg_match('#\b(\d{1,2})[/\-.](\d{1,2})(?:[/\-.](\d{4}|\d{2}))?\b#', $t, $m) === 1) {
            return self::on((int) $m[1], (int) $m[2], isset($m[3]) ? (int) (strlen($m[3]) === 2 ? '20'.$m[3] : $m[3]) : null, $today, $nearest);
        }
        if (preg_match('/\b(\d{1,2}|primero)\s+(?:de\s+)?('.implode('|', array_keys(self::MONTHS)).')\b(?:\s+(?:de\s+|del\s+)?(\d{4}))?/', $t, $m) === 1) {
            return self::on($m[1] === 'primero' ? 1 : (int) $m[1], self::MONTHS[$m[2]], isset($m[3]) ? (int) $m[3] : null, $today, $nearest);
        }
        if (preg_match('/\bhoy(?:\s+mismo)?\b/', $t) === 1) {
            return $today;
        }
        if (preg_match('/\bmanana\b/', $t) === 1) {
            return $today->addDay();
        }
        // «el 15», «viernes 8»: ese día de este mes o del que sigue.
        if (preg_match('/\b(?:el|dia|para\s+el|'.substr(self::DAY, 1, -1).')\s+(\d{1,2})\b/', $t, $m) === 1) {
            for ($month = $today->startOfMonth(), $i = 0; $i < 3; $month = $month->addMonth(), $i++) {
                $day = checkdate($month->month, (int) $m[1], $month->year) ? $month->setDay((int) $m[1]) : null;
                if ($day !== null && $day->greaterThanOrEqualTo($today)) {
                    return $day;
                }
            }

            return null;
        }
        if (preg_match('/\b'.self::DAY.'\b/', $t, $m) === 1) {
            $next = $today->addDays((self::DAYS[$m[1]] - $today->dayOfWeekIso + 6) % 7 + 1);
            $monday = $today->startOfWeek(CarbonImmutable::MONDAY)->addWeek();

            // «el jueves de la otra semana», aunque falte el de esta.
            return preg_match('/\b(?:proxima|otra|siguiente)\s+semana\b|\bsemana\s+(?:que\s+viene|entrante|proxima|siguiente)\b/', $t) === 1 && $next->lessThan($monday) ? $next->addWeek() : $next;
        }

        return null;
    }

    private static function on(int $day, int $month, ?int $year, CarbonImmutable $today, bool $nearest): ?CarbonImmutable
    {
        if ($year !== null) {
            return checkdate($month, $day, $year) ? $today->setDate($year, $month, $day) : null;
        }
        $options = [];
        foreach ([$today->year - 1, $today->year, $today->year + 1] as $y) {
            if (checkdate($month, $day, $y)) {
                $options[] = $today->setDate($y, $month, $day);
            }
        }
        if (! $nearest) {
            $options = array_values(array_filter($options, fn (CarbonImmutable $d) => $d->greaterThanOrEqualTo($today)));

            return $options[0] ?? null;
        }
        usort($options, fn (CarbonImmutable $a, CarbonImmutable $b) => abs($a->getTimestamp() - $today->getTimestamp()) <=> abs($b->getTimestamp() - $today->getTimestamp()));

        return $options[0] ?? null;
    }
}
