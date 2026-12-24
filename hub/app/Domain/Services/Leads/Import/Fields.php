<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/** Qué puede ser cada columna de un archivo de otro programa (0.92.0). */
final class Fields
{
    /** De la venta. */
    public const DEAL = ['title', 'pipeline', 'stage', 'status', 'value', 'currency', 'owner', 'service', 'source', 'created', 'updated', 'closed', 'won_at', 'lost_at', 'lost_reason',
        'next_step', 'next_step_at', 'notes', 'deal_id'];

    /** De la persona: también las del archivo de contactos. */
    public const PERSON = ['contact_name', 'first_name', 'last_name', 'phone', 'email', 'company', 'city', 'country', 'tags', 'contact_id'];

    /** Lo que no tiene un lugar aquí: se deja escrito en la nota de la venta, o no se trae. */
    public const NOTE = 'note';

    public const IGNORE = 'ignore';

    /** Las que pueden salir de varias columnas. */
    public const MANY = ['phone', 'email', 'tags', 'notes', self::NOTE, self::IGNORE];

    public const DATES = ['created', 'updated', 'closed', 'won_at', 'lost_at', 'next_step_at'];

    /** Fechas que solo pueden haber pasado ya. */
    public const PAST = ['created', 'updated', 'won_at', 'lost_at'];

    /** @return list<string> lo que puede ser una columna de ese archivo */
    public static function for(string $kind): array
    {
        return [...($kind === 'people' ? [] : self::DEAL), ...self::PERSON, self::NOTE, self::IGNORE];
    }
}
