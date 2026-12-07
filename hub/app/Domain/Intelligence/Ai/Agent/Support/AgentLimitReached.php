<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use RuntimeException;

/**
 * Sumar o reanudar un agente pasaría el tope del plan (0.23.0, `AgentLimits`). El controlador responde 422
 * `{message, code: 'limit', upgrade_plan}`.
 */
final class AgentLimitReached extends RuntimeException
{
    public function __construct(public readonly int $max, public readonly ?string $upgradePlan)
    {
        parent::__construct($max > 0 ? (string) __('agents.limit.reached', ['max' => $max]) : (string) __('agents.limit.none'));
    }
}
