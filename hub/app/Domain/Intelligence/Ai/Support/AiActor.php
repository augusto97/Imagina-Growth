<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * A nombre de quién se gasta una llamada a la IA (0.40.0, «Consumo»): la persona con la sesión abierta en la petición
 * (lo que pidió desde la pantalla: «Pregúntale», «Crear con IA», «Pruébalo», «Entrenar»…) o nadie (lo automático: el
 * agente que atiende, los trabajos en cola y los de la noche). `as()` lo fija a mano por si un trabajo corre a nombre
 * de alguien.
 */
final class AiActor
{
    private static bool $fixed = false;

    private static ?string $userId = null;

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function as(?string $userId, callable $fn): mixed
    {
        [$fixed, $prev] = [self::$fixed, self::$userId];
        self::$fixed = true;
        self::$userId = $userId;
        try {
            return $fn();
        } finally {
            self::$fixed = $fixed;
            self::$userId = $prev;
        }
    }

    /** El ID interno de la persona, o null si es automático. */
    public static function current(): ?string
    {
        if (self::$fixed) {
            return self::$userId;
        }
        $guard = Auth::guard();
        if (! $guard->hasUser()) {
            return null;
        }
        $user = $guard->user();

        return $user instanceof User ? (string) $user->getKey() : null;
    }
}
