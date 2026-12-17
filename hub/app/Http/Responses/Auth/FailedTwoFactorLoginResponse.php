<?php

declare(strict_types=1);

namespace App\Http\Responses\Auth;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse as FailedTwoFactorLoginResponseContract;

/**
 * Un código de 2FA equivocado responde siempre 422 (0.67.0, auditoría de seguridad A4). El de Fortify redirige a
 * `two-factor.login` cuando no se pide JSON, y esa ruta no existe en el hub (las pantallas son de la SPA): la petición
 * terminaba en un error 500 que los topes no contaban como fallo.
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
        [$key, $message] = $request->filled('recovery_code')
            ? ['recovery_code', __('The provided two factor recovery code was invalid.')]
            : ['code', __('The provided two factor authentication code was invalid.')];

        throw ValidationException::withMessages([$key => [$message]]);
    }
}
