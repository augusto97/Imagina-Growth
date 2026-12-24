<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;

/**
 * Un tipo de acción que pone por su cuenta algo de la ficha de quien escribe: su teléfono, su correo o su nombre (0.90.0,
 * docs/diseno/conexiones-abiertas.md §6). Con «Comprobar quién es» prendido en el chat de la web, `PersonalActions` lo pregunta para saber
 * si esa acción espera el código: consultar con el correo de una persona es ver lo suyo.
 *
 * Un tipo que tome algo de la ficha y no lo diga aquí no lo recibe en un chat sin comprobar (`ActionCall::for`): falla sin datos, no con
 * los de otra persona.
 */
interface TakesFromProfile
{
    /** @return list<'phone'|'email'|'name'> lo que toma de la ficha; vacío si nada */
    public function takesFromProfile(AgentAction $action): array;
}
