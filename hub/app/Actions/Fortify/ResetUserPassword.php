<?php

namespace App\Actions\Fortify;

use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * Validate and reset the user's forgotten password. El enlace llegó al correo de la cuenta: si ese correo nunca se
     * había probado (alguien creó la cuenta con un enlace de invitación copiado, sin abrir el correo), quien abre el enlace
     * se queda con la cuenta entera y la verificación en dos pasos que haya puesto quien la creó se quita (0.67.0, A1).
     * Cerrar las demás sesiones y desconectar las aplicaciones lo hace `AccountSecurity::passwordChanged`.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules([$user->email, $user->name]),
        ])->validate();

        $fill = ['password' => Hash::make($input['password'])];
        $unverified = $user->getAttribute('email_verified_at') === null;
        $hadTwoFactor = $user->hasTwoFactorEnabled();
        if ($unverified) {
            $fill += ['email_verified_at' => now(), 'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null];
        }
        $user->forceFill($fill)->save();

        if ($unverified && $hadTwoFactor) {
            $this->audit->handle('user.two_factor_reset_by_email', $user, [], null, null, $user->id);
        }
    }
}
