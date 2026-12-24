<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * La página de ayuda antes de publicarla (0.91.0), como la de reservas: el panel deja los ajustes sin guardar por 30 minutos con una clave al azar y
 * la página pública los pinta con `?vista={clave}`, aunque esté apagada. La clave solo vale para su negocio y no cambia nada guardado. Muestra las
 * mismas respuestas que verá la gente: ninguna que nadie haya elegido.
 */
final class HelpPagePreview
{
    public const TTL_SECONDS = 1800;

    private const PATTERN = '/^[A-Za-z0-9]{32}$/';

    /** @param array<string, mixed> $settings */
    public static function put(Workspace $workspace, array $settings): string
    {
        $token = Str::random(32);
        Cache::put(self::key($token), ['ws' => $workspace->id, 'settings' => array_intersect_key($settings, HelpSettings::defaults())], self::TTL_SECONDS);

        return $token;
    }

    /** Pone esos ajustes en el modelo en memoria, prendida. true si la clave servía. */
    public static function apply(Workspace $workspace, mixed $token): bool
    {
        if (! is_string($token) || preg_match(self::PATTERN, $token) !== 1) {
            return false;
        }
        $draft = Cache::get(self::key($token));
        if (! is_array($draft) || ($draft['ws'] ?? null) !== $workspace->id || ! is_array($draft['settings'] ?? null)) {
            return false;
        }
        HelpSettings::put($workspace, ['on' => true] + $draft['settings']);

        return true;
    }

    /** El título, si el negocio no ha escrito otro. */
    public static function title(Workspace $workspace): string
    {
        $name = BusinessProfile::for($workspace)['name'];

        return (string) __('Ayuda de :name', ['name' => $name !== '' ? $name : $workspace->name]);
    }

    private static function key(string $token): string
    {
        return 'igr:help-preview:'.$token;
    }
}
