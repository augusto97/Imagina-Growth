<?php

declare(strict_types=1);

namespace App\Domain\Agency\Http;

use App\Domain\Agency\Actions\AddAgencyPerson;
use App\Domain\Agency\Actions\RemoveAgencyPerson;
use App\Domain\Agency\Http\Concerns\ResolvesAgency;
use App\Domain\Agency\Queries\AgencyTeam;
use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Workspaces\Actions\ChangeAgencyTeam;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Actions\ResendInvitation;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Agencia → Equipo (M22, 0.87.0): «Quién entra a los negocios de todos tus clientes». El equipo de la agencia lo ve; darlo, cambiarlo y
 * quitarlo es del dueño de la agencia (`ChangeAgencyTeam`, que lo vuelve a mirar con la cuenta bloqueada).
 */
final class AgencyTeamController
{
    use ResolvesAgency;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET agency/team */
    public function index(Request $request, AgencyTeam $team): JsonResponse
    {
        $user = $this->agencyUser($request);

        return response()->json(['accounts' => $team->handle($user, $this->agencyAccountIds($user))]);
    }

    /**
     * POST agency/team {account_id, email, role, confirm?}: `status` dice qué pasó: `added` (ya era del equipo de un negocio de la agencia y
     * quedó de una vez), `invited` (con `invite_url`) o `confirm` (solo es del equipo de un cliente: no se hizo nada; se repite con `confirm`).
     */
    public function store(Request $request, AddAgencyPerson $add): JsonResponse
    {
        $user = $this->agencyUser($request);
        $data = $request->validate([
            'account_id' => ['required', 'string'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(['owner', 'member'])],
            'confirm' => ['sometimes', 'boolean'],
        ]);
        $account = $this->account($user, (string) $data['account_id']);
        PlatformSupport::denyNewAccess($user, $this->current->get());
        $result = $add->handle($account, $user, (string) $data['email'], AccountRole::fromShort((string) $data['role']), (bool) ($data['confirm'] ?? false));
        if ($result['status'] === 'invited') {
            return response()->json([
                'status' => 'invited',
                'business' => $result['business'],
                'invitation' => AgencyTeam::invitation($result['issued']->invitation, $result['business']),
                'invite_url' => $result['issued']->url,
            ], 201);
        }

        return response()->json($result, $result['status'] === 'added' ? 201 : 200);
    }

    /** PATCH agency/team/{member} {account_id, role} */
    public function update(Request $request, string $member, ChangeAgencyTeam $team): JsonResponse
    {
        $user = $this->agencyUser($request);
        $data = $request->validate(['account_id' => ['required', 'string'], 'role' => ['required', Rule::in(['owner', 'member'])]]);
        $account = $this->account($user, (string) $data['account_id']);
        PlatformSupport::denyNewAccess($user, $this->current->get());
        $team->change($account, $this->person($account, $member), AccountRole::fromShort((string) $data['role']), $user);

        return response()->json(['ok' => true]);
    }

    /** POST agency/team/{member}/keep {account_id}: lo quitaron de un equipo y el dueño de la agencia decide que siga entrando a los clientes. */
    public function keep(Request $request, string $member, ChangeAgencyTeam $team): JsonResponse
    {
        $user = $this->agencyUser($request);
        $data = $request->validate(['account_id' => ['required', 'string']]);
        $account = $this->account($user, (string) $data['account_id']);
        PlatformSupport::denyNewAccess($user, $this->current->get());
        $team->keep($account, $this->person($account, $member), $user);

        return response()->json(['ok' => true]);
    }

    /**
     * DELETE agency/team/{member} {account_id, teams?}: deja de entrar a los clientes; con `teams`, sale también de los equipos donde está, menos
     * de donde es la única persona dueña. Responde de dónde salió y dónde sigue.
     */
    public function destroy(Request $request, string $member, RemoveAgencyPerson $remove): JsonResponse
    {
        $user = $this->agencyUser($request);
        $data = $request->validate(['account_id' => ['required', 'string'], 'teams' => ['sometimes', 'boolean']]);
        $account = $this->account($user, (string) $data['account_id']);

        return response()->json(['ok' => true] + $remove->handle($account, $this->person($account, $member), $user, (bool) ($data['teams'] ?? false)));
    }

    /** POST agency/team/invitations/{invitation}/resend {send_email?}: como en «Equipo»; «Copiar enlace» lo llama sin correo. */
    public function resend(Request $request, string $invitation, ResendInvitation $resend): JsonResponse
    {
        $user = $this->agencyUser($request);
        $data = $request->validate(['send_email' => ['sometimes', 'boolean']]);
        [$model, $workspace] = $this->invitation($user, $invitation);
        PlatformSupport::denyNewAccess($user, $this->current->get());
        $issued = $this->current->run($workspace, fn () => $resend->handle($workspace, $model, $user, (bool) ($data['send_email'] ?? true)));

        return response()->json(AgencyTeam::invitation($issued->invitation, $workspace->name) + ['invite_url' => $issued->url]);
    }

    /** DELETE agency/team/invitations/{invitation} */
    public function revoke(Request $request, string $invitation, RecordAuditLog $audit): JsonResponse
    {
        $user = $this->agencyUser($request);
        [$model, $workspace] = $this->invitation($user, $invitation);
        $model->delete();
        $audit->handle('member.invitation_revoked', $model, ['email' => $model->email, 'role' => $model->role->value, 'account_role' => $model->account_role], $workspace->id, $workspace->account_id, $user->id);

        return response()->json(['ok' => true]);
    }

    private function account(User $user, string $publicId): Account
    {
        return Account::query()->findOrFail($this->ownedAccountId($user, $publicId));
    }

    private function person(Account $account, string $publicId): User
    {
        $person = User::findByPublicId($publicId);
        abort_if($person === null || ! $account->users()->whereKey($person->id)->exists(), 404);

        return $person;
    }

    /**
     * Una invitación pendiente que trae el acceso a los clientes, de una agencia donde quien la toca es dueño.
     *
     * @return array{0: Invitation, 1: Workspace}
     */
    private function invitation(User $user, string $publicId): array
    {
        $model = Invitation::withoutWorkspaceScope()->whereKey(PrefixedId::decode(Invitation::ID_PREFIX, $publicId) ?? '')->whereNotNull('account_role')->whereNull('accepted_at')->first();
        $workspace = $model !== null ? Workspace::query()->whereIn('account_id', $this->agencyAccountIds($user))->find($model->workspace_id) : null;
        if ($model === null || $workspace === null) {
            abort(404);
        }
        abort_unless(AgencyAccess::isOwner($user, (string) $workspace->account_id), 403, __('Solo el dueño de la agencia puede cambiar esto.'));

        return [$model, $workspace];
    }
}
