<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use App\Domain\Contacts\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Qué es cada contacto para el negocio (lote 0.4.2, modulos.md M03): sin definir (null), cliente (`customer`),
 * familia o amigos (`personal`), equipo (`team`) o proveedor (`supplier`). **El único lugar que decide** si un contacto
 * es comercial: los que no lo son no crean leads desde los chats, el agente de ventas no les responde ni sugiere, no
 * reciben marketing (SendPolicy `not_customer`; lo transaccional sí, como la confirmación de una cita que agendaron),
 * no cuentan en la primera respuesta, «Hoy» ni los contactos nuevos, y en la bandeja van al filtro «Personales» sin
 * contar en «Sin asignar» ni asignarse solos.
 *
 * Lo que la persona hace a propósito (llenar un formulario, pedir una cotización, agendar una cita, un lead de anuncio)
 * sigue creando su lead aunque sea un familiar: lo pidió ella. Solo los leads que el sistema deduce de un chat respetan
 * la relación.
 */
final class ContactRelationship
{
    public const CUSTOMER = 'customer';

    public const PERSONAL = 'personal';

    public const TEAM = 'team';

    public const SUPPLIER = 'supplier';

    public const VALUES = [self::CUSTOMER, self::PERSONAL, self::TEAM, self::SUPPLIER];

    /** No son clientes: familia y amigos, equipo y proveedores. */
    public const NON_BUSINESS = [self::PERSONAL, self::TEAM, self::SUPPLIER];

    public static function isBusiness(?string $relationship): bool
    {
        return ! in_array($relationship, self::NON_BUSINESS, true);
    }

    public static function contactIsBusiness(?Contact $contact): bool
    {
        $relationship = $contact?->getAttribute('relationship');

        return self::isBusiness(is_string($relationship) ? $relationship : null);
    }

    /**
     * Los IDs de los contactos que no son clientes (subconsulta con el alcance del espacio de trabajo actual).
     *
     * @return Builder<Contact>
     */
    public static function nonBusinessIds(): Builder
    {
        return Contact::query()->whereIn('relationship', self::NON_BUSINESS)->select('id');
    }

    /**
     * Deja en la consulta solo lo de contactos comerciales (o sin contacto), por la columna `contact_id`.
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function onlyBusiness(Builder|QueryBuilder $query, string $column = 'contact_id'): Builder|QueryBuilder
    {
        $query->where(function ($q) use ($column): void {
            $q->whereNull($column)->orWhereNotIn($column, self::nonBusinessIds());
        });

        return $query;
    }
}
