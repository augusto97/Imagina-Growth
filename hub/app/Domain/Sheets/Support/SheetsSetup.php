<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Google dijo que falta activar la API de Google Sheets en el proyecto de la plataforma (0.90.0). Los negocios no lo pueden arreglar, así que
 * se le avisa a quien la administra (`PlatformAlerts`). Se borra con la primera llamada que sale bien, o al día si nadie volvió a intentar.
 */
final class SheetsSetup
{
    private const KEY = 'igr:platform:sheets-api-off';

    public static function missing(): void
    {
        Cache::put(self::KEY, 1, now()->addDay());
    }

    public static function works(): void
    {
        Cache::forget(self::KEY);
    }

    public static function isMissing(): bool
    {
        return Cache::has(self::KEY);
    }
}
