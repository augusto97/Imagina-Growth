<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

use App\Domain\Inbox\Incidents\Models\ChatIncident;

/**
 * Lo que se propone decir cuando muchos escriben por lo mismo (0.93.0): un comienzo ya escrito para que la persona lo revise y le ponga lo que
 * sabe. Si algo falla se puede decir que lo están mirando; si preguntan algo, o si ya pasó, la respuesta la tiene ella: va en blanco.
 */
final class IncidentReplies
{
    /** El aviso para el agente: habla de los clientes. */
    public static function forAgent(ChatIncident $incident): string
    {
        return match (true) {
            ! $incident->failing || $incident->ended_at !== null => '',
            $incident->name !== null => (string) __('Ya sabemos que :name. Lo estamos arreglando y esperamos que quede en una hora.', ['name' => $incident->name]),
            default => (string) __('Ya sabemos que hay un problema con esto: :name. Lo estamos arreglando y esperamos que quede en una hora.', ['name' => $incident->name()]),
        };
    }

    /**
     * El mensaje para los que escribieron: le habla a cada uno. No promete escribirles después: a quien no conteste no se le puede mandar otro
     * por aquí (`BulkRecipients`); si sigue igual y lo dicen, vuelven a esperar.
     */
    public static function forPeople(ChatIncident $incident): string
    {
        return match (true) {
            ! $incident->failing || $incident->ended_at !== null => '',
            // «el cupón NAVIDAD no funciona» se le puede decir igual al cliente; «no les llega el pedido» habla de ellos y no con ellos.
            $incident->name !== null && preg_match('/^(?:el|la|los|las)\s/iu', $incident->name) === 1 && preg_match('/\b(?:les|sus?|ellos|clientes?|personas?)\b/iu', $incident->name) !== 1 => (string) __('Hola, ya sabemos que :name. Lo estamos arreglando: prueba otra vez en un rato y, si sigue igual, escríbenos por aquí.', ['name' => $incident->name]),
            default => (string) __('Hola, ya sabemos del problema que nos cuentas. Lo estamos arreglando: prueba otra vez en un rato y, si sigue igual, escríbenos por aquí.'),
        };
    }
}
