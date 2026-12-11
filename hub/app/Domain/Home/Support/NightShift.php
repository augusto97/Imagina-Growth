<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;

/**
 * «Mientras dormías» (0.33.0, R10): el último tramo fuera del horario del equipo (el de Tu negocio o, sin él, el del
 * agente; `AgentAttention::teamHours`), con los festivos del país todo el día fuera de horario, como decide el agente.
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
        $intervals = self::intervals($workspace, $hours, $now);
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

    /**
     * Las franjas de atención de los últimos días hasta hoy, de la más vieja a la más nueva.
     *
     * @param  array{days: list<int>, start: string, end: string}  $hours
     * @return list<array{from: CarbonImmutable, to: CarbonImmutable}>
     */
    private static function intervals(Workspace $workspace, array $hours, CarbonImmutable $now): array
    {
        $country = (string) ($workspace->country ?: 'CO');
        [$sh, $sm] = array_map('intval', explode(':', $hours['start']));
        [$eh, $em] = array_map('intval', explode(':', $hours['end']));
        $out = [];
        for ($i = self::MAX_DAYS; $i >= 0; $i--) {
            $day = $now->startOfDay()->subDays($i);
            if (! in_array($day->dayOfWeekIso, $hours['days'], true) || Holidays::isHoliday($country, $day)) {
                continue;
            }
            $from = $day->setTime($sh, $sm);
            $to = $day->setTime($eh, $em);
            if ($from < $to) {
                $out[] = ['from' => $from, 'to' => $to];
            }
        }

        return $out;
    }
}
