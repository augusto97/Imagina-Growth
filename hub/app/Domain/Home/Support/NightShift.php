<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;

/**
 * «Mientras dormías» (0.33.0, R10): el último tramo fuera del horario del equipo (el de Tu negocio o, sin él, el del
 * agente; `AgentAttention::teamHours`), con el horario de cada día y los festivos del país todo el día fuera de horario si
 * el negocio cierra en festivos (0.34.0, A11), como decide el agente.
 *
 * - En horario: desde el cierre anterior hasta la apertura de hoy (el lunes a las 10:00, del viernes a las 18:00 al
 *   lunes a las 8:00).
 * - Fuera de horario: desde el último cierre hasta ahora (a las 22:00, de las 18:00 hasta ahora).
 *
 * Como mucho `MAX_DAYS` días hacia atrás (un negocio que nunca abre no tiene «noche»: null).
 */
final class NightShift
{
    public const MAX_DAYS = 7;

    /** @return array{from: CarbonImmutable, to: CarbonImmutable}|null */
    public static function window(Workspace $workspace, ?CarbonImmutable $now = null): ?array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $now = ($now ?? CarbonImmutable::now())->setTimezone($tz);
        $hours = AgentAttention::teamHours($workspace, AgentSettings::current($workspace->id));
        $intervals = BusinessHours::intervals($workspace, $hours, $now, self::MAX_DAYS);
        $current = null;
        $before = [];
        foreach ($intervals as $interval) {
            if ($interval['from'] <= $now && $now < $interval['to']) {
                $current = $interval;
            } elseif ($interval['to'] <= $now) {
                $before[] = $interval;
            }
        }
        $last = end($before);
        if ($last === false) {
            return null;
        }
        $to = $current !== null ? $current['from'] : $now;

        return $last['to'] < $to ? ['from' => $last['to'], 'to' => $to] : null;
    }
}
