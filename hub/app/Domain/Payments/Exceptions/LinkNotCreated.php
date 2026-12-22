<?php

declare(strict_types=1);

namespace App\Domain\Payments\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * La pasarela no creó el enlace (0.79.0): el mismo error de siempre en el formulario, con la clave corta de la causa
 * (`PaymentGatewayException::$reason`) y lo que respondió, para que la agenda le explique al equipo qué hacer.
 */
final class LinkNotCreated extends ValidationException
{
    public string $reason = 'rejected';

    public string $provider = '';

    public string $detail = '';

    public static function because(PaymentGatewayException $e, string $provider): self
    {
        $error = self::withMessages(['amount' => __(':provider no creó el enlace: :msg', ['provider' => $provider, 'msg' => $e->getMessage()])]);
        [$error->reason, $error->provider, $error->detail] = [$e->reason, $provider, $e->getMessage()];

        return $error;
    }
}
