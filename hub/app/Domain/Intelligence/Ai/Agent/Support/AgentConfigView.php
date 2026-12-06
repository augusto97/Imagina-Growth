<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;

/**
 * Una lectura de la configuración del agente (`AgentConfig::published()` o `::draft()`): los ajustes y los procedimientos
 * activos. Los modelos del borrador no se guardan.
 */
final readonly class AgentConfigView
{
    /**
     * @param  list<AgentProcedure>  $procedures  los activos, en su orden
     */
    public function __construct(
        public AgentSettings $settings,
        public array $procedures,
        public bool $isDraft,
    ) {}
}
