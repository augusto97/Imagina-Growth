<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;

/**
 * Cuándo toca el próximo paso de un lead (0.78.0). La persona elige un día, no una hora: solo la fecha se guarda a las
 * 9 a. m. en la zona del negocio, como las tareas. Antes quedaba a medianoche en UTC, que en América es la tarde del
 * día anterior.
 */
final class NextStep
{
    public const HOUR = 9;

    /** «2026-12-23» es ese día a las 9 a. m. del negocio; con hora, ese instante. En UTC, para guardar. */
    public static function at(Workspace $workspace, string $value): Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) !== 1) {
            return Carbon::parse($value)->utc();
        }

        return Carbon::parse(trim($value), $workspace->timezone ?: 'America/Bogota')->setTime(self::HOUR, 0)->utc();
    }
}
