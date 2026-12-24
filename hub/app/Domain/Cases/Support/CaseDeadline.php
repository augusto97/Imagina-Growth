<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Privacy\Actions\BusinessDays;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * **El** plazo de un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.2): se cuenta en días hábiles del país del negocio, desde el siguiente
 * al que lo dijo la persona, y vale hasta el final del último día en la hora del negocio. «Esperando» no lo detiene: la ley tampoco.
 */
final class CaseDeadline
{
    /**
     * Lo que da la ley para responder un reclamo, en días hábiles. Colombia: Ley 1480 de 2011, art. 58, num. 5 (docs/cumplimiento.md). En los
     * demás países el plazo lo pone el negocio. La pantalla lo dice si alguien pone más; la app no promete que cumplirlo baste.
     */
    public const LEGAL = ['CO' => 15];

    /** Los avisos a quien lo tiene: tres días hábiles antes, el día antes (o ese mismo día, si no hubo antes) y al vencerse. */
    public const STAGES = ['soon', 'tomorrow', 'late'];

    public const SOON_DAYS = 3;

    /** A qué hora del negocio salen, y solo en un día hábil: nadie recibe uno a medianoche ni un domingo. */
    public const HOUR = 9;

    /** El final del último día para responder. */
    public static function due(Workspace $ws, CarbonInterface $from, int $days): CarbonImmutable
    {
        return self::end(BusinessDays::add(self::local($ws, $from), max(1, $days), self::country($ws)));
    }

    /** El final de ese día (`Y-m-d`), en la hora del negocio. null si no es una fecha. */
    public static function endOf(Workspace $ws, string $date): ?CarbonImmutable
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, self::zone($ws));

        return $day instanceof CarbonImmutable && $day->format('Y-m-d') === $date ? self::end($day) : null;
    }

    /** Hasta cuándo se puede decir que no quedó resuelto; null si no se ha contestado. */
    public static function reopenUntil(Workspace $ws, SupportCase $case): ?CarbonImmutable
    {
        return $case->status === 'resolved' && $case->resolved_at !== null ? self::end(self::local($ws, $case->resolved_at)->addDays(CaseDesk::REOPEN_DAYS)) : null;
    }

    /** Días hábiles que faltan: 0 si es hoy, y negativo si ya pasaron. */
    public static function left(Workspace $ws, CarbonInterface $due, ?CarbonInterface $now = null): int
    {
        [$today, $last] = [self::local($ws, $now ?? now())->startOfDay(), self::local($ws, $due)->startOfDay()];
        if ($today->equalTo($last)) {
            return 0;
        }
        [$from, $to, $sign] = $today->lt($last) ? [$today, $last, 1] : [$last, $today, -1];
        $count = 0;
        for ($day = $from->addDay(); $day->lte($to); $day = $day->addDay()) {
            $count += self::works($ws, $day) ? 1 : 0;
        }

        return $sign * $count;
    }

    /** Lo que se vence antes de este momento, y todavía no se ha vencido, es lo que `tone` pinta `today` o `soon`: para buscarlo sin leer cada caso. */
    public static function soonBefore(Workspace $ws, ?CarbonInterface $now = null): CarbonImmutable
    {
        return BusinessDays::add(self::local($ws, $now ?? now()), self::SOON_DAYS + 1, self::country($ws))->startOfDay()->utc();
    }

    /**
     * Cómo se pinta en la lista: `late` (rojo), `today` y `soon` (ámbar) u `ok`; null si ya no espera respuesta.
     *
     * @return 'late'|'today'|'soon'|'ok'|null
     */
    public static function tone(Workspace $ws, SupportCase $case, ?CarbonInterface $now = null): ?string
    {
        if (! $case->isOpen()) {
            return null;
        }
        $now ??= now();
        $left = self::left($ws, $case->due_at, $now);

        return match (true) {
            $case->due_at->lt($now) => 'late',
            $left === 0 => 'today',
            $left <= self::SOON_DAYS => 'soon',
            default => 'ok',
        };
    }

    /**
     * El aviso que toca ahora, o null. Cada uno sale una vez (`support_cases.warned`), y uno que ya quedó atrás no sale. A un caso de dos días
     * no se le avisa el mismo día en que entra que se vence pronto.
     *
     * @return 'soon'|'tomorrow'|'late'|null
     */
    public static function stage(Workspace $ws, SupportCase $case, ?CarbonInterface $now = null): ?string
    {
        $now ??= now();
        $local = self::local($ws, $now);
        if (! $case->isOpen() || $local->hour < self::HOUR || ! self::works($ws, $local)) {
            return null;
        }
        $left = self::left($ws, $case->due_at, $now);
        // Desde que el equipo lo sabe, no desde que la persona lo dijo.
        $given = self::left($ws, $case->due_at, $case->reopened_at ?? $case->created_at ?? $case->received_at);
        $stage = match (true) {
            $case->due_at->lt($now) => 'late',
            $left <= 1 && $left < $given => 'tomorrow',
            $left <= self::SOON_DAYS && $given > self::SOON_DAYS => 'soon',
            default => null,
        };
        $told = array_search($case->warned, self::STAGES, true);

        return $stage !== null && ($told === false || array_search($stage, self::STAGES, true) > $told) ? $stage : null;
    }

    /** Esperaba, y ya es el día (hábil, desde las nueve) en que alguien dijo que lo volvía a mirar. */
    public static function checkNow(Workspace $ws, SupportCase $case, ?CarbonInterface $now = null): bool
    {
        $local = self::local($ws, $now ?? now());

        return $case->status === 'waiting' && $case->check_on !== null && $case->check_on->toDateString() <= $local->toDateString() && $local->hour >= self::HOUR && self::works($ws, $local);
    }

    /** Los días hábiles que tardó la respuesta: 0 si fue el mismo día. null si no se ha contestado. */
    public static function took(Workspace $ws, SupportCase $case): ?int
    {
        return $case->resolved_at !== null ? max(0, self::left($ws, $case->resolved_at, $case->received_at)) : null;
    }

    /** La fecha y la hora, en la hora del negocio. */
    public static function local(Workspace $ws, CarbonInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone(self::zone($ws));
    }

    public static function works(Workspace $ws, CarbonInterface $day): bool
    {
        return ! $day->isWeekend() && ! Holidays::isHoliday(self::country($ws), $day);
    }

    private static function end(CarbonImmutable $day): CarbonImmutable
    {
        return $day->endOfDay()->startOfSecond()->utc();
    }

    private static function zone(Workspace $ws): string
    {
        return $ws->timezone ?: 'America/Bogota';
    }

    private static function country(Workspace $ws): string
    {
        return $ws->country ?: 'CO';
    }
}
