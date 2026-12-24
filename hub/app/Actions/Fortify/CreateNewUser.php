<?php

namespace App\Actions\Fortify;

use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Workspaces\Models\User;
use App\Rules\VisibleEmail;
use App\Support\Registration;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    /**
     * Validate and create a newly registered user. Con el registro cerrado (0.67.0, A1 y A6), lo primero es el token de la
     * invitación (`invitation_token`) para ese mismo correo, con un solo error para todo: la respuesta no dice si el correo
     * ya tiene cuenta ni si tiene una invitación. Con la prueba del buzón del correo (`invitation_proof`), la cuenta nace con
     * el correo verificado.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input): User
    {
        // En minúsculas antes de validar (0.42.0): la revisión de que el correo no esté en uso compara igual sin importar
        // mayúsculas.
        if (isset($input['email']) && is_string($input['email'])) {
            $input['email'] = mb_strtolower(trim($input['email']));
        }
        $email = is_string($input['email'] ?? null) ? $input['email'] : '';
        $token = $input['invitation_token'] ?? null;
        if (! Registration::allows($email, $token)) {
            throw ValidationException::withMessages([
                'invitation_token' => __('El registro es solo por invitación. Abre el enlace de tu invitación para crear tu cuenta, o pide a quien administra :app que te invite.', ['app' => PlatformBrandStore::name()]),
            ]);
        }

        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                new VisibleEmail,
                Rule::unique(User::class),
            ],
            'password' => $this->passwordRules([$email, is_string($input['name'] ?? null) ? $input['name'] : null]),
            'invitation_token' => ['nullable', 'string', 'max:64'],
            'invitation_proof' => ['nullable', 'string', 'max:64'],
        ])->validate();

        $user = new User;
        $user->forceFill([
            'name' => $input['name'],
            'email' => $email,
            'password' => Hash::make((string) $input['password']),
            // El enlace del correo de la invitación prueba que la persona tiene ese buzón.
            'email_verified_at' => Registration::provesMailbox($email, $token, $input['invitation_proof'] ?? null) ? now() : null,
        ])->save();

        return $user;
    }
}
