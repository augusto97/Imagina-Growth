<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Workspaces\Data\IssuedInvitation;
use App\Domain\Workspaces\Mail\InvitationMail;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamSeats;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * «Reenviar» y «Copiar enlace» de una invitación de Equipo (A9). El enlace viejo deja de servir: en la base solo está el
 * hash del token, así que la única forma de mostrar un enlace es emitir uno nuevo. Vuelve a dar los días de
 * `InviteMember::DAYS` (también a una vencida, si cabe en el plan), manda el correo solo con `$sendEmail` y queda en la
 * auditoría (`member.invitation_resent` o `member.invitation_link_created`; `RecordAuditLog` enmascara el correo). Hasta `LIMIT`
 * veces por invitación en `DECAY_SECONDS`.
 */
final class ResendInvitation
{
    public const LIMIT = 5;

    public const DECAY_SECONDS = 86400;

    public function __construct(private readonly RecordAuditLog $audit, private readonly TeamSeats $seats) {}

    public function handle(Workspace $workspace, Invitation $invitation, User $by, bool $sendEmail): IssuedInvitation
    {
        if ($invitation->workspace_id !== $workspace->id || $invitation->accepted_at !== null) {
            abort(404);
        }
        PlatformSupport::denyNewAccess($by, $workspace);
        if (! $invitation->expires_at->isFuture() && ! $this->seats->hasRoom($workspace, $invitation->email)) {
            throw ValidationException::withMessages(['invitation' => __('Esta invitación venció y tu plan ya no tiene lugar para otra persona. Quita a alguien o cancela otra invitación.')]);
        }
        $key = RedisKey::for($workspace->id, 'invitation-resend:'.$invitation->id);
        if (RateLimiter::tooManyAttempts($key, self::LIMIT)) {
            throw ValidationException::withMessages(['invitation' => __('Ya generaste muchos enlaces para esta invitación hoy. Inténtalo mañana o usa el último que copiaste.')]);
        }
        RateLimiter::hit($key, self::DECAY_SECONDS);

        $token = Str::random(48);
        DB::transaction(function () use ($invitation, $token): void {
            $invitation->forceFill([
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addDays(InviteMember::DAYS),
            ])->save();
        });

        if ($sendEmail) {
            Mail::to($invitation->email)->send(new InvitationMail($workspace, $by, $token, $invitation->role, $invitation->account_role !== null));
        }
        $this->audit->handle(
            $sendEmail ? 'member.invitation_resent' : 'member.invitation_link_created',
            $invitation,
            ['email' => $invitation->email, 'role' => $invitation->role->value],
            $workspace->id,
            $workspace->account_id,
            $by->id,
        );

        return new IssuedInvitation($invitation->refresh(), IssuedInvitation::urlFor($token));
    }
}
