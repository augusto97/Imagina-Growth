<?php

declare(strict_types=1);

namespace App\Domain\Platform\Support;

use App\Domain\Platform\Models\Impersonation;
use App\Domain\Workspaces\Models\User;

/**
 * La entrada «como esta persona» de la petición en curso (0.68.0). Es `scoped` en el contenedor: se vacía en cada
 * petición y en cada trabajo (FrankenPHP reutiliza el proceso). La llena `Http\ImpersonationGuard` y la leen
 * `RecordAuditLog`, `TwoFactorRequirement`, `PlatformSupport::denyNewAccess` y `/api/me`.
 */
final class CurrentImpersonation
{
    private ?Impersonation $impersonation = null;

    private ?User $impersonator = null;

    public function set(Impersonation $impersonation, User $impersonator): void
    {
        $this->impersonation = $impersonation;
        $this->impersonator = $impersonator;
    }

    public function clear(): void
    {
        $this->impersonation = null;
        $this->impersonator = null;
    }

    public function get(): ?Impersonation
    {
        return $this->impersonation;
    }

    public function impersonator(): ?User
    {
        return $this->impersonator;
    }

    /** ¿Esta petición va como otra persona? Fuera de una petición (consola, trabajos) siempre es falso. */
    public static function active(): bool
    {
        return app(self::class)->get() !== null;
    }

    /** El ID interno de quien entró, para el registro de actividad; null si la petición no va como otra persona. */
    public static function impersonatorId(): ?string
    {
        $user = app(self::class)->impersonator();

        return $user instanceof User ? (string) $user->getKey() : null;
    }
}
