<?php

namespace App\Actions\Fortify;

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\EmailChange;
use App\Rules\VisibleEmail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    public function __construct(private readonly EmailChange $emails) {}

    /**
     * Validate and update the given user's profile information. Cambiar el correo pide la contraseña actual (S11): el
     * correo es con lo que se recupera la cuenta, así que una sesión robada no debe poder cambiarlo. Desde la 0.81.0 el
     * correo nuevo no reemplaza al de siempre hasta que se confirma con el enlace que le llega (`EmailChange`).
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
            'email' => ['required', 'string', 'email', 'max:255', new VisibleEmail],
            'current_password' => ['nullable', 'string', 'max:255'],
        ])->validateWithBag('updateProfileInformation');

        $emailChanged = $input['email'] !== mb_strtolower((string) $user->email);
        if ($emailChanged && ! Hash::check((string) ($input['current_password'] ?? ''), (string) $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => __('Para cambiar el correo escribe tu contraseña actual.'),
            ])->errorBag('updateProfileInformation');
        }
        if ($emailChanged) {
            $this->emails->request($user, $input['email'], request());
        }
        $user->forceFill(['name' => trim($input['name'])])->save();
    }
}
