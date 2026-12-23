<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Las personas del equipo que pueden quedar a cargo de un lead (0.84.0): las que tienen un rol que usa leads. Quien solo mira no lo
 * podría abrir, así que ni se ofrece ni se acepta.
 */
final class LeadTeam
{
    /** @return list<string> los ID internos */
    public static function ids(string $workspaceId): array
    {
        $roles = array_values(array_map(fn (WorkspaceRole $r) => $r->value, array_filter(WorkspaceRole::cases(), fn (WorkspaceRole $r) => $r->can('useLeads'))));

        return array_values(DB::table('workspace_user')->where('workspace_id', $workspaceId)->whereIn('role', $roles)->pluck('user_id')->map(fn ($id) => (string) $id)->all());
    }

    /** La persona elegida; si no es del equipo o su rol no usa leads, el error dice qué pasa. */
    public static function find(Workspace $workspace, string $publicId, string $field = 'owner_id'): User
    {
        $id = PrefixedId::decode(User::ID_PREFIX, $publicId);
        $user = $id !== null ? $workspace->users()->where('users.id', $id)->first() : null;
        if (! $user instanceof User) {
            throw ValidationException::withMessages([$field => __('Esa persona no es del equipo.')]);
        }
        if (! in_array($user->id, self::ids($workspace->id), true)) {
            throw ValidationException::withMessages([$field => __(':name solo puede ver, así que no podría abrir el lead. Cambia su rol en Equipo o elige a otra persona.', ['name' => $user->name])]);
        }

        return $user;
    }
}
