<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Analytics\Ch;
use App\Http\Support\HealthAccess;
use App\Support\AppVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * GET /health/ready (docs/despliegue.md §4): ¿esta versión está lista para atender? MariaDB,
 * ClickHouse y las instancias de Redis (colas y streams; caché; sesiones). Devuelve la versión
 * instalada para que el actualizador no confunda la respuesta de un proceso viejo con la
 * de la versión nueva. Sin datos de clientes. En público solo dice ok o degraded;
 * la versión y cada dependencia, desde la máquina (el actualizador llama a
 * 127.0.0.1) o con el token (S16, HealthAccess).
 */
final class HealthReadyController
{
    public function __invoke(Request $request, Ch $ch): JsonResponse
    {
        if (! HealthAccess::detailed($request)) {
            // En público, la misma respuesta unos segundos (0.67.0, F15); el actualizador siempre mide en el momento.
            $ok = HealthAccess::publicOk('ready', fn (): bool => ! in_array(false, self::checks($ch), true));

            return response()->json(['status' => $ok ? 'ok' : 'degraded'], $ok ? 200 : 503, ['Cache-Control' => 'no-store']);
        }
        $checks = self::checks($ch);
        $ok = ! in_array(false, $checks, true);

        return response()->json([
            'status' => $ok ? 'ok' : 'degraded',
            'version' => AppVersion::current(),
            'checks' => $checks,
        ], $ok ? 200 : 503, ['Cache-Control' => 'no-store']);
    }

    /** @return array<string, bool> */
    private static function checks(Ch $ch): array
    {
        $checks = [
            'mariadb' => self::check(fn () => DB::select('SELECT 1') !== []),
            'clickhouse' => self::check(fn () => $ch->ping()),
            'redis_queue' => self::check(fn () => (bool) Redis::connection('ingest')->command('ping')),
            'redis_cache' => self::check(fn () => (bool) Redis::connection('cache')->command('ping')),
        ];
        // Las sesiones en su propia instancia (0.67.0, F1): si no arrancó, el actualizador vuelve a la versión anterior.
        if (config('session.driver') === 'redis') {
            $checks['redis_sessions'] = self::check(fn () => (bool) Redis::connection((string) (config('session.connection') ?: 'default'))->command('ping'));
        }

        return $checks;
    }

    private static function check(callable $probe): bool
    {
        try {
            return (bool) $probe();
        } catch (Throwable) {
            return false;
        }
    }
}
