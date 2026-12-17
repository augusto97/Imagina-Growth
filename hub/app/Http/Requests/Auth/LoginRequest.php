<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Support\Auth\EmailKey;
use Closure;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;

/**
 * El ingreso de Fortify con dos reglas más (0.67.0, auditoría de seguridad A9): el correo no puede traer caracteres que no
 * se ven (la base los ignora al comparar, así que `ana{U+200B}@x.co` entraba a la cuenta de `ana@x.co`) y los dos campos
 * tienen un largo máximo. Lo registra `SecurityAuthServiceProvider` en el contenedor en lugar del de Fortify.
 */
final class LoginRequest extends FortifyLoginRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            Fortify::username() => ['required', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && EmailKey::hasHidden($value)) {
                    $fail(__('Escribe el correo sin espacios ni caracteres invisibles.'));
                }
            }],
            'password' => ['required', 'string', 'max:1024'],
            'remember' => ['sometimes'],
        ];
    }
}
