<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;

/**
 * A quién va un chat (`AgentRouter`, 0.23.0): la clave del agente (`main` para el principal), la regla que se cumplió (su
 * índice desde 0, o null si ninguna), el tema que se detectó, la confianza y por qué, en palabras.
 */
final readonly class RouteDecision
{
    public function __construct(
        public string $agent,
        public ?int $rule,
        public ?string $topic,
        public ?float $confidence,
        public string $why,
    ) {}

    public function isMain(): bool
    {
        return $this->agent === AgentProfile::MAIN;
    }

    /** @return array{agent: string, rule: int|null, topic: string|null, confidence: float|null, why: string} */
    public function toArray(): array
    {
        return ['agent' => $this->agent, 'rule' => $this->rule, 'topic' => $this->topic, 'confidence' => $this->confidence, 'why' => $this->why];
    }
}
