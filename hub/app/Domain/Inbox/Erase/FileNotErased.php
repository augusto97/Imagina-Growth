<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Erase;

use RuntimeException;

/** Por qué no se borró un archivo del chat, en palabras para quien lo pidió. `why`: `gone`, `hold`, `check` (`ReceiptInReview`) o `disk`. */
final class FileNotErased extends RuntimeException
{
    public function __construct(public readonly string $why, string $message)
    {
        parent::__construct($message);
    }
}
