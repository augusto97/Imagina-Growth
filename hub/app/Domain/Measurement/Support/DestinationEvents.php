<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Support;

use App\Domain\Measurement\Models\AdDestination;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Los eventos que envía algún destino activo del espacio de trabajo (0.42.0, rendimiento): el ConversionRouter lo
 * pregunta antes de cargar el espacio de trabajo y los destinos, así una vista de página de un negocio sin anuncios
 * conectados no hace ninguna consulta. En la caché (`ws:{id}:conv:events`, `TTL` de respaldo) y se borra al crear,
 * borrar o cambiar el estado o los eventos de un destino (`AdDestination::booted`). La regla de cada destino es
 * `AdDestination::sends`.
 */
final class DestinationEvents
{
    /** Respaldo por si el catálogo de eventos cambia con una versión nueva (config). */
    public const TTL_SECONDS = 3600;

    public static function sends(string $workspaceId, string $event): bool
    {
        return in_array($event, self::of($workspaceId), true);
    }

    /** @return list<string> */
    public static function of(string $workspaceId): array
    {
        /** @var list<string> $events */
        $events = Cache::remember(self::key($workspaceId), self::TTL_SECONDS, function () use ($workspaceId): array {
            /** @var array<string, mixed> $map */
            $map = (array) config('igr-measurement.events');
            $out = [];
            $destinations = AdDestination::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)
                ->where('status', 'active')->get(['id', 'workspace_id', 'events_enabled']);
            foreach ($destinations as $destination) {
                foreach (array_keys($map) as $event) {
                    if ($destination->sends((string) $event)) {
                        $out[(string) $event] = true;
                    }
                }
            }

            return array_keys($out);
        });

        return $events;
    }

    public static function forget(string $workspaceId): void
    {
        Cache::forget(self::key($workspaceId));
    }

    private static function key(string $workspaceId): string
    {
        return RedisKey::for($workspaceId, 'conv:events');
    }
}
