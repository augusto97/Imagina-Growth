<?php

declare(strict_types=1);

namespace App\Support\Console;

use App\Support\Monitor\TaskFailures;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Una tarea que recorre muchos negocios o filas no se detiene por uno que falla (0.84.0): se anota y sigue con los demás.
 *
 * Antes, una campaña dañada en un negocio dejaba sin campañas a todos los que venían detrás, y volvía a pasar en cada
 * vuelta. Solo se registran la tarea, los identificadores y el tipo de error: el mensaje puede traer datos de personas.
 */
final class KeepGoing
{
    /** El registro que se busca cuando una tarea deja algo sin hacer. */
    public const LOG = 'igr.task.item_failed';

    /**
     * Corre una parte de la tarea. Devuelve si salió bien.
     *
     * @param  callable(): mixed  $do
     * @param  array<string, scalar|null>  $context  identificadores (nunca nombres, correos ni teléfonos)
     */
    public static function run(string $task, callable $do, array $context = []): bool
    {
        TaskFailures::ran($task);
        try {
            $do();

            return true;
        } catch (Throwable $e) {
            Log::error(self::LOG, ['task' => $task, ...$context, 'error' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            if (is_string($context['workspace'] ?? null)) {
                TaskFailures::item($task, $context['workspace'], $e); // la plataforma ve en qué negocio falla vuelta tras vuelta
            }

            return false;
        }
    }

    /**
     * Corre lo mismo para cada elemento. Devuelve cuántos salieron bien.
     *
     * @template T
     *
     * @param  iterable<T>  $items
     * @param  callable(T): mixed  $do
     * @param  (callable(T): array<string, scalar|null>)|null  $context
     */
    public static function each(string $task, iterable $items, callable $do, ?callable $context = null): int
    {
        $ok = 0;
        TaskFailures::ran($task);
        foreach ($items as $item) {
            $ok += (int) self::run($task, fn () => $do($item), $context === null ? [] : $context($item));
        }

        return $ok;
    }
}
