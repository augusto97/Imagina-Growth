<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AcceptInvitation
{
    public function __construct(private RecordAuditLog $audit, private ChangeAgencyTeam $agency) {}

    public function handle(string $token, User $user): Workspace
    {
        /** @var Invitation|null $invitation */
        $invitation = Invitation::withoutWorkspaceScope()->where('token_hash', hash('sha256', $token))->first();
        if ($invitation === null || ! $invitation->isPending()) {
            throw ValidationException::withMessages(['token' => __('La invitación no existe o ya venció.')]);
        }
        if (mb_strtolower($user->email) !== $invitation->email) {
            throw ValidationException::withMessages(['token' => __('La invitación es para otro correo.')]);
        }

        $workspace = Workspace::query()->findOrFail($invitation->workspace_id);

        // 0.67.0 (auditoría de seguridad D7.1): quien ya es miembro conserva su rol. Aceptar una invitación vieja no
        // cambia a un dueño por un rol menor (el negocio podía quedar sin dueño) ni sube a nadie por fuera de «Equipo».
        $current = $workspace->users()->whereKey($user->id)->first()?->pivot?->getAttribute('role');
        $role = is_string($current) ? $current : $invitation->role->value;

        // La de alguien de una agencia (la manda la plataforma o el dueño de la agencia, 0.87.0) trae además el acceso a todos sus clientes.
        $accountRole = AccountRole::tryFrom((string) $invitation->account_role);
        $account = $accountRole !== null ? Account::query()->find($workspace->account_id) : null;

        DB::transaction(function () use ($invitation, $user, $workspace, $current, $accountRole, $account): void {
            if ($accountRole !== null && $account !== null) {
                $this->agency->fromInvitation($account, $user, $accountRole, $invitation->invited_by);
            }
            if (! is_string($current)) {
                $workspace->users()->attach($user->id, ['role' => $invitation->role->value]);
            }
            $invitation->forceFill(['accepted_at' => now()])->save();
        });
        $this->audit->handle('member.joined', $user, ['role' => $role] + (is_string($current) ? ['already_member' => true] : []), $workspace->id, $workspace->account_id, $user->id);

        return $workspace;
    }
}
