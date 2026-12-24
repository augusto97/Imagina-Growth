<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;

/**
 * Un tipo de acción que sabe mostrarle sus datos a quien la autoriza mejor que su esquema (0.90.0): un valor en pesos, la hora de una
 * cita, una lista de productos. Los que piden datos sueltos no lo necesitan (`Support\ProposedAction::fields`).
 */
interface ShowsCall
{
    /**
     * Los datos como se leen en la tarjeta. `money` es un número (en `currency`, si no es la del negocio) y `datetime` una fecha con
     * hora; `other` no se puede cambiar.
     *
     * @return list<array{key: string, label: string, type: string, options: list<string>, value: mixed, text: string, required: bool, editable: bool, currency?: string}>
     */
    public function fields(ActionCall $call): array;

    /** Por qué ya no se puede hacer, para quien la autoriza y sin llamar a otro sistema («La cita ya pasó»), o null si se puede. */
    public function cannot(ActionCall $call): ?string;
}
