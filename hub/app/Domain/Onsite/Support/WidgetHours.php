<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Días y horas en que se muestra un widget (0.59.0, modulos.md M12): `targeting.hours` es `{mode: business}` (el horario
 * de atención del negocio, `BusinessHours`, con sus festivos) o `{mode: custom, days, from, to}` en la zona horaria del
 * negocio; una franja que pasa la medianoche (22:00 a 02:00) cuenta para el día en que empieza. Se decide en el hub al
 * armar `widgets.json` (`PublicWidgetConfig::live`), así funciona con cualquier versión del plugin; como la respuesta se
 * guarda 5 minutos (`WidgetsCache::TTL`), el widget puede tardar hasta 5 minutos en aparecer o irse, igual que con
 * `starts_at` y `ends_at`.
 */
final class WidgetHours
{
    public const MODES = ['business', 'custom'];

    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

    public static function isTime(string $value): bool
    {
        return preg_match(self::TIME, $value) === 1;
    }

    /** ¿El widget se puede mostrar ahora? Sin regla, siempre. */
    public static function allows(OnsiteWidget $widget, Workspace $workspace, ?CarbonInterface $now = null): bool
    {
        $hours = $widget->targeting['hours'] ?? null;

        return ! is_array($hours) || self::open($hours, $workspace, $now ?? now());
    }

    /** @param  array<string, mixed>  $hours */
    public static function open(array $hours, Workspace $workspace, CarbonInterface $now): bool
    {
        if (($hours['mode'] ?? null) === 'business') {
            return BusinessHours::isOpen($workspace, BusinessHours::orDefault($workspace), $now);
        }
        if (($hours['mode'] ?? null) !== 'custom') {
            return true;
        }
        $days = array_map('intval', (array) ($hours['days'] ?? []));
        $from = is_string($hours['from'] ?? null) && self::isTime($hours['from']) ? $hours['from'] : null;
        $to = is_string($hours['to'] ?? null) && self::isTime($hours['to']) ? $hours['to'] : null;
        if ($days === [] || $from === null || $to === null) {
            return true;
        }
        $local = CarbonImmutable::instance($now)->setTimezone(BusinessHours::timezone($workspace));
        $time = $local->format('H:i');
        if ($from < $to) {
            return in_array($local->isoWeekday(), $days, true) && $time >= $from && $time < $to;
        }
        // Pasa la medianoche: desde `from` el día elegido o antes de `to` el día siguiente.
        $yesterday = $local->subDay()->isoWeekday();

        return (in_array($local->isoWeekday(), $days, true) && $time >= $from) || (in_array($yesterday, $days, true) && $time < $to);
    }
}
