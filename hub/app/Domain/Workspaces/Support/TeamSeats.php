<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Las personas del equipo frente al límite del plan (`users` de `config/igr-plans.php`, M21; E20 de la revisión de
 * 2026-12): cuentan los miembros y las invitaciones pendientes que no han vencido, porque cada una ocupa un lugar al
 * aceptarse. Sin la clave en el plan no hay tope. Las invitaciones de la plataforma o de la agencia (alta de un
 * cliente, `InviteToWorkspace`) no pasan por aquí.
 */
final class TeamSeats
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public function limit(Workspace $workspace): ?int
    {
        $limit = $this->entitlements->limit($workspace, 'users');

        return $limit === null ? null : max(0, (int) $limit);
    }

    /** Miembros más invitaciones pendientes; `$except` no cuenta la invitación de ese correo (se va a reemplazar). */
    public function used(Workspace $workspace, ?string $except = null): int
    {
        $pending = Invitation::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->when($except !== null, fn ($q) => $q->where('email', '!=', mb_strtolower(trim((string) $except))))
            ->count();

        return $workspace->users()->count() + $pending;
    }

    /** ¿Cabe una persona más? */
    public function hasRoom(Workspace $workspace, ?string $except = null): bool
    {
        $limit = $this->limit($workspace);

        return $limit === null || $this->used($workspace, $except) < $limit;
    }

    /** @return array{used: int, limit: int|null} */
    public function summary(Workspace $workspace): array
    {
        return ['used' => $this->used($workspace), 'limit' => $this->limit($workspace)];
    }
}
