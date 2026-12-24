<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use App\Domain\Bookings\Models\Appointment;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cómo terminó una cita para quien pregunta cuánto le costó (0.94.0, docs/inteligencia.md §1.9). «Llegó» y «no llegó» los dice una
 * persona: la que la app marcó sola como no asistida media hora después (`igr:bookings:tick`, «Marcar no asistencia automática») no la dijo
 * nadie, y contarla como que faltó le cobraría al anuncio a gente que sí fue. Esa sigue «sin marcar» hasta que alguien diga qué pasó.
 *
 * Lo que dijo una persona está en el registro de actividad (`appointment.no-show`); deshacerlo (`appointment.mark-undone`) lo quita.
 */
final class VisitOutcome
{
    public const ARRIVED = 'arrived';

    public const MISSED = 'missed';

    public const UPCOMING = 'upcoming';

    public const UNMARKED = 'unmarked';

    public const CANCELLED = 'cancelled';

    /** Días después de la cita en los que todavía se puede decir si la persona llegó. */
    public const MARKABLE_DAYS = 60;

    public const SAID = 'appointment.no-show';

    public const UNDONE = 'appointment.mark-undone';

    /** @param  bool  $said  si es no asistida, si lo dijo una persona (`saidMissed`) */
    public static function of(string $status, int $endsAt, int $now, bool $said): string
    {
        return match (true) {
            $status === 'cancelled' => self::CANCELLED,
            $status === 'completed' => self::ARRIVED,
            $status === 'no_show' => $said ? self::MISSED : self::UNMARKED,
            default => $endsAt > $now ? self::UPCOMING : self::UNMARKED,
        };
    }

    /**
     * De esas no asistidas, las que dijo una persona.
     *
     * @param  list<string>  $ids
     * @return array<string, true>
     */
    public static function saidMissed(string $workspaceId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $some) {
            // Lo último que se dijo de cada una manda: marcada, deshecha, vuelta a marcar.
            foreach (DB::table('audit_logs')->whereIn('subject_id', $some)->whereIn('action', [self::SAID, self::UNDONE])->where('workspace_id', $workspaceId)->orderBy('id')->get(['subject_id', 'action']) as $row) {
                if ($row->action === self::SAID) {
                    $out[(string) $row->subject_id] = true;
                } else {
                    unset($out[(string) $row->subject_id]);
                }
            }
        }

        return $out;
    }

    /**
     * Las citas que ya pasaron y nadie dijo cómo terminaron (la misma regla que `of`), para contarlas o listarlas.
     *
     * @param  Builder  $query  sobre `appointments`
     */
    public static function onlyUnmarked(Builder $query, string $workspaceId, string $now): Builder
    {
        return $query->where('appointments.ends_at', '<=', $now)->where(fn (Builder $q) => $q->whereIn('appointments.status', Appointment::ACTIVE)
            ->orWhere(fn (Builder $q) => $q->where('appointments.status', 'no_show')->whereRaw(
                'COALESCE((SELECT l.action FROM audit_logs l WHERE l.workspace_id = ? AND l.action IN (?, ?) AND l.subject_id = appointments.id ORDER BY l.id DESC LIMIT 1), \'\') <> ?',
                [$workspaceId, self::SAID, self::UNDONE, self::SAID],
            )));
    }
}
