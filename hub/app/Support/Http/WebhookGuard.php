<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * **La** defensa de los avisos entrantes (webhooks) después de revisar la firma o el token (0.67.0, auditoría C2 y C3).
 *
 * - `reject()`: lo que no pasó la firma o el token cuenta en un límite por red (`ClientIp`, limitador `BAD`). Pasado el
 *   tope responde 429 con `Retry-After` y ya no deja registro; antes, una línea por minuto y red (muestreo). Un aviso
 *   bueno no pasa por aquí: la basura de otro nunca bloquea los avisos reales de un proveedor que comparte la IP.
 * - `overAccount()`: tope por cuenta de los avisos **ya verificados** (limitador `ACCOUNT`, `igr-hooks.per_minute`), así
 *   una credencial filtrada no inunda un negocio y la basura no gasta el cupo de nadie.
 *
 * Los dos limitadores se definen en `SecurityHooksServiceProvider`. El tope de tamaño del cuerpo va antes de Laravel
 * (`WebhookBodyLimit`, desde `public/index.php`).
 */
final class WebhookGuard
{
    public const BAD = 'igr-hook-bad';

    public const ACCOUNT = 'igr-hook-account';

    /** Limitador por red de las validaciones por GET y del borrado de datos de Meta (rutas sin firma de proveedor). */
    public const VERIFY = 'igr-hook-verify';

    /** Atributos de la petición que leen los limitadores. */
    public const HOOK = 'igr_hook';

    public const ACCOUNT_KEY = 'igr_hook_account';

    /**
     * La respuesta a un aviso con firma o token malos (por defecto 403), o 429 si su red ya pasó el tope.
     */
    public static function reject(Request $request, string $hook, Response|int $response = 403): Response
    {
        $request->attributes->set(self::HOOK, $hook);
        [$retry, $attempts] = self::hit($request, self::BAD);
        if ($retry !== null) {
            return self::tooMany($retry);
        }
        if ($attempts === 1) {
            Log::warning('igr.webhooks.rejected', ['hook' => $hook]);
        }

        return $response instanceof Response ? $response : response('', $response);
    }

    /** 429 si la cuenta de un aviso ya verificado pasó su tope por minuto; null si sigue. */
    public static function overAccount(Request $request, string $hook, string $account): ?Response
    {
        $request->attributes->set(self::HOOK, $hook);
        $request->attributes->set(self::ACCOUNT_KEY, $account);
        [$retry] = self::hit($request, self::ACCOUNT);

        return $retry !== null ? self::tooMany($retry) : null;
    }

    /** Avisos buenos por minuto de una cuenta de ese tipo (`igr-hooks.per_minute`). */
    public static function perMinute(string $hook): int
    {
        return max(1, (int) config('igr-hooks.per_minute.'.$hook, 600));
    }

    public static function tooMany(int $retryAfter): JsonResponse
    {
        return response()->json([
            'error' => 'too_many_requests',
            'message' => __('Llegaron demasiados avisos seguidos. Intenta de nuevo en :seconds segundos.', ['seconds' => max(1, $retryAfter)]),
        ], 429)->header('Retry-After', (string) max(1, $retryAfter));
    }

    /**
     * Cuenta la petición en el limitador con nombre. Devuelve [segundos para reintentar o null, intentos en la ventana].
     *
     * @return array{0: int|null, 1: int}
     */
    private static function hit(Request $request, string $name): array
    {
        $limiter = RateLimiter::limiter($name);
        $limits = $limiter !== null ? Arr::wrap($limiter($request)) : [];
        $attempts = 0;
        foreach ($limits as $limit) {
            if (! $limit instanceof Limit) {
                continue;
            }
            $key = $name.':'.$limit->key;
            if (RateLimiter::tooManyAttempts($key, $limit->maxAttempts)) {
                return [RateLimiter::availableIn($key), RateLimiter::attempts($key)];
            }
            $attempts = max($attempts, RateLimiter::hit($key, $limit->decaySeconds));
        }

        return [null, $attempts];
    }
}
