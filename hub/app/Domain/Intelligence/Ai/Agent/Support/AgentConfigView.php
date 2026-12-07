<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;

/**
 * Una lectura de la configuración del agente (`AgentConfig::published()` o `::draft()`): los ajustes y los procedimientos
 * activos. Los modelos del borrador no se guardan.
 *
 * Desde la 0.23.0 también los agentes con una función (`agents`: los publicados o los del borrador, según la vista; en
 * pausa incluidos) y `agent`, el que se está leyendo (null = el principal). La vista **efectiva** de un agente (los
 * ajustes del principal con lo suyo encima y sus procedimientos) sale solo de `AgentConfig::forAgent`.
 */
final readonly class AgentConfigView
{
    /**
     * @param  list<AgentProcedure>  $procedures  los activos, en su orden
     * @param  list<AgentProfile>  $agents  los agentes además del principal, en su orden
     */
    public function __construct(
        public AgentSettings $settings,
        public array $procedures,
        public bool $isDraft,
        public array $agents = [],
        public ?AgentProfile $agent = null,
    ) {}

    /** La clave del agente que se lee (`main` para el principal). */
    public function key(): string
    {
        return $this->agent->key ?? AgentProfile::MAIN;
    }

    /** Un agente de la vista por su clave (null si no está o es el principal). */
    public function find(?string $key): ?AgentProfile
    {
        if ($key === null || $key === AgentProfile::MAIN) {
            return null;
        }
        foreach ($this->agents as $agent) {
            if ($agent->key === $key) {
                return $agent;
            }
        }

        return null;
    }

    /**
     * Los agentes que atienden (activos), en su orden.
     *
     * @return list<AgentProfile>
     */
    public function activeAgents(): array
    {
        return array_values(array_filter($this->agents, fn (AgentProfile $a) => $a->isActive()));
    }
}
