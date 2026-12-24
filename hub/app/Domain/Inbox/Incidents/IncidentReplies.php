<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

use App\Domain\Inbox\Incidents\Models\ChatIncident;

/**
 * Lo que se propone decir cuando muchos escriben por lo mismo (0.93.0): un comienzo ya escrito para que la persona lo revise y le ponga lo que
 * sabe. Si algo falla se puede decir que lo están mirando; si preguntan algo, la respuesta la tiene ella: va en blanco.
 */
final class IncidentReplies
{
    /** El aviso para el agente: habla de los clientes. */
    public static function forAgent(ChatIncident $incident): string
    {
        return match (true) {
            ! $incident->failing => '',
            $incident->name !== null => (string) __('Ya sabemos que :name. Lo estamos arreglando y esperamos que quede en una hora.', ['name' => $incident->name]),
            default => (string) __('Ya sabemos que hay un problema con esto: :name. Lo estamos arreglando y esperamos que quede en una hora.', ['name' => $incident->name()]),
        };
    }

    /** El mensaje para los que escribieron: le habla a cada uno. */
    public static function forPeople(ChatIncident $incident): string
    {
        return match (true) {
            ! $incident->failing => '',
            // «el cupón NAVIDAD no funciona» se le puede decir igual al cliente; «no les llega el pedido» habla de ellos y no con ellos.
            $incident->name !== null && preg_match('/^(?:el|la|los|las)\s/iu', $incident->name) === 1 && preg_match('/\b(?:les|sus?|ellos|clientes?|personas?)\b/iu', $incident->name) !== 1 => (string) __('Hola, ya sabemos que :name. Lo estamos arreglando y te escribimos apenas quede.', ['name' => $incident->name]),
            default => (string) __('Hola, ya sabemos del problema que nos cuentas. Lo estamos arreglando y te escribimos apenas quede.'),
        };
    }
}
