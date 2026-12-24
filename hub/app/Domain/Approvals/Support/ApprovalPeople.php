<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * El equipo de un negocio visto por quien pide una aprobación (0.94.0): quién es de la casa y quién de la agencia que lo atiende. Que apruebe
 * la agencia no es que apruebe el cliente.
 *
 * @phpstan-type Member array{id: string, public_id: string, name: string, email: string, role: string, owner: bool, agency: bool}
 */
final class ApprovalPeople
{
    /** @return list<Member> los dueños primero; quien solo entra por la agencia no está */
    public static function team(Workspace $workspace): array
    {
        $agency = array_flip(self::agency($workspace));
        $out = [];
        foreach ($workspace->users()->orderBy('workspace_user.created_at')->get(['users.id', 'users.name', 'users.email']) as $user) {
            /** @var User $user */
            $role = (string) $user->getRelationValue('pivot')?->getAttribute('role');
            $out[] = ['id' => (string) $user->id, 'public_id' => $user->publicId(), 'name' => (string) $user->name, 'email' => (string) $user->email,
                'role' => $role, 'owner' => $role === WorkspaceRole::Owner->value, 'agency' => isset($agency[(string) $user->id])];
        }
        usort($out, fn (array $a, array $b): int => [$a['agency'], ! $a['owner']] <=> [$b['agency'], ! $b['owner']]);

        return $out;
    }

    /**
     * Los dueños del negocio que no son de la agencia. Vacío si el cliente no tiene cuenta.
     *
     * @param  list<Member>  $team
     * @return list<string>
     */
    public static function owners(array $team): array
    {
        return array_values(array_column(array_filter($team, fn (array $m): bool => $m['owner'] && ! $m['agency']), 'id'));
    }

    /** @return list<string> la gente de la agencia del negocio; vacío si no es de una */
    private static function agency(Workspace $workspace): array
    {
        return array_values(DB::table('account_user')->join('accounts', 'accounts.id', '=', 'account_user.account_id')->where('account_user.account_id', $workspace->account_id)
            ->where('accounts.type', AccountType::Agency->value)->pluck('account_user.user_id')->map(fn ($id) => (string) $id)->all());
    }
}
