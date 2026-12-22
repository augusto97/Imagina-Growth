<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels;

use App\Domain\Messaging\Channels\Data\SendResult;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * «No pude conectar» no es lo mismo que «se envió y no contestó» (0.78.0). Lo primero se reintenta: el proveedor nunca recibió
 * nada. Lo segundo puede haber llegado, y repetirlo le manda a la persona el mismo mensaje dos veces: lo decide
 * `SendMessageJob` según el tipo de mensaje. Un proveedor con clave de idempotencia no necesita esta regla.
 */
final class LostAnswer
{
    public static function http(string $provider, ConnectionException $e, string $couldNotConnect): SendResult
    {
        return self::neverSent($e) ? SendResult::failed($couldNotConnect, 'connection', true) : SendResult::unconfirmed(self::message($provider));
    }

    /**
     * Un correo por SMTP queda recibido cuando el servidor responde al punto final. Si se cortó después de mandarlo y sin
     * respuesta, no se sabe; antes de eso, el servidor lo descarta.
     */
    public static function smtp(TransportExceptionInterface $e): bool
    {
        return preg_match('/> \.\s*\z/', $e->getDebug()) === 1;
    }

    public static function message(string $provider): string
    {
        return (string) __('Se cortó la conexión esperando la respuesta de :provider y no sabemos si el mensaje salió.', ['provider' => $provider]);
    }

    /** Se cortó antes de enviar la petición: no se encontró el servidor, no conectó o falló el TLS. */
    private static function neverSent(ConnectionException $e): bool
    {
        $cause = $e->getPrevious();
        if ($cause instanceof TransferException) {
            return $cause instanceof ConnectException;
        }

        return preg_match('/cURL error (5|6|7|35|51|60):|(Connection|Resolving) timed out/i', $e->getMessage()) === 1;
    }
}
