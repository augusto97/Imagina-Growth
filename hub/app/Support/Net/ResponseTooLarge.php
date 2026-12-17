<?php

declare(strict_types=1);

namespace App\Support\Net;

use RuntimeException;

/**
 * La respuesta pasó el tope de bytes de `ResponseCap` (0.67.0, seguridad E4). El mensaje es `too_large`, el mismo que
 * ya buscaban en la cadena de excepciones quienes bajan archivos (`StoreInboundMedia`, `MetaHeaderSample`, `ActionCaller`).
 */
final class ResponseTooLarge extends RuntimeException
{
    public function __construct(public readonly int $maxBytes = 0)
    {
        parent::__construct('too_large');
    }

    /** ¿La excepción (o alguna de sus causas) es un tope de tamaño? */
    public static function in(?\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof self || $cause->getMessage() === 'too_large') {
                return true;
            }
        }

        return false;
    }
}
