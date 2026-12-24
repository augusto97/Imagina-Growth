<?php

declare(strict_types=1);

namespace App\Domain\Agency\Actions;

use App\Domain\Workspaces\Actions\ChangeAgencyTeam;
use App\Domain\Workspaces\Actions\ChangeMemberRole;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * «Quitar acceso» de Agencia → Equipo (0.87.0): deja de entrar a los negocios de todos los clientes y, si se pide, sale también de los equipos
 * donde está, menos de donde es la única persona dueña (ese negocio quedaría sin quien lo maneje). Todo o nada. Devuelve de dónde salió y
 * dónde sigue, para decirlo tal como quedó.
 */
final class RemoveAgencyPerson
{
    public function __construct(private readonly ChangeAgencyTeam $team, private readonly ChangeMemberRole $members) {}

    /** @return array{left: list<string>, stays: list<array{name: string, only_owner: bool}>} */
    public function handle(Account $account, User $person, User $by, bool $teams): array
    {
        return DB::transaction(function () use ($account, $person, $by, $teams): array {
            $this->team->lock($account->id); // la cuenta y después los negocios, como en todas partes
            $left = [];
            $stays = [];
            foreach (Workspace::query()->where('account_id', $account->id)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('workspace_user')->whereColumn('workspace_user.workspace_id', 'workspaces.id')->where('workspace_user.user_id', $person->id))
                ->orderBy('id')->lockForUpdate()->get() as $workspace) {
                $owners = $workspace->users()->wherePivot('role', WorkspaceRole::Owner->value)->pluck('users.id')->map(fn ($id) => (string) $id)->all();
                $only = $owners === [(string) $person->id];
                if ($teams && ! $only) {
                    $this->members->handle($workspace, $person, null, WorkspaceRole::Owner);
                }
                if ($workspace->closed_at !== null) {
                    continue; // un negocio cerrado no se nombra: ya nadie entra ahí
                }
                if ($teams && ! $only) {
                    $left[] = $workspace->name;
                } else {
                    $stays[] = ['name' => $workspace->name, 'only_owner' => $only];
                }
            }
            $this->team->remove($account, $person, $by);

            return ['left' => $left, 'stays' => $stays];
        });
    }
}
