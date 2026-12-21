<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Events\CallQueuedListener;

/**
 * Las reglas del reparto justo entre negocios (0.72.0, docs/rendimiento.md §9): de quién es un trabajo y cuántos de un
 * mismo negocio pueden estar a la vez en una cola. Los demás de ese negocio esperan aparte, en orden, y entran a medida
 * que terminan los suyos: una campaña o una importación de un cliente no hace esperar a los otros.
 */
final class FairShare
{
    /** El campo del trabajo en la cola con el id del negocio. */
    public const FIELD = 'igr_ws';

    public static function enabled(): bool
    {
        return (bool) config('igr-queues.fair.enabled', true);
    }

    /** Cuántos trabajos de un negocio caben a la vez en la cola (en espera y corriendo). 0 = sin límite. */
    public static function window(string $queue): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $windows = (array) config('igr-queues.fair.windows', []);

        return max(0, (int) ($windows[$queue] ?? config('igr-queues.fair.window', 20)));
    }

    /** El negocio de un trabajo o de un oyente en cola (por su evento). null = no es de ninguno y nunca espera turno. */
    public static function workspaceOf(mixed $job): ?string
    {
        if ($job instanceof CallQueuedListener) {
            foreach ((array) $job->data as $event) {
                $id = self::idOf($event);
                if ($id !== null) {
                    return $id;
                }
            }

            return null;
        }

        return self::idOf($job);
    }

    private static function idOf(mixed $value): ?string
    {
        if (! is_object($value)) {
            return null;
        }
        // `workspaceId` puede ser privada o de otro tipo: solo cuenta una pública con texto.
        $id = $value instanceof WorkspaceAware ? $value->workspaceId() : (get_object_vars($value)['workspaceId'] ?? null);

        return is_string($id) && $id !== '' && strlen($id) <= 64 ? $id : null;
    }
}
