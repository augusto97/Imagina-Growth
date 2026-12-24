<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Inbox\Models\ConversationMention;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ChangeMemberRole
{
    public function __construct(private RecordAuditLog $audit, private ReleaseMember $release, private ChangeAgencyTeam $agency) {}

    /**
     * $role null = quitar del espacio de trabajo. Solo cambia el equipo de ese negocio: quien además entra a todos los clientes por la agencia
     * sigue entrando, y eso se decide aparte (`ChangeAgencyTeam`, 0.87.0).
     */
    public function handle(Workspace $workspace, User $member, ?WorkspaceRole $role, ?WorkspaceRole $actorRole): void
    {
        $current = $workspace->users()->whereKey($member->id)->first()?->pivot?->getAttribute('role');
        if ($current === null) {
            throw ValidationException::withMessages(['member' => __('Esa persona no es miembro.')]);
        }
        $touchesOwner = $current === WorkspaceRole::Owner->value || $role === WorkspaceRole::Owner;
        if ($touchesOwner && $actorRole !== WorkspaceRole::Owner) {
            throw ValidationException::withMessages(['role' => __('Solo un dueño puede cambiar a un dueño.')]);
        }
        if ($current === WorkspaceRole::Owner->value && $role !== WorkspaceRole::Owner) {
            $owners = $workspace->users()->wherePivot('role', WorkspaceRole::Owner->value)->count();
            if ($owners <= 1) {
                throw ValidationException::withMessages(['role' => __('El espacio de trabajo debe tener al menos un dueño.')]);
            }
        }

        if ($role === null) {
            DB::transaction(function () use ($workspace, $member, $current): void {
                $workspace->users()->detach($member->id);
                $this->release->handle($workspace, $member);
                // 0.81.0: el registro dice si lo quitaron o se fue por su cuenta.
                $this->audit->handle(auth()->id() === $member->id ? 'member.left' : 'member.removed', $member, ['role' => $current], $workspace->id, $workspace->account_id);
            });

            return;
        }
        $workspace->users()->updateExistingPivot($member->id, ['role' => $role->value]);
        $this->leavesInbox($workspace, $member, $role);
        $this->audit->handle('member.role_changed', $member, ['from' => $current, 'to' => $role->value], $workspace->id, $workspace->account_id);
    }

    /**
     * Quien deja de atender la bandeja deja de ver los chats donde lo nombraron (0.88.0): si más adelante vuelve a atender, no los
     * recupera solo porque sigan dentro de los 30 días.
     */
    private function leavesInbox(Workspace $workspace, User $member, WorkspaceRole $role): void
    {
        if (! $role->can('useInbox')) {
            app(CurrentWorkspace::class)->run($workspace, fn () => ConversationMention::endFor($member->id));
        }
    }

    /**
     * Desde Plataforma → Clientes (0.67.1): cambia o quita a cualquier persona, también al último dueño, porque la
     * plataforma crea los negocios de sus clientes sin dueño y los cobra ella. En una agencia, el perfil de la cuenta
     * sigue al del negocio: dueño = dueño de la agencia, administrador = equipo de la agencia y cualquier otro perfil
     * (o sacarla del último negocio de la agencia) la saca de la cuenta.
     */
    public function byPlatform(Workspace $workspace, User $member, ?WorkspaceRole $role, User $actor): void
    {
        $current = $workspace->users()->whereKey($member->id)->first()?->pivot?->getAttribute('role');
        if ($current === null) {
            throw ValidationException::withMessages(['member' => __('Esa persona no es miembro.')]);
        }
        $account = Account::query()->where('type', AccountType::Agency->value)->find($workspace->account_id);
        DB::transaction(function () use ($workspace, $member, $role, $current, $actor, $account): void {
            if ($account !== null) {
                $this->agency->lock($account->id); // la cuenta y después el negocio, como en todas partes
            }
            if ($role === null) {
                $workspace->users()->detach($member->id);
                $this->release->handle($workspace, $member);
                $this->audit->handle('member.removed', $member, ['role' => $current, 'by' => 'platform'], $workspace->id, $workspace->account_id, $actor->id);
            } elseif ($current !== $role->value) {
                $workspace->users()->updateExistingPivot($member->id, ['role' => $role->value]);
                $this->leavesInbox($workspace, $member, $role);
                $this->audit->handle('member.role_changed', $member, ['from' => $current, 'to' => $role->value, 'by' => 'platform'], $workspace->id, $workspace->account_id, $actor->id);
            }
            if ($account !== null) {
                $this->syncAgencyRole($account, $member, $role, $actor);
            }
        });
    }

    private function syncAgencyRole(Account $account, User $member, ?WorkspaceRole $role, User $actor): void
    {
        if ($role === null && $member->workspaces()->where('workspaces.account_id', $account->id)->exists()) {
            return; // sigue en otro negocio de la agencia
        }
        $this->agency->byPlatform($account, $member, match ($role) {
            WorkspaceRole::Owner => AccountRole::AgencyOwner,
            WorkspaceRole::Admin => AccountRole::AgencyMember,
            default => null,
        }, $actor);
    }
}
