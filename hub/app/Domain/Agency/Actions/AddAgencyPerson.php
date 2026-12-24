<?php

declare(strict_types=1);

namespace App\Domain\Agency\Actions;

use App\Domain\Agency\Support\AgencyHome;
use App\Domain\Workspaces\Actions\ChangeAgencyTeam;
use App\Domain\Workspaces\Actions\InviteMember;
use App\Domain\Workspaces\Data\IssuedInvitation;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Agregar a alguien» de Agencia → Equipo (0.87.0, modulos.md M22): que esa persona entre a los negocios de todos los clientes.
 *
 * - Si su correo ya es del equipo de algún negocio de la agencia, el acceso queda de una vez. Cuando solo es del equipo de un **cliente**, antes
 *   se pide confirmar diciendo de cuál: es la diferencia entre sumar a alguien de la agencia y abrirle a un cliente los negocios de los demás.
 * - Si no, sale una invitación al negocio propio de quien invita (`AgencyHome::toInvite`) por la misma puerta de «Equipo» (`InviteMember`: los
 *   topes del plan y por día), y al aceptarla entra también a los clientes. Nunca al equipo de un cliente.
 *
 * No dice si un correo de afuera tiene cuenta: para la agencia es lo mismo.
 */
final class AddAgencyPerson
{
    public function __construct(
        private readonly ChangeAgencyTeam $team,
        private readonly InviteMember $invite,
        private readonly CurrentWorkspace $current,
    ) {}

    /**
     * @return array{status: 'added', name: string}|array{status: 'confirm', name: string, teams: list<string>}|array{status: 'invited', issued: IssuedInvitation, business: string}
     */
    public function handle(Account $account, User $by, string $email, AccountRole $role, bool $confirmed): array
    {
        $email = mb_strtolower(trim($email));
        $person = User::query()->where('email', $email)->first();
        if ($person !== null) {
            $teams = $this->teams($account->id, $person->id);
            $access = $account->users()->whereKey($person->id)->exists();
            if ($access || $teams !== []) {
                if (! $access && ! $confirmed && ! isset($teams[(string) AgencyHome::own($account->id)?->id])) {
                    return ['status' => 'confirm', 'name' => $person->name, 'teams' => array_values($teams)];
                }
                $this->team->give($account, $person, $role, $by); // si ya entra, dice que ya entra

                return ['status' => 'added', 'name' => $person->name];
            }
        }
        $home = AgencyHome::toInvite($account->id, $by->id)
            ?? throw ValidationException::withMessages(['email' => __('Esa persona todavía no es del equipo de ningún negocio de la agencia. Invítala primero en Equipo de tu negocio y, cuando acepte, agrégala aquí.')]);
        $mine = WorkspaceRole::from((string) $home->users()->whereKey($by->id)->firstOrFail()->pivot?->getAttribute('role'));
        // En el negocio propio queda con el mismo alcance que le da la agencia; dueño, solo si lo invita un dueño de ese negocio.
        $issued = $this->current->run($home, fn (): IssuedInvitation => $this->invite->handle($home, $by, $email,
            $role === AccountRole::AgencyOwner && $mine === WorkspaceRole::Owner ? WorkspaceRole::Owner : WorkspaceRole::Admin, $mine, $role));

        return ['status' => 'invited', 'issued' => $issued, 'business' => $home->name];
    }

    /** @return array<string, string> los negocios abiertos de la agencia donde es del equipo, por ID */
    private function teams(string $accountId, string $userId): array
    {
        return DB::table('workspace_user')->join('workspaces', 'workspaces.id', '=', 'workspace_user.workspace_id')->where('workspaces.account_id', $accountId)
            ->whereNull('workspaces.closed_at')->where('workspace_user.user_id', $userId)->orderBy('workspaces.name')
            ->pluck('workspaces.name', 'workspaces.id')->map(fn ($name) => (string) $name)->all();
    }
}
