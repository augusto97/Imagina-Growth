<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Platform\Support\CurrentImpersonation;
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
 * revisión (`exempt` es falso aunque tenga la fecha). Desde la 0.67.0 (A12), a quien administra la plataforma se le pide
 * la 2FA como dueño o administrador de un negocio aunque la instalación no la exija.
 *
 * Desde la 0.81.0, a quien la plataforma le quitó la 2FA (`users.two_factor_reset_at`, `ResetTwoFactor`) se le pide
 * activarla otra vez con cualquier rol, también si la instalación no la exige: ya la usaba (`resetPending`).
 */
final class TwoFactorRequirement
{
    /** Días como máximo de una cuenta para el revisor. */
    public const REVIEW_MAX_DAYS = 30;

    /** ¿A esta persona le falta la 2FA para trabajar con este rol? */
    public static function missing(User $user, WorkspaceRole $role): bool
    {
        // 0.68.0: dentro de la cuenta de otra persona («Entrar como esta persona») quien entró ya pasó su 2FA de la
        // plataforma; a la persona no se le pide la suya para ver lo que ella ve.
        if (CurrentImpersonation::active()) {
            return false;
        }

        return self::resetPending($user) || (self::enforcedFor($user)
            && $role->requiresTwoFactor()
            && ! $user->hasTwoFactorEnabled()
            && ! self::exempt($user));
    }

    /** ¿La plataforma le quitó la 2FA y todavía no la vuelve a activar? */
    public static function resetPending(User $user): bool
    {
        return ! CurrentImpersonation::active() && self::wasReset($user);
    }

    private static function wasReset(User $user): bool
    {
        return ($user->getAttributes()['two_factor_reset_at'] ?? null) !== null && ! $user->hasTwoFactorEnabled() && ! self::exempt($user);
    }

    /** ¿La plataforma le pide la 2FA a esta persona? (para la SPA: falso con la plataforma sin exigirla o en revisión) */
    public static function requiredFor(User $user): bool
    {
        if (CurrentImpersonation::active()) {
            return false;
        }

        return self::enforcedFor($user) && ! self::exempt($user);
    }

    /**
     * ¿Le faltaría activar la 2FA al entrar ella misma? Sin mirar la entrada «como esta persona» (0.68.0): la franja
     * se lo dice a quien entró, que no la ve porque entra con su propia 2FA.
     */
    public static function pendingFor(User $user): bool
    {
        return self::wasReset($user) || (self::enforcedFor($user) && ! self::exempt($user) && ! $user->hasTwoFactorEnabled());
    }

    /**
     * ¿Se le exige la 2FA? Con la exigencia de la instalación, a todos; sin ella, igual a quien administra la plataforma
     * (0.67.0, auditoría de seguridad A12): su contraseña sola no debe abrir ningún negocio, ni los suyos.
     */
    private static function enforcedFor(User $user): bool
    {
        return (bool) config('igr.require_two_factor') || (bool) ($user->getAttributes()['is_platform_admin'] ?? false);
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
