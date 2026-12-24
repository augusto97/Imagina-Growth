<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Workspaces\Actions\ChangeMemberRole;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Salir de un negocio por cuenta propia (0.81.0, modulos.md M01), desde Mi cuenta: cualquier rol, no solo quien puede
 * quitar personas. Va fuera del grupo `w/{workspace}` para que también pueda salir quien no ha activado la verificación en
 * dos pasos que ese negocio le pide. Todo lo demás es lo mismo que cuando lo quita otra persona (`ChangeMemberRole`).
 */
final class LeaveWorkspaceController
{
    /** DELETE /api/me/workspaces/{workspace} */
    public function __invoke(Request $request, string $workspace, ChangeMemberRole $change): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $ws = Workspace::findByPublicId($workspace);
        $role = $ws === null ? null : $user->workspaces()->whereKey($ws->id)->first()?->pivot?->getAttribute('role');
        if ($ws === null || ! is_string($role)) {
            return response()->json(['error' => 'not_found', 'message' => __('No eres del equipo de ese negocio.')], 404);
        }
        // Por la agencia seguiría entrando: «saliste» no sería cierto. Ese acceso se quita en Agencia → Equipo (0.87.0).
        $agency = $user->accounts()->whereKey($ws->account_id)->first();
        if ($agency !== null) {
            return response()->json(['error' => 'via_agency', 'message' => self::viaAgency($user, $agency)], 422);
        }

        return DB::transaction(function () use ($ws, $user, $role, $change): JsonResponse {
            // Dos dueños que salen a la vez: el segundo espera aquí y ya se ve como el único.
            Workspace::query()->whereKey($ws->id)->lockForUpdate()->first();
            if ($role === WorkspaceRole::Owner->value && $ws->users()->wherePivot('role', WorkspaceRole::Owner->value)->count() <= 1) {
                return response()->json(['error' => 'last_owner', 'message' => __('Eres la única persona dueña de :name. Antes de salir, haz dueña a otra persona en Equipo.', ['name' => $ws->name])], 422);
            }
            $change->handle($ws, $user, null, WorkspaceRole::from($role));

            return response()->json(['ok' => true]);
        });
    }

    private static function viaAgency(User $user, Account $agency): string
    {
        if ($agency->type !== AccountType::Agency) {
            return __('Entras a este negocio por la cuenta a la que pertenece. Para dejar de verlo, pídele a quien administra Imagina Growth que te quite de esa cuenta.');
        }
        if (AgencyAccess::isOwner($user, $agency->id)) {
            return __('Tu perfil es «Dueño de la agencia»: aunque salgas de este equipo, seguirías entrando a este negocio y a los de todos tus clientes. Para dejar de verlos, quítate el acceso en Agencia → Equipo.');
        }
        $owners = Arr::join(AgencyAccess::ownerNames($agency->id), ', ', ' '.__('o').' ');

        return $owners === ''
            ? __('Entras a este negocio por la agencia que lo administra (:agency), que ahora no tiene quien la maneje. Para dejar de verlo, pídele a quien administra Imagina Growth que te quite el acceso.', ['agency' => $agency->name])
            : __('Entras a este negocio por la agencia que lo administra (:agency). Para dejar de verlo, pídele a :owners que te quite el acceso en Agencia → Equipo.', ['agency' => $agency->name, 'owners' => $owners]);
    }
}
