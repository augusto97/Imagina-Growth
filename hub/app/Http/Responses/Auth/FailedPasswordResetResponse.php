<?php

declare(strict_types=1);

namespace App\Http\Responses\Auth;

use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;

/**
 * Restablecer con un enlace que no sirve da un solo mensaje (0.67.0, auditoría de seguridad A5): antes decía si el correo
 * no tenía cuenta o si el token era malo.
 */
final class FailedPasswordResetResponse implements FailedPasswordResetResponseContract
{
    public function __construct(public string $status = '') {}

    public function toResponse($request)
    {
        throw ValidationException::withMessages([
            'email' => [(string) __('El enlace para restablecer la contraseña no sirve o ya venció. Pide uno nuevo desde «¿Olvidaste tu contraseña?».')],
        ]);
    }
}
