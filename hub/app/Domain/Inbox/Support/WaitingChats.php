<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Contacts\Support\ContactRelationship;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * **La** regla de los chats que esperan a una persona (0.26.1, E11): la lista de la bandeja, sus números, el del menú y
 * los del Inicio («Esperan a una persona», «Para hoy», «Mientras no estabas» y el resumen diario) cuentan con ella, así
 * una cifra nunca dice más chats de los que se ven al abrir la lista. No la repitas: un chat «en espera» (`pending`) o
 * cerrado no espera a nadie, y los de familia, amigos, equipo y proveedores van aparte, en «Personales».
 */
final class WaitingChats
{
    /** La IA pasó el chat a una persona (`handoff`) o una respuesta suya espera aprobación (`review`, 0.22.0). */
    public const HOLDS = ['handoff', 'review'];

    /**
     * «Necesitan a una persona» de la bandeja: abiertos y con uno de `HOLDS`. Es la vista `needs_person` con el estado
     * de siempre de la lista (abiertos), su número y el del menú.
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function needsPerson(Builder|QueryBuilder $query, string $table = 'conversations'): Builder|QueryBuilder
    {
        $query->where($table.'.status', 'open')->whereIn($table.'.ai_hold', self::HOLDS);

        return $query;
    }

    /**
     * Los que esperan a una persona en el Inicio: los de `needsPerson` y los abiertos que siguen sin respuesta desde
     * `$cutoff` (con la IA respondiendo sola, el margen que le damos; sin ella, desde el primer minuto), solo de
     * contactos del negocio.
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function waiting(Builder|QueryBuilder $query, CarbonInterface $cutoff, string $table = 'conversations'): Builder|QueryBuilder
    {
        $query->where($table.'.status', 'open')
            ->where(fn ($q) => $q->whereIn($table.'.ai_hold', self::HOLDS)
                ->orWhere(fn ($q) => $q->whereNotNull($table.'.awaiting_since')->where($table.'.awaiting_since', '<=', $cutoff)));
        ContactRelationship::onlyBusiness($query, $table.'.contact_id');

        return $query;
    }
}
