<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

/**
 * Cómo está una automatización según la revisión (0.89.0): el estado, por qué y las cifras con las que se dice. `shared` une a las que
 * están así por lo mismo. `alarm`: dejó de correr y hay que avisar; sin él solo se ve en la lista.
 */
final readonly class HealthFinding
{
    /** @param  array<string, mixed>  $facts */
    public function __construct(
        public string $state,
        public ?string $cause = null,
        public array $facts = [],
        public ?string $shared = null,
        public bool $alarm = false,
    ) {}

    /** @param  array<string, mixed>  $extra */
    public function as(string $state, bool $alarm = false, array $extra = []): self
    {
        return new self($state, $this->cause, $this->facts + $extra, $this->shared, $alarm);
    }
}
