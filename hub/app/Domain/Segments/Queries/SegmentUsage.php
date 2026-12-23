<?php

declare(strict_types=1);

namespace App\Domain\Segments\Queries;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Segments\Definition\DefinitionValidator;
use App\Domain\Segments\Models\Segment;
use App\Support\Ids\PrefixedId;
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
    /** @return list<array{kind: string, id: string|null, name: string}> */
    public static function of(Segment $segment): array
    {
        $ws = $segment->workspace_id;
        $public = '%"'.$segment->publicId().'"%';
        $rows = fn (Builder $query, string $kind, ?string $prefix, string $name = 'name'): array => $query->orderBy($name)->get(['id', $name.' as name'])
            ->map(fn ($r) => ['kind' => $kind, 'id' => $prefix !== null ? PrefixedId::encode($prefix, (string) $r->id) : null, 'name' => (string) $r->name])->all();

        $groups = array_map(fn (Segment $s) => ['kind' => 'segment', 'id' => $s->publicId(), 'name' => $s->name], self::dependents($segment));

        return array_values([
            ...$rows(DB::table('campaigns')->where('workspace_id', $ws)->whereNull('started_at')
                ->whereNotIn('status', [Campaign::SENT, Campaign::CANCELLED])->where('audience', 'like', $public), 'campaign', 'cmp'),
            ...$rows(DB::table('flows')->where('workspace_id', $ws)->where('status', '!=', 'archived')
                ->where(fn (Builder $w) => $w->where('trigger', 'like', $public)->orWhere('goal', 'like', $public)
                    // La versión que corre y el borrador en edición.
                    ->orWhereExists(fn (Builder $v) => $v->from('flow_versions')->whereColumn('flow_versions.flow_id', 'flows.id')->where('flow_versions.workspace_id', $ws)
                        ->where('flow_versions.graph', 'like', $public)
                        ->where(fn (Builder $c) => $c->whereNull('flow_versions.published_at')->orWhereColumn('flow_versions.id', 'flows.current_version_id')))), 'flow', 'fl'),
            ...$rows(DB::table('audience_syncs')->where('workspace_id', $ws)->where('segment_id', $segment->id), 'audience', null),
            ...$rows(DB::table('onsite_widgets')->where('workspace_id', $ws)->where('status', '!=', 'archived')->where('targeting', 'like', $public), 'widget', 'wg'),
            ...$rows(DB::table('onsite_banners')->where('workspace_id', $ws)->where('segment_id', $segment->id), 'banner', null),
            ...$rows(DB::table('base_syncs')->where('workspace_id', $ws)->where('options', 'like', '%'.$segment->id.'%'), 'base', null, 'list_name'),
            // Un servicio de la agenda que solo abre a ese grupo o no se lo cobra (0.79.0): borrarlo lo dejaría sin nadie que lo agende.
            ...$rows(DB::table('booking_services')->where('workspace_id', $ws)->where(fn (Builder $w) => $w
                ->where(fn (Builder $a) => $a->where('access', '!=', 'public')->where('access_rule', 'like', $public))
                ->orWhere(fn (Builder $p) => $p->where('payment_mode', 'before')->where('free_rule', 'like', $public))), 'booking_service', 'bs'),
            ...$groups,
        ]);
    }

    /** @return list<Segment> los grupos cuyas condiciones miran a este */
    public static function dependents(Segment $segment): array
    {
        return array_values(Segment::query()->whereKeyNot($segment->id)->whereNotNull('definition')->where('definition', 'like', '%"'.$segment->publicId().'"%')->orderBy('name')->get()
            ->filter(fn (Segment $s) => in_array($segment->publicId(), DefinitionValidator::segmentRefs((array) $s->definition), true))->all());
    }
}
