<?php

declare(strict_types=1);

namespace App\Http\Responses\Auth;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;

/**
 * «Olvidé mi contraseña» responde siempre lo mismo (0.67.0, auditoría de seguridad A5 y B12): antes, un correo con cuenta
 * daba 200, uno sin cuenta 422 y uno pedido hace menos de un minuto otro 422, así que se podía saber quién es cliente.
 * Ahora el código y el texto no dependen de si el correo existe ni de si el enlace salió (el correo va por la cola).
 */
final class NeutralPasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public function __construct(public string $status = '') {}

    public function toResponse($request): JsonResponse
    {
        return new JsonResponse(['message' => self::message()], 200);
    }

    public static function message(): string
    {
        return (string) __('Si ese correo tiene una cuenta, en unos minutos te llegará un enlace para restablecer la contraseña. Revisa también la carpeta de spam.');
    }
}
