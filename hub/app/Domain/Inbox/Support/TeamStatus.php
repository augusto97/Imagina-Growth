<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **La** regla de los estados del equipo (0.88.0, docs/diseno/equipo-en-orden.md §6): cuáles hay, cuáles piden hasta cuándo y
 * qué significan. Fuera de «Disponible» (`out`) **nada automático** le pasa chats a la persona ni le suena una llamada
 * (`Actions\InboxPresence::online`); los suyos siguen a su nombre, y alguien del equipo sí le puede asignar uno viendo por qué
 * no está y hasta cuándo.
 *
 * - Sin fila en `inbox_statuses` la persona no ha elegido: manda el latido de la app, como antes de la 0.88.0.
 * - La hora de regreso se elige en minutos desde ahora o con una hora (`backAt`), siempre en la hora del negocio y dentro de
 *   las próximas `HOURS_MAX` horas: una pausa de las 11:50 p. m. puede terminar a las 12:10 a. m. del día siguiente, y una hora
 *   que ya pasó se dice en vez de dejarla para mañana.
 * - A esa hora la app **pregunta** («¿Ya volviste?», `Jobs\AskIfBack`); nunca la pone «Disponible» sola.
 * - No se guarda cuánto dura una pausa ni hay un informe de eso (docs/cumplimiento.md §10.10).
 */
final class TeamStatus
{
    public const AVAILABLE = 'available';

    public const PAUSE = 'pause';

    public const LUNCH = 'lunch';

    public const MEETING = 'meeting';

    public const OFF = 'off';

    /** «Ausente»: lo pone la app si deja de responder (`Actions\MarkAbsent`); nadie lo elige. */
    public const ABSENT = 'absent';

    /** Lo que se puede elegir, en el orden del menú. */
    public const CHOICES = [self::AVAILABLE, self::PAUSE, self::LUNCH, self::MEETING, self::OFF];

    /** Los que piden hasta cuándo, con los minutos que se proponen: con un toque basta. */
    public const TIMED = [self::PAUSE => 15, self::LUNCH => 60, self::MEETING => 30];

    public const MINUTES_MIN = 5;

    /** Hasta cuántas horas puede faltar para volver; para más, «No disponible». */
    public const HOURS_MAX = 12;

    /**
     * De estas personas, las que eligieron (o les pusieron) un estado que no es «Disponible».
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public static function out(string $workspaceId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return array_values(DB::table('inbox_statuses')->where('workspace_id', $workspaceId)->whereIn('user_id', $userIds)
            ->where('status', '!=', self::AVAILABLE)->pluck('user_id')->map(fn ($v) => (string) $v)->all());
    }

    public static function isOut(string $workspaceId, string $userId): bool
    {
        return self::out($workspaceId, [$userId]) !== [];
    }

    /**
     * A qué hora vuelve, en UTC: `minutes` desde ahora o `at` («14:00», en la hora del negocio); sin ninguno, lo que propone el
     * estado. Los que no piden hora devuelven null.
     *
     * @throws ValidationException si la hora ya pasó o queda demasiado lejos
     */
    public static function backAt(Workspace $workspace, string $status, ?int $minutes, ?string $at, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        if (! isset(self::TIMED[$status])) {
            return null;
        }
        $now ??= CarbonImmutable::now();
        if ($at === null) {
            return $now->addMinutes($minutes ?? self::TIMED[$status])->utc();
        }
        [$hour, $minute] = array_map('intval', explode(':', $at));
        $back = $now->setTimezone(BusinessHours::timezone($workspace))->setTime($hour, $minute);
        // Cerca de la medianoche la hora elegida ya es la del día siguiente.
        $back = $back->lessThanOrEqualTo($now) ? $back->addDay() : $back;
        if ($back->greaterThan($now->addHours(self::HOURS_MAX))) {
            throw ValidationException::withMessages(['at' => __('Elige una hora dentro de las próximas :hours horas. Si no vuelves hoy, ponte en «No disponible».', ['hours' => self::HOURS_MAX])]);
        }

        return $back->utc();
    }

    public static function label(string $status): string
    {
        return (string) match ($status) {
            self::AVAILABLE => __('Disponible'),
            self::PAUSE => __('En pausa'),
            self::LUNCH => __('Almuerzo'),
            self::MEETING => __('En reunión'),
            self::ABSENT => __('Ausente'),
            default => __('No disponible'),
        };
    }

    /** «a las 2:00 p. m.», «a la 1:15 p. m.» o «mañana a las 12:10 a. m.», en la hora del negocio. */
    public static function clock(Workspace $workspace, CarbonImmutable $at, ?CarbonImmutable $now = null): string
    {
        $zone = BusinessHours::timezone($workspace);
        $local = $at->setTimezone($zone);
        $time = $local->isoFormat('h:mm a');
        $when = (string) ($local->hour % 12 === 1 ? __('a la :time', ['time' => $time]) : __('a las :time', ['time' => $time]));

        return $local->isSameDay(($now ?? CarbonImmutable::now())->setTimezone($zone)->addDay()) ? (string) __('mañana :when', ['when' => $when]) : $when;
    }

    /**
     * Lo que ve la propia persona en todos sus aparatos. `version` cambia con cada cambio: sirve para no pisar uno que no se
     * había visto. `status` null: todavía no ha elegido ninguno.
     *
     * @return array{status: string|null, back_at: string|null, version: string, by: string|null, now: string}
     */
    public static function mine(?InboxStatus $row): array
    {
        $by = $row?->set_by;

        return [
            'status' => $row?->status,
            'back_at' => $row?->back_at?->toIso8601String(),
            'version' => self::version($row),
            // Solo si se lo puso otra persona: «Lo cambió Marta».
            'by' => $row !== null && $by !== null && $by !== $row->user_id ? (string) User::query()->whereKey($by)->value('name') : null,
            // La hora del servidor, con milésimas: un celular con el reloj corrido no pregunta antes de tiempo, y de dos respuestas que
            // llegan cruzadas el panel se queda con la más nueva.
            'now' => CarbonImmutable::now()->toIso8601ZuluString('millisecond'),
        ];
    }

    public static function version(?InboxStatus $row): string
    {
        return $row === null ? 'none' : substr(sha1($row->status.'|'.$row->since?->getTimestamp().'|'.$row->back_at?->getTimestamp()), 0, 12);
    }
}
