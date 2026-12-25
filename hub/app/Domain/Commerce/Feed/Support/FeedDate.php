<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Support;

use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** De cuándo es el catálogo, en palabras y a la hora del negocio (0.95.0): lo que el agente y el equipo le dicen a un cliente. */
final class FeedDate
{
    /** «hoy a las 6:10 a. m.», «ayer a las 9:40 p. m.», «el lunes 21 de diciembre». */
    public static function when(?CarbonInterface $at, Workspace $workspace): string
    {
        [$local, $days] = self::local($at, $workspace);
        if ($local === null || $days > 1) {
            return $local === null ? (string) __('hace varios días') : (string) __('el :date', ['date' => self::date($local)]);
        }
        $time = $local->format('g:i').' '.($local->hour < 12 ? __('a. m.') : __('p. m.'));
        $time = $local->hour % 12 === 1 ? __('a la :time', ['time' => $time]) : __('a las :time', ['time' => $time]);

        return ($days === 0 ? __('hoy') : __('ayer')).' '.$time;
    }

    /** «de hoy», «de ayer», «del lunes 21 de diciembre». */
    public static function from(?CarbonInterface $at, Workspace $workspace): string
    {
        [$local, $days] = self::local($at, $workspace);

        return (string) match (true) {
            $local === null => __('de hace varios días'),
            $days === 0 => __('de hoy'),
            $days === 1 => __('de ayer'),
            default => __('del :date', ['date' => self::date($local)]),
        };
    }

    /**
     * Ese día en la hora del negocio y hace cuántos días fue.
     *
     * @return array{0: CarbonImmutable|null, 1: int}
     */
    public static function local(?CarbonInterface $at, Workspace $workspace): array
    {
        if ($at === null) {
            return [null, 0];
        }
        $timezone = BusinessHours::timezone($workspace);
        $local = CarbonImmutable::instance($at)->setTimezone($timezone)->settings(['locale' => 'es']);

        return [$local, max(0, (int) $local->startOfDay()->diffInDays(CarbonImmutable::now($timezone)->startOfDay()))];
    }

    private static function date(CarbonImmutable $local): string
    {
        return $local->isoFormat($local->isCurrentYear() ? 'dddd D [de] MMMM' : 'D [de] MMMM [de] YYYY');
    }
}
