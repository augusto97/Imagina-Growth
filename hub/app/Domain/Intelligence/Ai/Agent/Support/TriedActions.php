<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Support\Tenancy\RedisKey;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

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

    /**
     * Lo mismo, y no deja encender una que no se ha probado como está.
     *
     * @return array{tested_hash?: string, tested_at?: Carbon, test_result?: array<string, mixed>}
     *
     * @throws ValidationException
     */
    public static function toSave(string $workspaceId, string $hash, ?AgentAction $action, bool $activate): array
    {
        $tried = self::result($workspaceId, $hash);
        if ($activate && $tried === [] && ! ($action !== null && $action->version_hash === $hash && $action->testedCurrent())) {
            throw ValidationException::withMessages(['tested' => __('Pruébala primero: así sabes que funciona antes de que la use un cliente.')]);
        }

        return $tried;
    }

    /** Una prueba más de esta hora, o el aviso de que ya fueron muchas. */
    public static function take(string $workspaceId, string $what, int $max): void
    {
        $key = 'ws:'.$workspaceId.':'.$what;
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new ThrottleRequestsException(__('Hiciste muchas pruebas en la última hora. Espera un poco y vuelve a probar.'));
        }
        RateLimiter::hit($key, 3600);
    }

    private static function key(string $workspaceId, string $hash): string
    {
        return RedisKey::for($workspaceId, 'action-tried:'.$hash);
    }
}
