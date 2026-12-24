<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Lo que ya se probó antes de guardarlo (0.90.0): la pantalla deja probar una acción mientras se arma, y al guardarla con lo mismo queda
 * probada. Se recuerda la huella de lo probado, nunca sus datos, durante una hora.
 */
final class TriedActions
{
    private const SECONDS = 3600;

    public static function keep(string $workspaceId, string $hash, ActionOutcome $outcome): void
    {
        $key = self::key($workspaceId, $hash);
        if ($outcome->ok) {
            Cache::put($key, ['at' => now()->getTimestamp(), 'http_status' => $outcome->httpStatus, 'ms' => $outcome->ms], self::SECONDS);
        } else {
            Cache::forget($key);
        }
    }

    /**
     * Lo que se guarda con la acción si ya se probó así, o nada.
     *
     * @return array{tested_hash?: string, tested_at?: Carbon, test_result?: array<string, mixed>}
     */
    public static function result(string $workspaceId, string $hash): array
    {
        $tried = Cache::get(self::key($workspaceId, $hash));

        return ! is_array($tried) ? [] : ['tested_hash' => $hash, 'tested_at' => now()->setTimestamp((int) $tried['at']),
            'test_result' => ['ok' => true, 'http_status' => $tried['http_status'] ?? null, 'ms' => (int) ($tried['ms'] ?? 0), 'error' => null, 'preview' => null]];
    }

    private static function key(string $workspaceId, string $hash): string
    {
        return RedisKey::for($workspaceId, 'action-tried:'.$hash);
    }
}
