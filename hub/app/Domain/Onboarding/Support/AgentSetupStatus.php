<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Support;

use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Dónde va «Tu agente aprende» (0.15.0): `idle`, `running`, `ready`, `failed` o `unavailable`, con la propuesta cuando
 * está lista. Vive un día en la caché, cifrado (trae textos del negocio y de sus chats, ya sin datos de clientes).
 */
final class AgentSetupStatus
{
    public const TTL_HOURS = 24;

    /** Una corrida que no terminó en este tiempo se da por caída y se puede volver a pedir. */
    public const STALE_MINUTES = 10;

    /** @return array<string, mixed> */
    public static function get(string $workspaceId): array
    {
        $raw = Cache::get(self::key($workspaceId));
        $data = is_string($raw) ? rescue(fn () => Crypt::decrypt($raw), null, false) : null;
        if (! is_array($data)) {
            return ['status' => 'idle'];
        }
        if (($data['status'] ?? null) === 'running' && isset($data['started_at']) && now()->subMinutes(self::STALE_MINUTES)->gt((string) $data['started_at'])) {
            return ['status' => 'failed', 'reason' => 'timeout'];
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function put(string $workspaceId, array $data): void
    {
        Cache::put(self::key($workspaceId), Crypt::encrypt($data), now()->addHours(self::TTL_HOURS));
    }

    public static function forget(string $workspaceId): void
    {
        Cache::forget(self::key($workspaceId));
    }

    private static function key(string $workspaceId): string
    {
        return RedisKey::for($workspaceId, 'onboarding:agent-learn');
    }
}
