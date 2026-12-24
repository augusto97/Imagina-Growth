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
        return $this->all()[$type] ?? null;
    }

    /** @return list<string> los tipos que contestan con una copia (`AnswersFromCopy`): no gastan los topes de las que llaman a otro sistema */
    public function fromCopy(): array
    {
        return array_keys(array_filter($this->all(), fn (ActionRunner $r): bool => $r instanceof AnswersFromCopy));
    }

    /** @return array<string, ActionRunner> */
    private function all(): array
    {
        if ($this->byType === null) {
            $this->byType = [];
            foreach ($this->app->tagged(ActionRunner::TAG) as $runner) {
                if ($runner instanceof ActionRunner) {
                    $this->byType[$runner->type()] = $runner;
                }
            }
        }

        return $this->byType;
    }
}
