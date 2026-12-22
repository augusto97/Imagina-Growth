<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Billing\Plans\AssignPlan;
use App\Domain\Workspaces\Data\WorkspaceData;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * La plataforma da de alta un cliente: la empresa (cuenta directa o agencia), su primer espacio de trabajo, el plan
 * y la invitación a la primera persona con el perfil que se eligió (0.67.1: antes siempre entraba como dueña). Quien
 * la crea no queda dentro del espacio del cliente. En una agencia, el dueño también queda como dueño de la cuenta y
 * el administrador como equipo de la agencia; nadie recibe acceso a la Plataforma.
 */
final class CreateClientAccount
{
    public function __construct(
        private readonly CreateWorkspace $workspaces,
        private readonly InviteToWorkspace $invite,
        private readonly AssignPlan $assignPlan,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  array{name: string, type: string, country: string, billing_email?: string|null, plan_id?: string|null, owner_email: string, role?: string|null}  $account
     * @return array{account: Account, workspace: Workspace, invitation: Invitation, invite_url: string}
     */
    public function handle(User $actor, array $account, WorkspaceData $workspace): array
    {
        $type = AccountType::from($account['type']);
        [$model, $space] = DB::transaction(function () use ($account, $type, $workspace, $actor): array {
            $model = Account::query()->create([
                'type' => $type,
                'name' => $account['name'],
                'country' => $account['country'],
                'billing_email' => $account['billing_email'] ?? $account['owner_email'],
                'status' => 'active',
            ]);
            $space = $this->workspaces->createInAccount($model, $workspace, null, $actor);
            $this->audit->handle('platform.client_created', $model, ['business_name' => $space->name, 'type' => $type->value], $space->id, $model->id, $actor->id);

            return [$model, $space];
        });

        if (! empty($account['plan_id'])) {
            $this->assignPlan->handle($model, $account['plan_id'], $actor);
        }
        $role = self::role($account['role'] ?? null, $type);
        $issued = $this->invite->handle($space, $actor, $account['owner_email'], $role, self::accountRole($role, $type));

        return ['account' => $model->refresh(), 'workspace' => $space, 'invitation' => $issued->invitation, 'invite_url' => $issued->url];
    }

    /** Sin perfil (una SPA anterior a la 0.67.1), Administrador: nunca se crea un dueño sin elegirlo. */
    public static function role(?string $value, AccountType $type): WorkspaceRole
    {
        $role = WorkspaceRole::tryFrom((string) $value) ?? WorkspaceRole::Admin;

        return in_array($role, self::rolesFor($type), true) ? $role : WorkspaceRole::Admin;
    }

    /**
     * Los perfiles que se pueden dar al crear un cliente. Una agencia entra como dueña o administradora: con otro
     * perfil no podría crear ni atender a sus clientes.
     *
     * @return list<WorkspaceRole>
     */
    public static function rolesFor(AccountType $type): array
    {
        return $type === AccountType::Agency ? [WorkspaceRole::Owner, WorkspaceRole::Admin] : WorkspaceRole::cases();
    }

    public static function accountRole(WorkspaceRole $role, AccountType $type): ?AccountRole
    {
        if ($type !== AccountType::Agency) {
            return null;
        }

        return $role === WorkspaceRole::Owner ? AccountRole::AgencyOwner : AccountRole::AgencyMember;
    }
}
