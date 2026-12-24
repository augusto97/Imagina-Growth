<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\AgentApps\Models\AgentApp;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * Los turnos para usar otras apps (0.90.0, docs/diseno/conexiones-abiertas.md §4): una app lenta no ocupa todos los procesos que contestan los
 * chats (`ai:live`). Cada app usa la mitad como mucho, y entre todas las que vienen lentas siempre queda uno libre. Quien no alcanza turno espera un
 * momento y, si no le toca, contesta que está ocupada: no es una falla de la app.
 */
final class AppSlots
{
    /** Más que lo que dura un uso: si el proceso se muere, el turno se libera solo. */
    private const HOLD = 20;

    private const SLOW_SECONDS = 5;

    private const SLOW_MINUTES = 10;

    /**
     * @template T
     *
     * @param  callable(): T  $use
     * @return T
     *
     * @throws AppError `busy` sin código: nadie llamó a la app
     */
    public static function within(AgentApp $app, Deadline $deadline, callable $use): mixed
    {
        $processes = max(1, (int) config('igr-queues.ai_live_processes', 2));
        $until = microtime(true) + min((float) config('igr-ai.apps.wait_seconds', 3), $deadline->left());
        $held = [];
        try {
            $held[] = self::take('igr-apps:turn:'.$app->id, max(1, intdiv($processes, 2)), $until);
            if (Cache::has(self::slow($app))) {
                $held[] = self::take('igr-apps:slow', max(1, $processes - 1), $until);
            }
            $started = microtime(true);
            try {
                return $use();
            } finally {
                if (microtime(true) - $started >= self::SLOW_SECONDS) {
                    Cache::put(self::slow($app), true, now()->addMinutes(self::SLOW_MINUTES));
                }
            }
        } finally {
            foreach ($held as $lock) {
                $lock->release();
            }
        }
    }

    private static function take(string $name, int $places, float $until): Lock
    {
        while (true) {
            for ($place = 0; $place < $places; $place++) {
                $lock = Cache::lock($name.':'.$place, self::HOLD);
                if ($lock->get()) {
                    return $lock;
                }
            }
            if (microtime(true) >= $until) {
                throw new AppError('busy');
            }
            usleep(150_000);
        }
    }

    private static function slow(AgentApp $app): string
    {
        return 'igr-apps:is-slow:'.$app->id;
    }
}
