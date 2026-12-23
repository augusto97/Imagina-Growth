<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Exceptions\BookingBusy;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Los dos candados de la agenda (0.79.0, docs/diseno/acciones-chat-citas-pago.md §9):
 *
 * - `run`: uno por negocio. Todo lo que ocupa una hora (agendar, apartar, mover, confirmar un pago) pasa de a uno: dos
 *   servicios que atiende la misma persona no se cruzan. Dentro va una transacción que se repite si la base la descarta.
 *   Nada de afuera (la pasarela, Google) se llama aquí adentro.
 * - `hold`: uno por hora apartada, para lo que la cambia de estado (vencer, confirmar, soltar). Si se necesitan los dos,
 *   primero este.
 */
final class AgendaLock
{
    private const WAIT = 5;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws BookingBusy si otra reserva no soltó la agenda a tiempo: no se guardó nada
     */
    public static function run(string $workspaceId, Closure $work): mixed
    {
        return self::locked('igr:booking:'.$workspaceId, 20, self::WAIT, fn () => DB::transaction($work, 3));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     *
     * @throws BookingBusy si alguien más la está cambiando y no terminó a tiempo
     */
    public static function hold(string $holdId, Closure $work): mixed
    {
        // Más largo que el trabajo que la confirma: adentro se escribe en el calendario y salen los avisos.
        return self::locked('igr:booking:hold:'.$holdId, 150, 2 * self::WAIT, $work);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private static function locked(string $key, int $seconds, int $wait, Closure $work): mixed
    {
        $lock = Cache::lock($key, $seconds);
        try {
            $lock->block($wait);
        } catch (LockTimeoutException) {
            throw new BookingBusy(__('Hay varias reservas a la vez. Inténtalo de nuevo.'));
        }
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }
}
