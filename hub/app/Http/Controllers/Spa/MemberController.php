<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Workspaces\Actions\ChangeMemberRole;
use App\Domain\Workspaces\Actions\InviteMember;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Actions\ResendInvitation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\TeamSeats;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
     */
    public function index(TeamSeats $seats, InboxPresence $presence): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');
        $ws = $this->current->get();
        $canManage = Gate::allows('ws.manageMembers');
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
        ]);
        // Las vencidas de los últimos `EXPIRED_DAYS` días también salen (A9): «Reenviar» les da otro enlace.
        $invitations = $canManage
            ? Invitation::query()->whereNull('accepted_at')->where('expires_at', '>', now()->subDays(self::EXPIRED_DAYS))
                ->orderByDesc('created_at')->get()->map(fn (Invitation $i) => $this->invitation($i))
            : collect();

        return response()->json(['members' => $members, 'invitations' => $invitations, 'seats' => $seats->summary($ws)]);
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

    /** @return array{id: string, email: string, role: string, expires_at: string, expired: bool} */
    private function invitation(Invitation $i): array
    {
        return [
            'id' => $i->publicId(),
            'email' => $i->email,
            'role' => $i->role->value,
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
        PlatformSupport::denyNewAccess($actor, $this->current->get());
        $change->handle($this->current->get(), $user, WorkspaceRole::from($data['role']), $this->current->role());

        return response()->json(['ok' => true]);
    }

    /** DELETE /api/w/{workspace}/members/{member} */
    public function destroy(string $member, ChangeMemberRole $change): JsonResponse
    {
        Gate::authorize('ws.manageMembers');
        $user = User::findByPublicId($member) ?? abort(404);
        $change->handle($this->current->get(), $user, null, $this->current->role());

        return response()->json(['ok' => true]);
    }
}
