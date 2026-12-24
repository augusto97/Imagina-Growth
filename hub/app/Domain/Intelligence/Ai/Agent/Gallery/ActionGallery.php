<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Gallery;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use RuntimeException;

/**
 * Las acciones listas para elegir (0.90.0, docs/diseno/conexiones-abiertas.md §3): **la** forma de leer `resources/actions/<clave>.json`. Cómo
 * se escribe una está en `resources/actions/LEEME.md` y lo que tiene que cumplir lo revisa `tests/Feature/Agent/ActionGalleryFilesTest.php`; por
 * eso aquí se confía en el archivo.
 */
final class ActionGallery
{
    /** @var array<string, GalleryApp>|null */
    private static ?array $apps = null;

    /** @return array<string, GalleryApp> por su clave, en el orden en que se ofrecen */
    public static function all(): array
    {
        if (self::$apps !== null) {
            return self::$apps;
        }
        $apps = [];
        foreach (glob(resource_path('actions/*.json')) ?: [] as $path) {
            $raw = json_decode((string) file_get_contents($path), true);
            if (! is_array($raw)) {
                throw new RuntimeException('La acción '.basename($path).' no es un JSON válido.');
            }
            $apps[basename($path, '.json')] = GalleryApp::fromArray(basename($path, '.json'), $raw);
        }
        uasort($apps, fn (GalleryApp $a, GalleryApp $b): int => [$a->position, $a->key] <=> [$b->position, $b->key]);

        return self::$apps = $apps;
    }

    public static function find(?string $key): ?GalleryApp
    {
        return $key === null ? null : self::all()[$key] ?? null;
    }

    /** De cuál salió esa acción, o null si es de «Tu propio sistema». */
    public static function of(AgentAction $action): ?GalleryApp
    {
        return $action->type === 'http' ? self::find($action->template) : null;
    }
}
