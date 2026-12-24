<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

use RuntimeException;
use Throwable;

/** Corta la descarga porque ya llegó lo que se esperaba (`SafeHttpTransport`): no es una falla. */
final class AnswerArrived extends RuntimeException
{
    public static function in(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                return true;
            }
        }

        return false;
    }
}
