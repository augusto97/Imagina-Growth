<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Workspaces\Data\IssuedInvitation;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Mail\InvitationMail;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamSeats;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Invita a alguien al equipo desde «Equipo» (respeta el límite de personas del plan, `TeamSeats`) y devuelve el enlace
 * en claro (A9): quien invita lo puede copiar y mandar por WhatsApp si el correo no llega. En la base solo queda el
 * hash del token. Con `$accountRole` (0.87.0, Agencia → Equipo), al aceptar entra además a los negocios de todos los clientes de la
 * agencia; quien llama ya revisó que invita el dueño de la agencia. Corre con el espacio de trabajo activo.
 */
final class InviteMember
{
    public const DAYS = 7;

    public function __construct(private RecordAuditLog $audit, private TeamSeats $seats) {}

    public function handle(Workspace $workspace, User $inviter, string $email, WorkspaceRole $role, ?WorkspaceRole $inviterRole, ?AccountRole $accountRole = null): IssuedInvitation
    {
        PlatformSupport::denyNewAccess($inviter, $workspace);
        // 0.67.0 (A16): un tope por día y por negocio, aunque se cancelen y se vuelvan a crear (cada una es un correo).
        $perDay = (int) config('igr.invitations_per_day', 50);
        $today = DB::table('audit_logs')->where('workspace_id', $workspace->id)->where('action', 'member.invited')
            ->where('created_at', '>=', now()->subDay())->count();
        if ($perDay > 0 && $today >= $perDay) {
            throw ValidationException::withMessages(['email' => __('Este negocio ya envió :n invitaciones en las últimas 24 horas. Espera hasta mañana para invitar a más personas.', ['n' => $perDay])]);
        }
        if ($role === WorkspaceRole::Owner && $inviterRole !== WorkspaceRole::Owner) {
            throw ValidationException::withMessages(['role' => __('Solo un dueño puede invitar a otro dueño.')]);
        }
        $email = mb_strtolower(trim($email));
        if ($workspace->users()->where('users.email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => __('Esa persona ya es miembro del espacio de trabajo.')]);
        }

        if (! $this->seats->hasRoom($workspace, $email)) {
            $limit = (int) $this->seats->limit($workspace);
            throw ValidationException::withMessages(['email' => trans_choice(
                '{0,1} Tu plan permite :n persona en el equipo y ese lugar ya está ocupado (cuentan las invitaciones pendientes).|[2,*] Tu plan permite :n personas en el equipo y ya están todas (cuentan las invitaciones pendientes).',
                $limit,
                ['n' => $limit],
            ).' '.($inviterRole === WorkspaceRole::Owner
                ? __('Para sumar a alguien, quita a una persona o cancela una invitación, o pide un plan con más personas en Configuración → Plan.')
                : __('Para sumar a alguien, quita a una persona o cancela una invitación, o pídele al dueño del negocio un plan con más personas.'))]);
        }

        Invitation::query()->where('email', $email)->whereNull('accepted_at')->delete();

        $token = Str::random(48);
        $invitation = Invitation::query()->create([
            'workspace_id' => $workspace->id,
            'email' => $email,
            'role' => $role,
            'account_role' => $accountRole?->value,
            'token_hash' => hash('sha256', $token),
            'invited_by' => $inviter->id,
            'expires_at' => now()->addDays(self::DAYS),
        ]);

        Mail::to($email)->send(new InvitationMail($workspace, $inviter, $token, $role, $accountRole !== null));
        $this->audit->handle('member.invited', $invitation, ['email' => $email, 'role' => $role->value] + ($accountRole !== null ? ['account_role' => $accountRole->value] : []), $workspace->id, $workspace->account_id, $inviter->id);

        return new IssuedInvitation($invitation, IssuedInvitation::urlFor($token));
    }
}
