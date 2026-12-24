<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use Carbon\CarbonInterface;

/**
 * Algo que el agente sabe y que puede ir en la página de ayuda (0.91.0): una pregunta frecuente o un texto de la biblioteca, o una política de la
 * ficha. Lo arma `HelpItems`; ninguna otra parte decide si algo está a la vista.
 *
 * @phpstan-import-type Finding from InternalContent
 */
final class HelpItem
{
    /**
     * @param  string  $ref  `kns_…` o `profile:shipping`
     * @param  'faq'|'text'|'profile'  $kind
     * @param  string|null  $slug  el final de su dirección; null si nunca se ha mostrado
     * @param  bool  $shown  alguien eligió mostrarla
     * @param  list<Finding>  $findings  lo que parece interno y nadie ha leído y aceptado
     */
    public function __construct(
        public readonly string $ref,
        public readonly string $kind,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $slug = null,
        public readonly ?string $topic = null,
        public readonly bool $shown = false,
        public readonly array $findings = [],
        public readonly ?CarbonInterface $updatedAt = null,
    ) {}

    /** **La** regla: a la vista solo si alguien la eligió y no trae nada que falte leer. */
    public function visible(): bool
    {
        return $this->shown && $this->findings === [] && $this->slug !== null && trim($this->body) !== '';
    }

    /** `on`, `held` (la eligieron y algo que cambió la tiene esperando a que alguien la lea) u `off`. */
    public function state(): string
    {
        return $this->visible() ? 'on' : ($this->shown ? 'held' : 'off');
    }
}
