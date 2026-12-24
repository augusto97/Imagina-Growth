<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

use Laravel\Mcp\Client\Exceptions\TransportException;

/**
 * La app no recibió la petición (400, 404, 405, 5xx sin explicación): con un saludo, puede ser que hable de otra forma, y se prueba con la
 * otra (`AppProtocol`). Nunca lleva la dirección.
 */
final class Refused extends TransportException
{
    public function __construct(public readonly int $status)
    {
        parent::__construct('agent_app_refused:'.$status);
    }

    public function error(): AppError
    {
        return new AppError(match (true) {
            in_array($this->status, [404, 410], true) => 'gone',
            $this->status >= 500 => 'http_5xx',
            default => 'not_app',
        }, $this->status);
    }
}
