<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;

/**
 * **La** regla de la verificación en dos pasos para entrar a un negocio (0.44.1): con `igr.require_two_factor`, el dueño
 * y los administradores (`WorkspaceRole::requiresTwoFactor`) la necesitan, salvo una cuenta para el revisor de Meta o
 * Google (`users.two_factor_exempt_until` en el futuro) que la plataforma da desde Clientes por hasta `REVIEW_MAX_DAYS`
 * días. La usan `ResolveWorkspace`, `MeController` (`require_two_factor`) y las vueltas de las conexiones (Meta,
 * Google e Imagina Whats).
 *
 * Nunca afloja lo de la plataforma: `EnsurePlatformAdmin`, `RequirePlatformTwoFactor`, `PlatformSupport` y Horizon
 * siguen pidiendo la 2FA con `User::hasTwoFactorEnabled()`, y quien administra la plataforma no puede ser cuenta de
 * revisión (`exempt` es falso aunque tenga la fecha).
 */
final class TwoFactorRequirement
{
    /** Días como máximo de una cuenta para el revisor. */
    public const REVIEW_MAX_DAYS = 30;

    /** ¿A esta persona le falta la 2FA para trabajar con este rol? */
    public static function missing(User $user, WorkspaceRole $role): bool
    {
        return (bool) config('igr.require_two_factor')
            && $role->requiresTwoFactor()
            && ! $user->hasTwoFactorEnabled()
            && ! self::exempt($user);
    }

    /** ¿La plataforma le pide la 2FA a esta persona? (para la SPA: falso con la plataforma sin exigirla o en revisión) */
    public static function requiredFor(User $user): bool
    {
        return (bool) config('igr.require_two_factor') && ! self::exempt($user);
    }

    /** ¿Es una cuenta para el revisor vigente? */
    public static function exempt(User $user): bool
    {
        $until = self::until($user);

        return $until !== null && ! (bool) ($user->getAttributes()['is_platform_admin'] ?? false);
    }

    /** Hasta cuándo es cuenta para el revisor, o null si no lo es (o ya venció). */
    public static function until(User $user): ?CarbonImmutable
    {
        // Lee el arreglo crudo primero: un modelo recién creado en memoria no trae la columna (como hasTwoFactorEnabled).
        if (($user->getAttributes()['two_factor_exempt_until'] ?? null) === null) {
            return null;
        }
        $raw = $user->getAttribute('two_factor_exempt_until');
        if (! $raw instanceof \DateTimeInterface) {
            return null;
        }
        $until = CarbonImmutable::instance($raw);

        return $until->isFuture() ? $until : null;
    }
}
