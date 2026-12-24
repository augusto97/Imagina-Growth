<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

use Laravel\Mcp\Client\OAuth\WwwAuthenticateChallenge;
use RuntimeException;

/**
 * No se pudo hablar con la app, o contestó que no (0.90.0). Solo lleva la clave del motivo: el enlace, la clave y lo que dijo la app
 * nunca van en el mensaje ni en la excepción de atrás, porque los dos terminan en los registros. `detail` es el texto de la app, para
 * quien lo limpie y lo muestre.
 */
final class AppError extends RuntimeException
{
    /**
     * `auth`: no nos deja entrar (401). `forbidden`: entramos, pero esto no (403). `gone`: ese enlace ya no contesta (404, 410).
     * `moved`: nos manda a otra dirección. `not_app`: contesta, pero no es una app que el agente pueda usar. `asks`: pide algo más para
     * seguir. `rejected`: entendió lo que le pedimos y contestó con un error. Y al conectarla: `bad_link`, no es un enlace; `no_login`, pide
     * entrar con la cuenta y no nos deja hacerlo; `login_denied` y `login_failed`, no se terminó de entrar. Los textos, en `AppProblems`.
     */
    public const REASONS = ['auth', 'forbidden', 'unpaid', 'gone', 'moved', 'busy', 'timeout', 'connection', 'unsafe_url', 'too_large', 'http_5xx', 'not_app', 'asks', 'rejected',
        'bad_link', 'no_login', 'login_denied', 'login_failed'];

    public function __construct(
        public readonly string $reason,
        public readonly ?int $status = null,
        public readonly ?string $detail = null,
        public readonly ?WwwAuthenticateChallenge $challenge = null,
        int $code = 0,
    ) {
        parent::__construct('agent_app:'.$reason, $code);
    }

    /** El código del error que mandó la app, si mandó uno. */
    public function code(): int
    {
        return (int) $this->getCode();
    }

    /** Se arregla volviendo a entrar o cambiando la clave. */
    public function needsAccess(): bool
    {
        return in_array($this->reason, ['auth', 'forbidden'], true);
    }
}
