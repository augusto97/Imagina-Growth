<?php

namespace App\Actions\Fortify;

use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use App\Domain\Workspaces\Support\AccountSecurity;
use App\Rules\VisibleEmail;
use App\Support\Pii\Pii;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Validate and update the given user's profile information. Cambiar el correo pide la contraseña actual (S11):
     * el correo es con lo que se recupera la cuenta, así que una sesión robada no debe poder cambiarlo.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        // El correo se guarda en minúsculas y sin espacios, como al registrarse y en las invitaciones (0.42.0): así la
        // revisión de que no esté en uso compara igual sin importar mayúsculas.
        if (isset($input['email']) && is_string($input['email'])) {
            $input['email'] = mb_strtolower(trim($input['email']));
        }
        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                new VisibleEmail,
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'current_password' => ['nullable', 'string', 'max:255'],
        ])->validateWithBag('updateProfileInformation');

        $emailChanged = $input['email'] !== mb_strtolower((string) $user->email);
        if ($emailChanged && ! Hash::check((string) ($input['current_password'] ?? ''), (string) $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => __('Para cambiar el correo escribe tu contraseña actual.'),
            ])->errorBag('updateProfileInformation');
        }
        $previous = (string) $user->email;

        if ($emailChanged && $user instanceof MustVerifyEmail) {
            $this->updateVerifiedUser($user, $input);
        } else {
            $user->forceFill([
                'name' => $input['name'],
                'email' => $input['email'],
            ])->save();
        }

        if ($emailChanged) {
            app(RecordAuditLog::class)->handle('user.email_changed', $user, ['from' => Pii::maskEmail($previous), 'to' => Pii::maskEmail((string) $input['email'])], null, null, $user->id);
            // A11: el aviso va al correo **anterior**: si fue alguien con una sesión robada, el dueño se entera.
            Notification::route('mail', $previous)->notify(new SecurityNotice('email_changed', [
                'email' => Pii::maskEmail((string) $input['email']),
            ] + app(AccountSecurity::class)->where(request())));
        }
    }

    /**
     * Update the given verified user's profile information.
     *
     * @param  array<string, string>  $input
     */
    protected function updateVerifiedUser(User $user, array $input): void
    {
        $user->forceFill([
            'name' => $input['name'],
            'email' => $input['email'],
            'email_verified_at' => null,
        ])->save();

        $user->sendEmailVerificationNotification();
    }
}
