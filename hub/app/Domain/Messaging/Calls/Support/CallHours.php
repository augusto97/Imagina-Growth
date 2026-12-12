<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * El horario de llamadas de Meta (`calling.call_hours`) desde **el** horario único del negocio (A11, 0.34.0,
 * `BusinessHours`): un día abierto es una franja (`open_time`/`close_time` en HHMM, en la zona del espacio de trabajo) y,
 * con «cerrado en festivos», los próximos festivos del país van como días especiales cerrados todo el día (Meta acepta
 * hasta 20 y rechaza fechas pasadas). Fuera de este horario Meta no deja llamar.
 *
 * https://developers.facebook.com/documentation/business-messaging/whatsapp/calling/call-settings
 */
final class CallHours
{
    /** Los días de Meta por día ISO. */
    public const DAYS = [1 => 'MONDAY', 2 => 'TUESDAY', 3 => 'WEDNESDAY', 4 => 'THURSDAY', 5 => 'FRIDAY', 6 => 'SATURDAY', 7 => 'SUNDAY'];

    /** El tope de días especiales de Meta. */
    public const MAX_HOLIDAYS = 20;

    /** Hasta cuántos días adelante se buscan festivos. */
    public const HOLIDAY_DAYS = 366;

    /**
     * @return array{status: string, timezone_id: string, weekly_operating_hours: list<array{day_of_week: string, open_time: string, close_time: string}>, holiday_schedule?: list<array{date: string, start_time: string, end_time: string}>}
     */
    public static function for(Workspace $workspace, ?CarbonInterface $now = null): array
    {
        $hours = BusinessHours::orDefault($workspace);
        $weekly = [];
        foreach (self::DAYS as $iso => $day) {
            $range = BusinessHours::on($hours, $iso);
            if ($range !== null) {
                $weekly[] = ['day_of_week' => $day, 'open_time' => str_replace(':', '', $range['start']), 'close_time' => str_replace(':', '', $range['end'])];
            }
        }
        $out = ['status' => 'ENABLED', 'timezone_id' => BusinessHours::timezone($workspace), 'weekly_operating_hours' => $weekly];
        $holidays = BusinessHours::closedOnHolidays($hours) ? self::holidays($workspace, $now) : [];
        if ($holidays !== []) {
            $out['holiday_schedule'] = $holidays;
        }

        return $out;
    }

    /**
     * Los próximos festivos (desde mañana: Meta rechaza «una fecha pasada» y hoy puede serlo en su zona), cerrados todo
     * el día.
     *
     * @return list<array{date: string, start_time: string, end_time: string}>
     */
    public static function holidays(Workspace $workspace, ?CarbonInterface $now = null): array
    {
        $country = strtoupper((string) ($workspace->country ?: 'CO'));
        $from = CarbonImmutable::instance($now ?? now())->setTimezone(BusinessHours::timezone($workspace))->startOfDay()->addDay();
        $until = $from->addDays(self::HOLIDAY_DAYS);
        $out = [];
        for ($year = $from->year; $year <= $until->year; $year++) {
            foreach (array_keys(Holidays::forYear($country, $year)) as $date) {
                if ($date >= $from->format('Y-m-d') && $date <= $until->format('Y-m-d') && count($out) < self::MAX_HOLIDAYS) {
                    $out[] = ['date' => $date, 'start_time' => '0000', 'end_time' => '2359'];
                }
            }
        }

        return $out;
    }

    /** Una huella para saber si el horario cambió desde el último envío. */
    public static function fingerprint(Workspace $workspace, ?CarbonInterface $now = null): string
    {
        return substr(hash('sha256', (string) json_encode(self::for($workspace, $now))), 0, 32);
    }
}
