<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * El cliente HTTP del SDK de Anthropic, con tiempo máximo (0.77.0). El `timeout` de las opciones del SDK es solo
 * informativo: el tiempo lo pone el cliente HTTP, y el que el SDK encuentra solo espera para siempre. Una llamada que
 * se queda colgada se corta aquí y el SDK la reintenta mientras quede plazo (`AiDeadline`).
 */
final class AiHttpClient implements ClientInterface
{
    private const CONNECT_SECONDS = 10.0;

    /** Con menos que esto no alcanza a responder: no vale la pena llamar (ni pagar) otra vez. */
    private const MIN_SECONDS = 5.0;

    private readonly Client $http;

    public function __construct(private readonly float $seconds, ?Client $http = null)
    {
        $this->http = $http ?? new Client;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $seconds = AiDeadline::clamp($this->seconds);
        if ($seconds < min(self::MIN_SECONDS, $this->seconds)) {
            throw new ConnectException('Timed out: se acabó el tiempo para esperar a la IA.', $request);
        }

        return $this->http->send($request, [
            RequestOptions::SYNCHRONOUS => true, RequestOptions::HTTP_ERRORS => false, RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::TIMEOUT => $seconds, RequestOptions::CONNECT_TIMEOUT => min(self::CONNECT_SECONDS, $seconds),
        ]);
    }
}
