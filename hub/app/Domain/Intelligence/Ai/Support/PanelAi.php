<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * La IA que se pide desde el panel (0.84.0): «Sugerir», «Mejorar», «Pregúntale a la IA», «Probar el agente», el copiloto… esperan
 * la respuesta dentro de su petición, en los mismos hilos que atienden la bandeja. Con la IA lenta o caída, unas pocas
 * personas dejaban al hub sin hilos, y PHP cortaba a los 60 segundos con un error que no decía nada.
 *
 * - **Plazo:** todo lo que pida una petición a la IA cabe en `SECONDS`, así la persona lee «la IA no respondió».
 * - **Cupos:** solo la mitad de los hilos puede estar esperando a la IA. Una petición toma un cupo en su primera llamada y lo
 *   suelta al terminar; sin cupo no espera: lo dice enseguida (`AiUnavailable` con `busy`).
 *
 * Lo que corre en la cola (el agente, los resúmenes, los clasificadores) no pasa por aquí: tiene sus propios procesos.
 */
final class PanelAi
{
    /** Menos que el corte de PHP (`max_execution_time`, 60 s): queda tiempo para responder. */
    public const SECONDS = 45;

    public const KEY = 'igr-ai:panel:';

    private static bool $panel = false;

    private static ?Lock $slot = null;

    /**
     * Corre una petición del panel (`App\Http\Middleware\LimitPanelAi`).
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function during(callable $fn): mixed
    {
        if (self::$panel) {
            return $fn();
        }
        self::$panel = true;
        try {
            return AiDeadline::within(self::SECONDS, $fn);
        } finally {
            self::$slot?->release();
            self::$panel = false;
            self::$slot = null;
        }
    }

    /** Antes de llamar a la IA: aparta el cupo de esta petición, uno solo aunque llame varias veces. */
    public static function enter(): void
    {
        if (! self::$panel || self::$slot !== null) {
            return;
        }
        $limit = self::limit();
        // Empieza en uno al azar: con cupos libres, casi siempre acierta al primero.
        $first = random_int(0, $limit - 1);
        for ($i = 0; $i < $limit; $i++) {
            $lock = Cache::lock(self::KEY.(($first + $i) % $limit), self::SECONDS + 15);
            if ($lock->get()) {
                self::$slot = $lock;

                return;
            }
        }

        throw new AiUnavailable('busy', self::busy());
    }

    public static function busy(): string
    {
        return (string) __('La IA está atendiendo otros pedidos. Inténtalo de nuevo en unos segundos.');
    }

    /** Cuántas peticiones pueden esperar a la IA a la vez: la mitad de los hilos del servidor web (`infra/bin/growth-web`). */
    public static function limit(): int
    {
        $set = config('igr-ai.panel_requests');
        if (is_numeric($set) && (int) $set > 0) {
            return (int) $set;
        }
        $threads = (int) getenv('GROWTH_PHP_MAX_THREADS');

        return max(1, intdiv($threads > 0 ? $threads : 16, 2));
    }
}
