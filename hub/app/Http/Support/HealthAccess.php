<?php

declare(strict_types=1);

namespace App\Http\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * ¿Quién ve el detalle de /health y /health/ready? (S16). En público solo se dice si está bien o no; el detalle
 * (cada dependencia, el atraso de los streams, la versión) sale:
 *
 * - desde la propia máquina: la conexión viene de 127.0.0.1 o ::1 **sin** encabezados de proxy (Caddy siempre agrega
 *   X-Forwarded-For, así que lo que llega de Internet nunca cuenta como local); así lo usa `growth-update`;
 * - o con `IGR_HEALTH_TOKEN` en `X-IGR-Health-Token` o `Authorization: Bearer` (monitores externos).
 *
 * La respuesta pública (ok o degraded) se reutiliza unos segundos y va con tope por IP (0.67.0, F15/B20): una lluvia
 * de consultas ya no se convierte en una consulta a MariaDB, ClickHouse y Redis por cada una.
 */
final class HealthAccess
{
    private const PROXY_HEADERS = ['X-Forwarded-For', 'Forwarded', 'X-Real-Ip', 'X-Forwarded-Host', 'Cf-Connecting-Ip'];

    public static function detailed(Request $request): bool
    {
        $token = (string) config('igr.health.token');
        if ($token !== '') {
            $given = (string) ($request->header('X-IGR-Health-Token') ?: $request->bearerToken() ?: '');
            if ($given !== '' && hash_equals($token, $given)) {
                return true;
            }
        }

        return self::fromThisMachine($request);
    }

    /**
     * ¿Está bien? (la respuesta pública), reutilizada `igr.health.public_cache_seconds`. Si la caché no responde, se
     * mide en el momento.
     *
     * @param  callable(): bool  $probe
     */
    public static function publicOk(string $name, callable $probe): bool
    {
        $seconds = max(0, (int) config('igr.health.public_cache_seconds', 5));
        if ($seconds === 0) {
            return $probe();
        }
        try {
            return (bool) Cache::remember('igr:health:public:'.$name, $seconds, static fn (): int => $probe() ? 1 : 0);
        } catch (Throwable) {
            return $probe();
        }
    }

    public static function fromThisMachine(Request $request): bool
    {
        // La IP de la conexión, no $request->ip(): esa sigue a X-Forwarded-For y la puede escribir cualquiera.
        $peer = $request->server->get('REMOTE_ADDR');
        if (! is_string($peer) || ! in_array($peer, ['127.0.0.1', '::1'], true)) {
            return false;
        }
        foreach (self::PROXY_HEADERS as $header) {
            if ($request->headers->has($header)) {
                return false;
            }
        }

        return true;
    }
}
