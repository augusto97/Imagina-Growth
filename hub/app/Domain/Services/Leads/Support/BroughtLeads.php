<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Qué cuenta de los leads que vinieron en un archivo de otro programa (0.92.0, «Traer mi embudo»). La única regla, y vale para toda
 * cifra que lea leads por fecha:
 *
 * - **Lo que ya había pasado antes de llegar es historia:** no es un lead nuevo de aquí, ni una venta de aquí, ni una pérdida de aquí,
 *   aunque su fecha caiga en el mes que se mira.
 * - **Lo que pasa desde que llegó cuenta como en cualquiera:** si estaba abierto y se gana aquí, es una venta de aquí.
 *
 * La importación guarda toda fecha del archivo antes de `imported_at`, así basta comparar. Una consulta nueva que sume leads por fecha
 * usa esto o explica por qué no en `tests/Feature/Leads/Import/PastSalesInventoryTest.php`.
 */
final class BroughtLeads
{
    /** Se ganó aquí (SQL sobre la tabla `leads`). */
    public const WON_HERE = '(leads.imported_at IS NULL OR leads.won_at >= leads.imported_at)';

    /** Se perdió aquí (SQL sobre la tabla `leads`). */
    public const LOST_HERE = '(leads.imported_at IS NULL OR leads.lost_at >= leads.imported_at)';

    /** Nació aquí (SQL sobre la tabla `leads`). */
    public const NEW_HERE = '(leads.imported_at IS NULL)';

    /**
     * Los que entraron aquí: ni uno de los que vinieron en un archivo es un lead nuevo del periodo.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function newHere(Builder $query, string $table = 'leads'): Builder
    {
        $query->whereNull($table.'.imported_at');

        return $query;
    }

    /**
     * Las personas que llegaron por aquí (tabla `contacts`): las que creó un archivo de otro programa no son personas nuevas de la semana. Quien
     * ya estaba y se unió con una de esas sigue siendo de aquí: por eso se mira que haya nacido con el archivo o después.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function peopleNewHere(Builder $query, string $table = 'contacts'): Builder
    {
        $query->whereNotExists(fn (Builder $q) => $q->from('lead_import_rows as brought')->selectRaw('1')->whereColumn('brought.workspace_id', $table.'.workspace_id')
            ->whereColumn('brought.contact_id', $table.'.id')->where('brought.new_contact', true)->whereColumn('brought.created_at', '<=', $table.'.created_at'));

        return $query;
    }

    /**
     * Los que se ganaron aquí.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function wonHere(Builder $query, string $table = 'leads'): Builder
    {
        return self::since($query, $table, 'won_at');
    }

    /**
     * Los que se perdieron aquí.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function lostHere(Builder $query, string $table = 'leads'): Builder
    {
        return self::since($query, $table, 'lost_at');
    }

    /**
     * Los que alguien ya atiende aquí. El que vino en un archivo y nadie ha tocado no está quieto ni sin próximo paso: así llegaron todos, y
     * decirlo de cada uno el primer día no le sirve a nadie. Es la misma regla de «Hoy» (`TodayList`).
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function attendedHere(Builder $query, string $table = 'leads'): Builder
    {
        $query->where(fn (Builder $q) => $q->whereNull($table.'.imported_at')->orWhereColumn($table.'.last_activity_at', '>=', $table.'.imported_at')
            ->orWhereColumn($table.'.stage_changed_at', '>', $table.'.imported_at'));

        return $query;
    }

    /**
     * Los que llegaron a su etapa aquí. De uno que vino en un archivo no se sabe desde cuándo está en ella: empieza a contar cuando alguien lo
     * mueve. Es lo que mira «un lead lleva N días en la misma etapa» (0.93.0): sin esto, traer 500 y tener prendida esa automatización les
     * escribiría a todos a los pocos días.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function movedHere(Builder $query, string $table = 'leads'): Builder
    {
        $query->where(fn (Builder $q) => $q->whereNull($table.'.imported_at')->orWhereColumn($table.'.stage_changed_at', '>', $table.'.imported_at'));

        return $query;
    }

    /**
     * Cómo se llamaba la venta en el otro programa, si no trae el servicio: por ese nombre la reconoce el equipo en el tablero y en la
     * lista. Queda en «Qué necesita» de su ficha y ahí se cambia.
     */
    public static function name(Lead $lead): ?string
    {
        return $lead->import_id !== null && in_array($lead->service, [null, ''], true) ? LeadBrief::value($lead->brief, 'need') : null;
    }

    /**
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    private static function since(Builder $query, string $table, string $column): Builder
    {
        $query->where(fn (Builder $q) => $q->whereNull($table.'.imported_at')->orWhereColumn($table.'.'.$column, '>=', $table.'.imported_at'));

        return $query;
    }
}
