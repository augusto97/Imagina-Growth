<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use Illuminate\Contracts\Container\Container;

/**
 * Los que saben hacer cada tipo de acción (0.90.0). Una acción cuyo tipo no conoce esta versión no tiene quien la haga: no se le
 * ofrece a la IA y no se puede encender.
 */
final class ActionRunners
{
    /** @var array<string, ActionRunner>|null */
    private ?array $byType = null;

    public function __construct(private readonly Container $app) {}

    public function for(AgentAction $action): ?ActionRunner
    {
        return $this->of($action->type);
    }

    public function of(string $type): ?ActionRunner
    {
        if ($this->byType === null) {
            $this->byType = [];
            foreach ($this->app->tagged(ActionRunner::TAG) as $runner) {
                if ($runner instanceof ActionRunner) {
                    $this->byType[$runner->type()] = $runner;
                }
            }
        }

        return $this->byType[$type] ?? null;
    }
}
