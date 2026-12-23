<?php

declare(strict_types=1);

namespace App\Domain\Sites\Support;

use App\Support\Net\FirewallBlock;
use RuntimeException;

/**
 * El sitio respondió el comando firmado con un error propio (api-connector.md §6, `{ok: false, error: {code, message}}`).
 * Sigue siendo un `RuntimeException` (quien ya lo atrapa así no cambia) y además dice el código y el estado HTTP para
 * quien decide según el motivo (0.48.0: `shipped`, `paid`, `not_cod`…). Si quien respondió fue un firewall, `block` dice cuál y con
 * qué IP llegamos (0.85.0).
 */
final class SiteCommandRejected extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $errorCode, public readonly int $httpStatus, public readonly ?FirewallBlock $block = null)
    {
        parent::__construct($message);
    }

    /** ¿La tienda dijo que no, con su motivo? Un error suyo (5xx) o una respuesta de otro (un firewall) puede cambiar en un rato. */
    public function isFinal(): bool
    {
        return $this->errorCode !== null && $this->httpStatus < 500;
    }
}
