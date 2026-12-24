<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Webhooks;

use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Email\Reception\MailDoor;
use App\Support\Http\WebhookGuard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Un servicio que no es Amazon entrega un correo entero (0.96.0, `MailDoor`): `POST /webhooks/mail/{clave}`, con el correo en el cuerpo y tres
 * cabeceras: `X-IGR-Recipient` (a qué dirección llegó), `X-IGR-Timestamp` y `X-IGR-Signature`.
 *
 * Responde bien solo cuando el correo ya quedó guardado (o cuando no es para nadie de aquí). Con cualquier otra respuesta, quien lo entrega
 * tiene que decir que no pudo, para que el que lo escribió lo intente más tarde.
 */
final class MailDoorController
{
    private const RETRY_AFTER = 60;

    public function __invoke(Request $request, string $key, ReceiveEmail $receive): Response
    {
        if (! MailDoor::opens($key)) {
            return WebhookGuard::reject($request, 'mail', 404);
        }
        $signature = trim((string) $request->header('X-IGR-Signature'));
        $recipient = trim((string) $request->header('X-IGR-Recipient'));
        $raw = (string) $request->getContent();
        $problem = MailDoor::problem($signature, trim((string) $request->header('X-IGR-Timestamp')), $recipient, $raw);
        if ($problem !== null) {
            MailDoor::refused($problem);

            return WebhookGuard::reject($request, 'mail', $this->answer($problem, $problem === 'time'
                ? __('La hora de quien manda el correo no es la de ahora: se aceptan cinco minutos de diferencia.')
                : __('La firma no coincide: el secreto de quien manda el correo no es el de Plataforma → Ajustes → Correo que entra.'), 403));
        }
        if ($raw === '') {
            return $this->answer('empty', __('El correo llegó vacío.'), 422);
        }
        if (($over = WebhookGuard::overAccount($request, 'mail', 'door')) !== null) {
            return $over;
        }
        $claim = MailDoor::claim($signature);
        if ($claim !== null) {
            return $claim === 'done' ? response()->json(['status' => 'duplicate']) : $this->later();
        }
        try {
            $kept = $receive->accept($raw, [$recipient]);
        } catch (Throwable $e) {
            MailDoor::release($signature);
            report($e);

            return $this->later();
        }
        MailDoor::done($signature);

        return response()->json(['status' => $kept !== [] ? 'received' : 'unknown_address']);
    }

    private function answer(string $error, string $message, int $status): Response
    {
        return response()->json(['error' => $error, 'message' => $message], $status);
    }

    private function later(): Response
    {
        return response()->json(['error' => 'unavailable', 'message' => __('No se pudo guardar el correo. Mándalo otra vez en un minuto.')], 503, ['Retry-After' => (string) self::RETRY_AFTER]);
    }
}
