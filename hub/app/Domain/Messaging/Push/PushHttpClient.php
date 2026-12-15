<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push;

use App\Support\Net\SafeHttp;
use Illuminate\Http\Client\ConnectionException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * El cliente HTTP (PSR-18) con el que `minishlink/web-push` llama a los servicios de push (0.57.0): pasa por `SafeHttp`
 * (DNS revisado y fijado, sin redirecciones, solo https) y por el cliente HTTP de Laravel, con tiempos cortos. Así las
 * pruebas usan `Http::fake()` como con cualquier proveedor. El endpoint ya se revisó contra `PushEndpoint::HOSTS`.
 */
final class PushHttpClient implements ClientInterface
{
    public const TIMEOUT = 10;

    public const CONNECT_TIMEOUT = 5;

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $url = (string) $request->getUri();
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            if (strtolower((string) $name) !== 'content-length' && strtolower((string) $name) !== 'host') {
                $headers[(string) $name] = implode(', ', $values);
            }
        }
        $type = $request->getHeaderLine('Content-Type') !== '' ? $request->getHeaderLine('Content-Type') : 'application/octet-stream';

        try {
            return SafeHttp::for($url)->timeout(self::TIMEOUT)->connectTimeout(self::CONNECT_TIMEOUT)->withHeaders($headers)
                ->withBody((string) $request->getBody(), $type)->send($request->getMethod(), $url)->toPsrResponse();
        } catch (ConnectionException $e) {
            throw new PushNetworkError($request, $e); // web-push lo vuelve un informe sin respuesta: se reintenta
        }
    }
}
