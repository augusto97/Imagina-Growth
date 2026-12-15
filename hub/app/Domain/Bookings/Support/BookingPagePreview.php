<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Vista previa en vivo de la página de reservas (0.59.0): el panel guarda los ajustes sin guardar por 30 minutos con
 * un token al azar (`POST bookings/page-preview`) y la página pública los pinta con `?vista={token}`, sin recibir
 * reservas. El token solo vale para su espacio de trabajo y no cambia nada guardado.
 */
final class BookingPagePreview
{
    public const TTL_SECONDS = 1800;

    public const PATTERN = '/^[A-Za-z0-9]{32}$/';

    /** @param array<string, mixed> $settings */
    public static function put(Workspace $workspace, array $settings): string
    {
        $token = Str::random(32);
        Cache::put(self::key($token), ['ws' => $workspace->id, 'settings' => array_intersect_key($settings, BookingSettings::defaults())], self::TTL_SECONDS);

        return $token;
    }

    /** @return array<string, mixed>|null los ajustes de la vista previa, si el token es de ese espacio de trabajo */
    public static function get(Workspace $workspace, mixed $token): ?array
    {
        if (! is_string($token) || preg_match(self::PATTERN, $token) !== 1) {
            return null;
        }
        $draft = Cache::get(self::key($token));
        if (! is_array($draft) || ($draft['ws'] ?? null) !== $workspace->id || ! is_array($draft['settings'] ?? null)) {
            return null;
        }

        return $draft['settings'];
    }

    /**
     * Pone los ajustes de la vista previa en el modelo en memoria (nunca se guarda): así toda la página, el color
     * incluido, se pinta con ellos. Devuelve true si había una vista previa válida.
     */
    public static function apply(Workspace $workspace, mixed $token): bool
    {
        $draft = self::get($workspace, $token);
        if ($draft === null) {
            return false;
        }
        $settings = (array) ($workspace->settings ?? []);
        $settings['bookings'] = array_replace(BookingSettings::for($workspace), $draft);
        $workspace->setAttribute('settings', $settings);

        return true;
    }

    private static function key(string $token): string
    {
        return 'igr:booking-preview:'.$token;
    }
}
