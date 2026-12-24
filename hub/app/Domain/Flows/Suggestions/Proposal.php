<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

/**
 * Lo que propone una regla (0.89.0): el cambio ya hecho en el recorrido, las cifras de donde salió y cuánto mueve. Todavía no se guardó ni se
 * probó: eso lo hace `ProposeSuggestion`.
 *
 * @phpstan-import-type NewMessage from NewMessages
 * @phpstan-import-type Change from NewMessages
 */
final readonly class Proposal
{
    /**
     * @param  string  $rule  la clave de la regla
     * @param  array<string, mixed>  $facts  cifras para el texto; nunca datos de personas
     * @param  float  $people  a cuántas personas les cambia algo al mes
     * @param  float  $weight  cuánto suele mover ese cambio por persona (docs/diseno/se-mantiene-solo.md §4)
     * @param  list<NewMessage>  $templates  los mensajes por crear (`NewMessages`); el recorrido los nombra con `new:1`
     * @param  array<string, int>|null  $whatsapp  si pone un WhatsApp nuevo, cuántas personas lo recibirían al mes, por país
     */
    public function __construct(
        public string $rule,
        public FlowCase $case,
        public GraphEdit $edit,
        public array $facts,
        public float $people,
        public float $weight,
        public array $templates = [],
        public ?array $whatsapp = null,
    ) {}

    /**
     * La misma propuesta con otros mensajes: el asunto lo escribe la IA al final, solo para la que gana.
     *
     * @param  list<NewMessage>  $templates
     */
    public function with(array $templates): self
    {
        return new self($this->rule, $this->case, $this->edit, $this->facts, $this->people, $this->weight, $templates, $this->whatsapp);
    }

    /** @return Change lo que se guarda y después se aplica */
    public function change(): array
    {
        return ['graph' => $this->edit->graph()->toArray(), 'marks' => $this->edit->marks(), 'templates' => $this->templates];
    }

    public function score(): float
    {
        return round($this->people * $this->weight, 2);
    }
}
