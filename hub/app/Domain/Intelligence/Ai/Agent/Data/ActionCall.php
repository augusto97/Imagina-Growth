<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Data;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\ActionValues;
use App\Domain\Messaging\Models\Conversation;

/**
 * Una acción lista para hacerse (0.90.0): cuál, con qué datos y para quién. La misma sirve para preguntar, para autorizar y para
 * hacer: lo que se confirma es exactamente lo que se hace.
 */
final class ActionCall
{
    /**
     * @param  array<string, mixed>  $values  los datos que pidió la acción, con su tipo
     * @param  array<string, mixed>  $vars  esos datos y las variables del contacto y la conversación (`ActionValues::context`)
     * @param  string|null  $runId  la ejecución (`AgentActionRun`): con ella, quien recibe un cambio dos veces lo hace una sola
     */
    private function __construct(
        public readonly AgentAction $action,
        public readonly array $values,
        public readonly array $vars,
        public readonly ?Contact $contact,
        public readonly ?Conversation $conversation,
        public readonly ?string $runId,
        public readonly bool $isTest,
        public readonly bool $useTestUrl,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     * @param  bool  $profile  false: detrás del chat hay una ficha de alguien y quien escribe no comprobó que es esa persona (0.90.0): sin su teléfono, su correo ni su nombre
     */
    public static function for(AgentAction $action, array $values, ?Contact $contact, ?Conversation $conversation, ?string $runId = null, bool $profile = true): self
    {
        return new self($action, $values, ActionValues::context($values, $profile ? $contact : null, $conversation), $contact, $conversation, $runId, false, false);
    }

    /**
     * Desde el estudio o «Pruébalo»: con un cliente de ejemplo, nunca con los datos de uno de verdad.
     *
     * @param  array<string, mixed>  $values
     */
    public static function sample(AgentAction $action, array $values, ?string $runId = null, bool $useTestUrl = false): self
    {
        return new self($action, $values, ActionValues::sampleContext($values), null, null, $runId, true, $useTestUrl);
    }

    public function withRun(string $runId): self
    {
        return new self($this->action, $this->values, $this->vars, $this->contact, $this->conversation, $runId, $this->isTest, $this->useTestUrl);
    }
}
