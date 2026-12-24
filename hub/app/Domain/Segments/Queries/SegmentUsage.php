<?php

declare(strict_types=1);

namespace App\Domain\Segments\Queries;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Segments\Definition\DefinitionValidator;
use App\Domain\Segments\Models\Segment;
use App\Support\Ids\PrefixedId;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Dónde se usa un grupo de clientes (0.78.0): lo que se rompería al borrarlo. Una campaña que lo excluía le llegaba a
 * quien no debía y un aviso o una automatización dejaban de funcionar sin que nadie se enterara.
 *
 * Una campaña que ya empezó no cuenta (sus personas quedaron fijas al salir) ni una automatización archivada.
 */
final class SegmentUsage
{
    /** Cada lugar: el prefijo de su ID, si tiene página propia, y la columna de su nombre. */
    private const PLACES = [
        'campaign' => ['campaigns', 'cmp', 'name'],
        'flow' => ['flows', 'fl', 'name'],
        'audience' => ['audience_syncs', null, 'name'],
        'widget' => ['onsite_widgets', 'wg', 'name'],
        'banner' => ['onsite_banners', null, 'name'],
        'base' => ['base_syncs', null, 'list_name'],
        'booking_service' => ['booking_services', 'bs', 'name'],
    ];

    /** @return list<array{kind: string, id: string|null, name: string}> */
    public static function of(Segment $segment): array
    {
        $out = [];
        foreach (self::PLACES as $kind => [$table, $prefix, $name]) {
            foreach (self::place($kind, $table, [$segment->id])->orderBy('x.'.$name)->get(['x.id', 'x.'.$name.' as name']) as $r) {
                $out[] = ['kind' => $kind, 'id' => $prefix !== null ? PrefixedId::encode($prefix, (string) $r->id) : null, 'name' => (string) $r->name];
            }
        }

        return [...$out, ...array_map(fn (Segment $s) => ['kind' => 'segment', 'id' => $s->publicId(), 'name' => $s->name], self::dependents($segment))];
    }

    /**
     * En cuántas cosas se usa cada uno de estos grupos, cada cual en su negocio («Llevar a mis clientes», 0.94.0): una consulta por lugar, sean
     * cinco o doscientos.
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, int>> grupo => lugar => cuántas; sin los que no se usan
     */
    public static function counts(array $ids): array
    {
        $out = [];
        $groups = fn (): Builder => self::used('segments', $ids, fn (Builder $q): Builder => $q->whereNull('x.deleted_at')->whereColumn('x.id', '!=', 's.id')->where('x.definition', 'like', self::quoted()));
        foreach ($ids === [] ? [] : array_keys(self::PLACES + ['segment' => []]) as $kind) {
            $query = $kind === 'segment' ? $groups() : self::place($kind, self::PLACES[$kind][0], $ids);
            foreach ($query->groupBy('s.id')->selectRaw('s.id, COUNT(DISTINCT x.id) as n')->get() as $r) {
                $out[(string) $r->id][$kind] = (int) $r->n;
            }
        }

        return $out;
    }

    /** @param list<string> $ids */
    private static function place(string $kind, string $table, array $ids): Builder
    {
        $named = fn (Builder $w, string $column): Builder => $w->where($column, 'like', self::quoted());

        return self::used($table, $ids, fn (Builder $q): Builder => match ($kind) {
            'campaign' => $named($q->whereNull('x.started_at')->whereNotIn('x.status', [Campaign::SENT, Campaign::CANCELLED]), 'x.audience'),
            'flow' => $q->where('x.status', '!=', 'archived')->where(fn (Builder $w) => $w->where('x.trigger', 'like', self::quoted())->orWhere('x.goal', 'like', self::quoted())
                // La versión que corre y el borrador en edición.
                ->orWhereExists(fn (Builder $v) => $named($v->from('flow_versions as v')->whereColumn('v.flow_id', 'x.id')->whereColumn('v.workspace_id', 'x.workspace_id'), 'v.graph')
                    ->where(fn (Builder $c) => $c->whereNull('v.published_at')->orWhereColumn('v.id', 'x.current_version_id')))),
            'widget' => $named($q->where('x.status', '!=', 'archived'), 'x.targeting'),
            'base' => $q->where('x.options', 'like', DB::raw("CONCAT('%', s.id, '%')")),
            // Un servicio de la agenda que solo abre a ese grupo o no se lo cobra (0.79.0): borrarlo lo dejaría sin nadie que lo agende.
            'booking_service' => $q->where(fn (Builder $w) => $w->where(fn (Builder $a) => $named($a->where('x.access', '!=', 'public'), 'x.access_rule'))
                ->orWhere(fn (Builder $p) => $named($p->where('x.payment_mode', 'before'), 'x.free_rule'))),
            default => $q->whereColumn('x.segment_id', 's.id'),
        });
    }

    /**
     * Las filas `x` de una tabla junto al grupo `s` de su mismo negocio.
     *
     * @param  list<string>  $ids
     * @param  callable(Builder): Builder  $match
     */
    private static function used(string $table, array $ids, callable $match): Builder
    {
        return $match(DB::table('segments as s')->join($table.' as x', 'x.workspace_id', '=', 's.workspace_id')->whereIn('s.id', $ids));
    }

    /** El ID público del grupo entre comillas, como queda en un campo JSON. */
    private static function quoted(): Expression
    {
        return DB::raw("CONCAT('%\"".Segment::ID_PREFIX."_', s.id, '\"%')");
    }

    /** @return list<Segment> los grupos cuyas condiciones miran a este */
    public static function dependents(Segment $segment): array
    {
        return array_values(Segment::query()->whereKeyNot($segment->id)->whereNotNull('definition')->where('definition', 'like', '%"'.$segment->publicId().'"%')->orderBy('name')->get()
            ->filter(fn (Segment $s) => in_array($segment->publicId(), DefinitionValidator::segmentRefs((array) $s->definition), true))->all());
    }
}
