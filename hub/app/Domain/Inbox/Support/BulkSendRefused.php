<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use RuntimeException;

/**
 * Un envío a varios chats que no empieza (0.88.0, `SendToChats`), con el motivo en palabras: `busy` (ya hay uno en marcha de la misma
 * persona), `changed` (la respuesta no es la que se mostró), `nobody` (a ninguno le puede llegar) o `text` (el texto no se puede leer).
 */
final class BulkSendRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
