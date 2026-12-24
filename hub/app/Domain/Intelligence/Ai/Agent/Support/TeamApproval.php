<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunner;

/**
 * «Le pregunta a tu equipo» (0.90.0, docs/diseno/conexiones-abiertas.md §5): lo que la IA quiere hacer lo autoriza una persona, con sus
 * datos a la vista. Aquí **nunca** se hace la acción: la hace, tal cual se vio, quien la autoriza.
 */
final class TeamApproval
{
    /**
     * @return array<string, mixed> lo que recibe la IA: que no se ha hecho y qué decirle al cliente
     */
    public function ask(AgentRun $run, ActionCall $call, ActionRunner $runner): array
    {
        return ['ok' => false, 'note' => 'Esto lo autoriza una persona del equipo y todavía no se ha hecho: díselo así al cliente y pásale el chat.'];
    }
}
