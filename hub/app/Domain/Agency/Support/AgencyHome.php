<?php

declare(strict_types=1);

namespace App\Domain\Agency\Support;

use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * El negocio propio de una agencia (0.87.0): el primero de su cuenta. Si ese es de un cliente (tiene un dueño que no es de la agencia), no hay
 * negocio propio. Lo que pasa con el acceso a los clientes queda en su registro de actividad, y la gente nueva se invita por ahí: ni una cosa
 * ni la otra van a parar al negocio de un cliente.
 */
final class AgencyHome
{
    public static function own(string $accountId): ?Workspace
    {
        $first = self::first($accountId);

        return $first === null || in_array(WorkspaceRole::Owner->value, self::outsiders($accountId, [$first->id])[$first->id] ?? [], true) ? null : $first;
    }

    /**
     * Por dónde invita esa persona a alguien nuevo: el primer negocio de la agencia donde es del equipo. Uno con un dueño de afuera es de un
     * cliente y no cuenta; tampoco uno que no es el propio y administra alguien de afuera.
     */
    public static function toInvite(string $accountId, string $userId): ?Workspace
    {
        $mine = Workspace::query()->where('account_id', $accountId)->whereNull('closed_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('workspace_user')->whereColumn('workspace_user.workspace_id', 'workspaces.id')->where('workspace_user.user_id', $userId))
            ->orderBy('created_at')->orderBy('id')->get();
        if ($mine->isEmpty()) {
            return null;
        }
        $first = self::first($accountId)?->id;
        $outsiders = self::outsiders($accountId, array_values($mine->map(fn (Workspace $w) => (string) $w->id)->all()));

        return $mine->first(fn (Workspace $w): bool => array_intersect($w->id === $first ? [WorkspaceRole::Owner->value] : [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value], $outsiders[$w->id] ?? []) === []);
    }

    private static function first(string $accountId): ?Workspace
    {
        return Workspace::query()->where('account_id', $accountId)->whereNull('closed_at')->orderBy('created_at')->orderBy('id')->first();
    }

    /**
     * Los perfiles de quienes son del equipo de cada negocio y no de la agencia.
     *
     * @param  list<string>  $workspaceIds
     * @return array<string, list<string>>
     */
    private static function outsiders(string $accountId, array $workspaceIds): array
    {
        $out = [];
        foreach (DB::table('workspace_user')->whereIn('workspace_id', $workspaceIds)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('account_user')->whereColumn('account_user.user_id', 'workspace_user.user_id')->where('account_user.account_id', $accountId))
            ->get(['workspace_id', 'role']) as $row) {
            $out[(string) $row->workspace_id][] = (string) $row->role;
        }

        return $out;
    }
}
