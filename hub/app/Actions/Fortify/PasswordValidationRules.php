<?php

namespace App\Actions\Fortify;

use App\Rules\NotCommonPassword;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords. `Password::default()` ya rechaza las contraseñas comunes; con
     * el correo y el nombre de la persona también las que los usan (0.67.0, A10).
     *
     * @param  list<string|null>  $personal
     * @return array<int, Rule|array<mixed>|string|NotCommonPassword>
     */
    protected function passwordRules(array $personal = []): array
    {
        return ['required', 'string', Password::default(), new NotCommonPassword($personal), 'confirmed'];
    }
}
