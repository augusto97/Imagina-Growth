<?php

declare(strict_types=1);

namespace Tests\Feature\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunner;
use App\Domain\Intelligence\Ai\Agent\Runners\FieldsRunner;

/**
 * Un tipo de acción de mentira (0.90.0): contesta lo que se le diga y guarda cada llamada. `EchoRunner::install()` en la prueba.
 */
final class EchoRunner extends FieldsRunner
{
    /** @var list<ActionCall> */
    public array $calls = [];

    public ?ActionOutcome $next = null;

    public ?string $refuse = null;

    public bool $tested = false;

    public bool $breaks = false;

    public static function install(): self
    {
        $runner = new self;
        app()->instance(self::class, $runner);
        app()->tag([self::class], ActionRunner::TAG);

        return $runner;
    }

    public function type(): string
    {
        return 'mcp';
    }

    public function refuses(ActionCall $call): ?string
    {
        return $this->refuse;
    }

    public function preview(ActionCall $call): array
    {
        return ['datos' => $call->values];
    }

    public function run(ActionCall $call): ActionOutcome
    {
        $this->calls[] = $call;
        if ($this->breaks) {
            throw new \RuntimeException('roto por dentro');
        }

        return $this->next ?? new ActionOutcome(true, null, 12, ['radicado' => 'R-'.count($this->calls)]);
    }

    public function mustBeTested(AgentAction $action): bool
    {
        return $this->tested;
    }

    public function system(AgentAction $action): string
    {
        return 'Mi otra app';
    }

    public function check(AgentAction $action): string
    {
        return 'Revisa Mi otra app.';
    }

    public function present(AgentAction $action): array
    {
        return ['herramienta' => 'crear_factura'];
    }
}
