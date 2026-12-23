<?php

declare(strict_types=1);

namespace App\Domain\Sites\Support;

use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\RedisKey;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * La línea con cada tienda (0.84.0). Una tienda lenta o caída no puede dejar sin atender a las demás, y tampoco se le cargan
 * decenas de órdenes a la vez:
 *
 * - Como mucho dos órdenes a la vez por tienda.
 * - Tras tres fallos seguidos se le deja descansar cinco minutos; después se prueba con una sola orden: si falla, descansa
 *   otra vez, y si responde, todo vuelve a la normalidad.
 *
 * Quien no alcanza recibe `SiteLineBusy` sin esperar. Dentro de la visita de una persona se espera como máximo
 * `VISIT_SECONDS`; lo que no alcance se termina en la cola (`FinishCoupon`).
 */
final class SiteLine
{
    /** Lo más que espera la visita de una persona a que responda la tienda. */
    public const VISIT_SECONDS = 3;

    public const AT_ONCE = 2;

    public const MAX_FAILURES = 3;

    public const REST_SECONDS = 300;

    /**
     * @template T
     *
     * @param  Closure(): T  $call  la orden (`SendSiteCommand`), que espera `$timeout` segundos
     * @param  int  $wait  segundos que se puede esperar un turno (en la cola; en una visita, ninguno)
     * @return T
     *
     * @throws SiteLineBusy si no se le llamó
     */
    public static function call(Site $site, int $timeout, Closure $call, int $wait = 0): mixed
    {
        $rest = self::resting($site);
        if ($rest > 0) {
            throw new SiteLineBusy($rest);
        }
        $turn = self::turn($site, $timeout + 5, $wait) ?? throw new SiteLineBusy;
        try {
            $result = $call();
            self::answered($site);

            return $result;
        } catch (RuntimeException $e) {
            // Si el plugin rechaza la orden con su motivo, la tienda está respondiendo.
            $e instanceof SiteCommandRejected && $e->errorCode !== null ? self::answered($site) : self::failed($site);

            throw $e;
        } finally {
            $turn->release();
        }
    }

    /** Segundos que faltan para volver a llamarla, o 0. */
    public static function resting(Site $site): int
    {
        $until = Cache::get(self::key($site, 'rest'));

        return is_numeric($until) ? max(0, (int) $until - now()->getTimestamp()) : 0;
    }

    private static function turn(Site $site, int $seconds, int $wait): ?Lock
    {
        $deadline = microtime(true) + $wait;
        do {
            for ($n = 1; $n <= self::AT_ONCE; $n++) {
                $lock = Cache::lock(self::key($site, 'turn:'.$n), $seconds);
                if ($lock->get()) {
                    return $lock;
                }
            }
            if ($wait <= 0) {
                return null;
            }
            usleep(200_000);
        } while (microtime(true) < $deadline);

        return null;
    }

    private static function answered(Site $site): void
    {
        if (Cache::get(self::key($site, 'fails')) !== null) {
            Cache::forget(self::key($site, 'fails'));
            Cache::forget(self::key($site, 'rest'));
        }
    }

    private static function failed(Site $site): void
    {
        $key = self::key($site, 'fails');
        Cache::add($key, 0, 3600);
        if ((int) Cache::increment($key) >= self::MAX_FAILURES) {
            Cache::put(self::key($site, 'rest'), now()->getTimestamp() + self::REST_SECONDS, self::REST_SECONDS);
        }
    }

    private static function key(Site $site, string $name): string
    {
        return RedisKey::for($site->workspace_id, 'site_line:'.$site->id.':'.$name);
    }
}
