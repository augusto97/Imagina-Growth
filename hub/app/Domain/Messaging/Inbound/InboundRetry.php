<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Inbound;

use Illuminate\Http\Response;
use RuntimeException;

/**
 * El proveedor tiene que volver a mandar este aviso (0.84.0): otro proceso está guardando el mismo mensaje o alguno no entró.
 *
 * Responde 503, que Meta, Imagina Whats y los demás reintentan. Antes se respondía «ya está» y, si el otro proceso moría antes
 * de guardarlo, el mensaje se perdía. No va al registro: lo que falló ya se anotó con su causa (`WebhookProcessor::receive`).
 */
final class InboundRetry extends RuntimeException
{
    private const SECONDS = 10;

    public function report(): void {}

    public function render(): Response
    {
        return response('', 503, ['Retry-After' => (string) self::SECONDS]);
    }
}
