<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push;

use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

/**
 * El servicio de push no contestó (sin conexión o tiempo agotado). Es la excepción PSR-18 que `minishlink/web-push`
 * convierte en un informe sin respuesta: `WebPushDriver` lo reintenta (`push_unavailable`).
 */
final class PushNetworkError extends RuntimeException implements NetworkExceptionInterface
{
    public function __construct(private readonly RequestInterface $request, ?Throwable $previous = null)
    {
        parent::__construct('push_unavailable', 0, $previous);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
