<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Cómo le está yendo a la IA de la plataforma (lote 0.5.1), para la revisión de la instalación: la última llamada
 * que falló (cuándo, qué función, qué modelo, la clave de `AiProviderError` y el detalle sin secretos), la última
 * que salió bien y si el gateway está llamando «sin lo opcional» (herramientas sin `strict` y sin el respaldo del
 * servidor) porque Anthropic lo rechazó. Vive en la caché: no es historia, es el estado de ahora.
 */
final class AiHealth
{
    private const FAILURE = 'igr-ai:health:failure';

    private const SUCCESS = 'igr-ai:health:success';

    private const RELAXED = 'igr-ai:health:relaxed:';

    /** Horas que el gateway sigue «sin lo opcional» después de que Anthropic lo rechazó. */
    public const RELAXED_HOURS = 6;

    public static function failure(string $feature, string $model, string $code, string $detail): void
    {
        Cache::put(self::FAILURE, ['at' => now()->toIso8601String(), 'feature' => $feature, 'model' => $model, 'code' => $code, 'detail' => $detail], now()->addDays(7));
    }

    public static function success(): void
    {
        Cache::put(self::SUCCESS, now()->toIso8601String(), now()->addDays(7));
    }

    /**
     * El gateway llamará a este modelo sin `strict` ni el respaldo del servidor durante un rato. `key`: la clave del
     * negocio (0.70.0); null, la de la plataforma.
     */
    public static function relax(string $model, string $code, string $detail, ?string $key = null): void
    {
        Cache::put(self::RELAXED.self::fingerprint($model, $key), ['at' => now()->toIso8601String(), 'model' => $model, 'code' => $code, 'detail' => $detail],
            now()->addHours(self::RELAXED_HOURS));
    }

    public static function relaxed(string $model, ?string $key = null): bool
    {
        return Cache::has(self::RELAXED.self::fingerprint($model, $key));
    }

    /**
     * @return array{failure: array{at: string, feature: string, model: string, code: string, detail: string}|null, success: string|null, relaxed: array{at: string, model: string, code: string, detail: string}|null}
     */
    public static function state(?string $model = null): array
    {
        $failure = Cache::get(self::FAILURE);
        $success = Cache::get(self::SUCCESS);
        $relaxed = $model !== null ? Cache::get(self::RELAXED.self::fingerprint($model)) : null;

        return [
            'failure' => is_array($failure) ? ['at' => self::str($failure, 'at'), 'feature' => self::str($failure, 'feature'), 'model' => self::str($failure, 'model'),
                'code' => self::str($failure, 'code'), 'detail' => self::str($failure, 'detail')] : null,
            'success' => is_string($success) ? $success : null,
            'relaxed' => is_array($relaxed) ? ['at' => self::str($relaxed, 'at'), 'model' => self::str($relaxed, 'model'), 'code' => self::str($relaxed, 'code'),
                'detail' => self::str($relaxed, 'detail')] : null,
        ];
    }

    /** @param array<mixed> $row lo que se guardó en la caché */
    private static function str(array $row, string $key): string
    {
        return is_string($row[$key] ?? null) ? $row[$key] : '';
    }

    public static function forget(): void
    {
        Cache::forget(self::FAILURE);
        Cache::forget(self::SUCCESS);
    }

    /** Por clave y modelo: otra clave (otra cuenta de Anthropic) vuelve a probar con todo. */
    private static function fingerprint(string $model, ?string $key = null): string
    {
        return sha1(($key ?? (string) config('igr-ai.api_key')).'|'.$model);
    }
}
