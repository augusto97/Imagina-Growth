<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla de a quién le llega lo que es «para el dueño» (0.81.0): a los dueños del negocio y, si no tiene ninguno (la
 * plataforma puede crear un negocio sin dueño), a sus administradores. No se inventa un dueño ni cambia ningún rol.
 *
 * Los avisos que eligen todos (dueños y administradores) no pasan por aquí: `DailySummary`, `ConnectionAlerts`, `NotifyTeam`.
 */
final class WorkspaceOwners
{
    /** @return Collection<int, User> con sus preferencias de avisos (`pivot->notifications`), de la persona más antigua a la más nueva */
    public static function users(Workspace $workspace): Collection
    {
        /** @var Collection<int, User> $people */
        $people = $workspace->users()->withPivot('notifications')->wherePivotIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])
            ->orderBy('workspace_user.created_at')->get()->toBase();
        $owners = $people->filter(fn (User $u) => $u->getRelationValue('pivot')?->getAttribute('role') === WorkspaceRole::Owner->value)->values();

        return $owners->isNotEmpty() ? $owners : $people->values();
    }

    /** @return list<string> */
    public static function emails(Workspace $workspace): array
    {
        return array_values(self::users($workspace)->map(fn (User $u) => (string) $u->email)->all());
    }

    /** ¿La cuenta no tiene quien la maneje? */
    public static function missing(Account $account): bool
    {
        return self::accountsWithout([(string) $account->id]) !== [];
    }

    /**
     * Las cuentas sin quien las maneje: ni una dueña de la cuenta ni, en una directa, un dueño en alguno de sus negocios.
     *
     * @param  list<string>  $accountIds
     * @return list<string>
     */
    public static function accountsWithout(array $accountIds): array
    {
        return $accountIds === [] ? [] : array_values(DB::table('accounts')->whereIn('accounts.id', $accountIds)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('account_user')->whereColumn('account_user.account_id', 'accounts.id')->where('account_user.role', AccountRole::AgencyOwner->value))
            ->where(fn ($q) => $q->where('accounts.type', AccountType::Agency->value)
                ->orWhereNotExists(fn ($w) => $w->selectRaw('1')->from('workspaces')->join('workspace_user', 'workspace_user.workspace_id', '=', 'workspaces.id')
                    ->whereColumn('workspaces.account_id', 'accounts.id')->where('workspace_user.role', WorkspaceRole::Owner->value)))
            ->pluck('accounts.id')->map(fn ($id) => (string) $id)->all());
    }
}
