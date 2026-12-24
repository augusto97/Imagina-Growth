<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Agency\Alerts\AgencyPeople;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Workspaces\Actions\ChangeAgencyTeam;
use App\Domain\Workspaces\Actions\ChangeMemberRole;
use App\Domain\Workspaces\Actions\InviteMember;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Actions\ResendInvitation;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamSeats;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class MemberController
{
    /** Cuántos días se sigue mostrando una invitación vencida en «Equipo». */
    public const EXPIRED_DAYS = 30;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * GET /api/w/{workspace}/members (con `seats`: personas e invitaciones pendientes frente al límite del plan).
     * Desde la 0.61.0 cada persona trae `online` (atendiendo la bandeja ahora, `InboxPresence`) y `teams` (los nombres
     * de sus equipos de la bandeja, `InboxTeam`), para la pantalla de Equipo; desde la 0.88.0, también su estado (`status` y
     * `back_at`, `TeamStatus`).
     *
     * Desde la 0.87.0, para quien administra el equipo, `agency` en cada persona (y en cada invitación) dice si entra además a los negocios
     * de todos los clientes de la agencia, y con qué perfil (`owner` | `member`); y el `agency` de la respuesta, cómo se llama la agencia, a
     * quién pedirle que lo quite y si quien mira lo puede quitar. Solo a quien lo puede quitar se le dice en qué otros equipos de la agencia
     * está cada quien (`also_in`): ahí va a seguir entrando; y cuántas personas salieron de un equipo y todavía entran (`review`).
     */
    public function index(Request $request, TeamSeats $seats, InboxPresence $presence): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');
        $ws = $this->current->get();
        $canManage = Gate::allows('ws.manageMembers');
        /** @var User $viewer */
        $viewer = $request->user();
        $agency = $canManage ? self::agency($ws, $viewer) : null;
        // El *global scope* de InboxTeam ya filtra por el espacio de trabajo actual; el where lo deja explícito.
        $teams = InboxTeam::query()->where('workspace_id', $ws->id)->orderBy('name')->get(['name', 'member_ids']);

        $users = $ws->users()->orderBy('name')->get();
        $people = $presence->people($ws->id, array_values($users->map(fn (User $u): string => $u->id)->all()));

        $members = $users->map(fn (User $u) => [
            'id' => $u->publicId(),
            'name' => $u->name,
            'email' => $canManage ? $u->email : Pii::maskEmail($u->email),
            'role' => $u->pivot?->getAttribute('role'),
            'two_factor_enabled' => $u->hasTwoFactorEnabled(),
            'last_login_at' => $u->getAttribute('last_login_at')?->toIso8601String(),
            ...$people[$u->id],
            'teams' => $teams->filter(fn (InboxTeam $team) => in_array($u->id, $team->members(), true))->pluck('name')->values()->all(),
            'agency' => $agency['roles'][$u->id] ?? null,
            'also_in' => $agency['also_in'][$u->id] ?? [],
        ]);
        // Las vencidas de los últimos `EXPIRED_DAYS` días también salen (A9): «Reenviar» les da otro enlace.
        $invitations = $canManage
            ? Invitation::query()->whereNull('accepted_at')->where('expires_at', '>', now()->subDays(self::EXPIRED_DAYS))
                ->orderByDesc('created_at')->get()->map(fn (Invitation $i) => $this->invitation($i))
            : collect();

        return response()->json([
            'members' => $members, 'invitations' => $invitations, 'seats' => $seats->summary($ws),
            'agency' => $agency === null ? null : [
                'name' => $agency['name'], 'owners' => $agency['owners'], 'can_remove' => $agency['can_remove'],
                'review' => $agency['can_remove'] ? count(AgencyPeople::gone($ws->account_id)) : 0,
            ],
        ]);
    }

    /**
     * Quién entra a todos los clientes de la agencia de este negocio; null si no es de una agencia.
     *
     * @return array{name: string, owners: list<string>, can_remove: bool, roles: array<string, 'owner'|'member'>, also_in: array<string, list<string>>}|null
     */
    private static function agency(Workspace $ws, User $viewer): ?array
    {
        $name = DB::table('accounts')->where('id', $ws->account_id)->where('type', AccountType::Agency->value)->value('name');
        if (! is_string($name)) {
            return null;
        }
        $roles = [];
        $owners = [];
        foreach (DB::table('account_user')->join('users', 'users.id', '=', 'account_user.user_id')->where('account_user.account_id', $ws->account_id)
            ->orderBy('users.name')->orderBy('users.id')->get(['users.id', 'users.name', 'account_user.role']) as $row) {
            $owner = $row->role === AccountRole::AgencyOwner->value;
            $roles[(string) $row->id] = $owner ? 'owner' : 'member';
            if ($owner) {
                $owners[] = (string) $row->name;
            }
        }

        $canRemove = ($roles[(string) $viewer->id] ?? null) === 'owner';
        $alsoIn = [];
        foreach ($canRemove ? DB::table('workspace_user')->join('workspaces', 'workspaces.id', '=', 'workspace_user.workspace_id')->where('workspaces.account_id', $ws->account_id)
            ->whereNull('workspaces.closed_at')->where('workspaces.id', '!=', $ws->id)->whereIn('workspace_user.user_id', array_map('strval', array_keys($roles)))
            ->orderBy('workspaces.name')->get(['workspace_user.user_id', 'workspaces.name']) : [] as $row) {
            $alsoIn[(string) $row->user_id][] = (string) $row->name;
        }

        return ['name' => $name, 'owners' => $owners, 'can_remove' => $canRemove, 'roles' => $roles, 'also_in' => $alsoIn];
    }

    /** POST /api/w/{workspace}/invitations */
    public function invite(Request $request, InviteMember $invite): JsonResponse
    {
        Gate::authorize('ws.manageMembers');
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::enum(WorkspaceRole::class)],
        ]);
        /** @var User $user */
        $user = $request->user();
        $issued = $invite->handle($this->current->get(), $user, $data['email'], WorkspaceRole::from($data['role']), $this->current->role());

        return response()->json($this->invitation($issued->invitation) + ['invite_url' => $issued->url], 201);
    }

    /**
     * POST /api/w/{workspace}/invitations/{invitation}/resend {send_email}: un enlace nuevo (el anterior deja de
     * servir) con otros `InviteMember::DAYS` días; con `send_email` también sale el correo. «Copiar enlace» lo llama
     * sin correo.
     */
    public function resendInvitation(Request $request, string $invitation, ResendInvitation $resend): JsonResponse
    {
        Gate::authorize('ws.manageMembers');
        $data = $request->validate(['send_email' => ['sometimes', 'boolean']]);
        $model = Invitation::findByPublicId($invitation) ?? abort(404);
        /** @var User $user */
        $user = $request->user();
        $issued = $resend->handle($this->current->get(), $model, $user, (bool) ($data['send_email'] ?? true));

        return response()->json($this->invitation($issued->invitation) + ['invite_url' => $issued->url]);
    }

    /** DELETE /api/w/{workspace}/invitations/{invitation} */
    public function revokeInvitation(Request $request, string $invitation, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMembers');
        $model = Invitation::findByPublicId($invitation);
        if ($model !== null && $model->accepted_at === null) {
            $ws = $this->current->get();
            /** @var User $user */
            $user = $request->user();
            $model->delete();
            $audit->handle('member.invitation_revoked', $model, ['email' => $model->email, 'role' => $model->role->value], $ws->id, $ws->account_id, $user->id);
        }

        return response()->json(['ok' => true]);
    }

    /** @return array{id: string, email: string, role: string, agency: 'owner'|'member'|null, expires_at: string, expired: bool} */
    private function invitation(Invitation $i): array
    {
        return [
            'id' => $i->publicId(),
            'email' => $i->email,
            'role' => $i->role->value,
            'agency' => AccountRole::tryFrom((string) $i->account_role)?->short(),
            'expires_at' => $i->expires_at->toIso8601String(),
            'expired' => ! $i->expires_at->isFuture(),
        ];
    }

    /** PATCH /api/w/{workspace}/members/{member} */
    public function update(Request $request, string $member, ChangeMemberRole $change): JsonResponse
    {
        Gate::authorize('ws.manageMembers');
        $data = $request->validate(['role' => ['required', Rule::enum(WorkspaceRole::class)]]);
        $user = User::findByPublicId($member) ?? abort(404);
        /** @var User $actor */
        $actor = $request->user();
        // 0.67.0 (D6): desde el soporte de la plataforma no se cambian roles (un acceso que dura más que la entrada).
        $ws = $this->current->get();
        PlatformSupport::denyNewAccess($actor, $ws);
        DB::transaction(function () use ($ws, $user, $data, $change): void {
            // Dos dueños que se bajan el rol a la vez: el segundo espera aquí y ya cuenta con lo que hizo el primero (0.87.0).
            Workspace::query()->whereKey($ws->id)->lockForUpdate()->first();
            $change->handle($ws, $user, WorkspaceRole::from((string) $data['role']), $this->current->role());
        });

        return response()->json(['ok' => true]);
    }

    /**
     * DELETE /api/w/{workspace}/members/{member} {agency?}: sale del equipo de este negocio. Si además entra a todos los clientes por la agencia
     * (0.87.0), eso es aparte: con `agency: true` el dueño de la agencia le quita también ese acceso; con `agency: false` decide que lo conserve;
     * sin el campo (o si quien quita no es dueño de la agencia) no se toca. `agency` en la respuesta es lo que le queda.
     */
    public function destroy(Request $request, string $member, ChangeMemberRole $change, ChangeAgencyTeam $agency): JsonResponse
    {
        Gate::authorize('ws.manageMembers');
        $data = $request->validate(['agency' => ['sometimes', 'boolean']]);
        $user = User::findByPublicId($member) ?? abort(404);
        /** @var User $actor */
        $actor = $request->user();
        $ws = $this->current->get();
        $account = Account::query()->findOrFail($ws->account_id);
        $also = array_key_exists('agency', $data) ? (bool) $data['agency'] : null;

        $left = DB::transaction(function () use ($ws, $account, $user, $actor, $also, $change, $agency): ?AccountRole {
            // La cuenta y después el negocio, siempre en ese orden. Dos dueños que se quitan a la vez: el segundo espera aquí.
            $roles = $agency->lock($account->id) ?? [];
            Workspace::query()->whereKey($ws->id)->lockForUpdate()->first();
            $change->handle($ws, $user, null, $this->current->role());
            $access = AccountRole::tryFrom($roles[$user->id] ?? '');
            if ($access !== null && $also === true) {
                $agency->remove($account, $user, $actor);

                return null;
            }
            if ($access !== null && $also === false && ($roles[$actor->id] ?? null) === AccountRole::AgencyOwner->value) {
                $agency->keep($account, $user, $actor);
            }

            return $access;
        });

        return response()->json(['ok' => true, 'agency' => $left?->short()]);
    }
}
