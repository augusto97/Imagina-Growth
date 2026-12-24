<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;

/**
 * Una acción que le cuenta mejor al equipo lo que pide la persona (0.92.0): «Ana pide 3 cosas: $2.400.000» le sirve más a quien recibe el
 * aviso que «La IA pide permiso en el chat de Ana», y una cotización se revisa mejor con sus renglones que en una lista de datos. Las
 * demás salen con el título y la tarjeta de siempre.
 */
interface ShowsRequest extends ShowsCall
{
    /** El título del aviso, con `:name` donde va el nombre de la persona. */
    public function requestTitle(ActionCall $call): string;

    /**
     * Lo que la tarjeta muestra aparte de la lista de datos.
     *
     * @return array<string, mixed>
     */
    public function requestCard(ActionCall $call): array;
}
