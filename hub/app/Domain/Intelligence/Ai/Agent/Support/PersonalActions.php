<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Runners\TakesFromProfile;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;

/**
 * Qué acciones propias dan o cambian lo de una persona (0.90.0, docs/diseno/conexiones-abiertas.md §6). En el chat de la web con «Comprobar
 * quién es» prendido, y mientras no lo haya comprobado, esperan el código (`Tools\IdentityGate`):
 *
 * - **La que consulta con el teléfono o el correo de la ficha**, siempre: lo que devuelve es de esa persona.
 * - **La que marcó el negocio** en la configuración del chat, use o no la ficha («cancelar mi plan» con el número que le dicen).
 * - **Cualquiera que tome algo de la ficha** cuando esa ficha ya era de alguien antes de este chat (`AgentRun::hidesProfile`): se haría a
 *   nombre de otra persona, y su resumen mostraría sus datos. Si los dejó en este mismo chat, no espera.
 */
final class PersonalActions
{
    public function __construct(private readonly ActionRunners $runners) {}

    public function waits(AgentRun $run, AgentAction $action): bool
    {
        return $this->always($action) || ChatIdentity::marked($action->key, $run->conversation) || ($this->takes($action) !== [] && $run->hidesProfile());
    }

    /** ¿Espera siempre, sin que el negocio la marque? */
    public function always(AgentAction $action): bool
    {
        return $action->kind === 'read' && array_intersect($this->takes($action), ['phone', 'email']) !== [];
    }

    /** @return list<string> `phone`, `email` y `name`, lo que toma de la ficha */
    private function takes(AgentAction $action): array
    {
        $runner = $this->runners->for($action);

        return $runner instanceof TakesFromProfile ? $runner->takesFromProfile($action) : [];
    }
}
