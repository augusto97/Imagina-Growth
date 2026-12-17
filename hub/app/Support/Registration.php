<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Workspaces\Models\Invitation;

/**
 * Quién puede crear una cuenta (docs/auditoria-2026-11.md S3; 0.67.0, auditoría de seguridad A1 y A18). Por defecto,
 * solo con una invitación: hay que traer el **token** de una invitación pendiente para ese mismo correo (antes bastaba
 * con que existiera una invitación para el correo, y cualquiera con una cuenta podía crear una para el correo que
 * quisiera). `IGR_OPEN_REGISTRATION=true` (Plataforma → Ajustes) abre el registro a todos. Una instalación nueva ya no
 * queda abierta: la primera persona la crea `igr:admin:create`, como pide el instalador.
 *
 * La prueba del buzón (`mailboxProof`) va solo en el enlace del correo de la invitación, no en el que se copia en
 * «Equipo»: quien se registra con ella queda con el correo verificado.
 */
final class Registration
{
    /** Largo del token de una invitación (`InviteMember`, `InviteToWorkspace`, `ResendInvitation`). */
    public const TOKEN_LENGTH = 48;

    public static function isOpen(): bool
    {
        return (bool) config('igr.registration_open');
    }

    /** La invitación pendiente de ese token, o null. */
    public static function invitation(mixed $token): ?Invitation
    {
        if (! is_string($token) || strlen($token) !== self::TOKEN_LENGTH) {
            return null;
        }
        $invitation = Invitation::withoutWorkspaceScope()->where('token_hash', hash('sha256', $token))->first();

        return $invitation !== null && $invitation->isPending() ? $invitation : null;
    }

    /** ¿Puede crear una cuenta con este correo? Con el registro cerrado, el token debe ser de una invitación para ese correo. */
    public static function allows(string $email, mixed $token = null): bool
    {
        if (self::isOpen()) {
            return true;
        }
        $invitation = self::invitation($token);

        return $invitation !== null && hash_equals($invitation->email, mb_strtolower(trim($email)));
    }

    public static function mailboxProof(string $token): string
    {
        return substr(hash_hmac('sha256', 'igr-invitation-mailbox|'.$token, (string) config('app.key')), 0, 32);
    }

    /** ¿El token y la prueba vienen del correo de una invitación pendiente para este correo? */
    public static function provesMailbox(string $email, mixed $token, mixed $proof): bool
    {
        if (! is_string($proof) || ! is_string($token)) {
            return false;
        }
        $invitation = self::invitation($token);

        return $invitation !== null && hash_equals($invitation->email, mb_strtolower(trim($email)))
            && hash_equals(self::mailboxProof($token), $proof);
    }
}
