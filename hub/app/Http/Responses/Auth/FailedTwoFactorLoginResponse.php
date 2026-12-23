<?php

declare(strict_types=1);

namespace App\Http\Responses\Auth;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse as FailedTwoFactorLoginResponseContract;

/**
 * Un código de 2FA equivocado responde siempre 422 (0.67.0, auditoría de seguridad A4). El de Fortify redirige a
 * `two-factor.login` cuando no se pide JSON, y esa ruta no existe en el hub (las pantallas son de la SPA): la petición
 * terminaba en un error 500 que los topes no contaban como fallo. Si lo que venció fue el ingreso (la sesión ya no tiene a
 * quién revisar), lo dice con su propio campo (0.84.0): antes culpaba al código y la persona no salía de ahí.
 */
final class FailedTwoFactorLoginResponse implements FailedTwoFactorLoginResponseContract
{
    /**
     * @param  Request  $request
     *
     * @throws ValidationException
     */
    public function toResponse($request)
    {
        if ($request->hasSession() && ! $request->session()->has('login.id')) {
            throw ValidationException::withMessages(['login' => [__('Tu ingreso venció. Vuelve a escribir tu correo y tu contraseña.')]]);
        }
        [$key, $message] = $request->filled('recovery_code')
            ? ['recovery_code', __('The provided two factor recovery code was invalid.')]
            : ['code', __('The provided two factor authentication code was invalid.')];

        throw ValidationException::withMessages([$key => [$message]]);
    }
}
