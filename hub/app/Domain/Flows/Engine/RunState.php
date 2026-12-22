<?php

declare(strict_types=1);

namespace App\Domain\Flows\Engine;

use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/** Lo que un nodo necesita saber: el run, su flujo, el contacto, el intento y el paso previo (si es un reintento o una reanudación). */
final class RunState
{
    public function __construct(
        public readonly Workspace $workspace,
        public readonly Flow $flow,
        public readonly FlowRun $run,
        public readonly Graph $graph,
        public readonly ?Contact $contact,
        public readonly int $attempt,
        public readonly ?FlowRunStep $step,
        public readonly CarbonImmutable $now,
    ) {}

    public function isHoldout(): bool
    {
        return $this->run->is_holdout;
    }

    public function isTest(): bool
    {
        return $this->run->isTest();
    }

    /**
     * El grupo de control no recibe el mensaje, pero espera el mismo horario legal que los demás (0.76.0): la meta se mide
     * unos días desde que termina el recorrido y, sin esperar, el control tendría menos tiempo para comprar.
     */
    public function skipHoldout(Channel $channel = Channel::WhatsApp, MessageKind $kind = MessageKind::Marketing): Outcome
    {
        $window = app(SendPolicy::class)->windowAllows(new PolicyRequest($this->workspace, $this->contact, $channel, $kind, at: $this->now));

        return $window->until !== null ? Outcome::deferred($window->until, (string) $window->reason) : Outcome::next(record: 'skipped_holdout');
    }

    /** Clave de idempotencia del nodo en esta visita (MessageDispatcher). */
    public function idempotencyKey(string $nodeId, ?string $suffix = null): string
    {
        return 'run:'.$this->run->id.':'.$nodeId.':'.$this->attempt.($suffix !== null ? ':'.$suffix : '');
    }

    /** @return array<string, mixed> */
    public function stepDetails(): array
    {
        return $this->step === null ? [] : (array) ($this->step->details ?? []);
    }

    /** Guarda un dato en el contexto del run (p. ej. el cupón generado). */
    public function remember(string $key, mixed $value): void
    {
        $context = (array) ($this->run->context ?? []);
        $context[$key] = $value;
        $this->run->context = $context;
    }
}
