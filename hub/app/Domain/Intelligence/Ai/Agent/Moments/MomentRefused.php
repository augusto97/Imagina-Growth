<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Moments;

use RuntimeException;

/** El aviso no se puede guardar, dicho para quien lo escribe. `field`: `text`, `until` o `moment`. */
final class MomentRefused extends RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
