<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use RuntimeException;

/** Meta no aceptó una acción o los ajustes de llamadas (`MetaCalling`); el mensaje es para la persona. */
final class CallingFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $metaCode = null)
    {
        parent::__construct($message);
    }
}
