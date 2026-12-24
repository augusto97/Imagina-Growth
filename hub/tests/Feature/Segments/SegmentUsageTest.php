<?php

use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Queries\SegmentUsage;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Dónde se usa un grupo (0.78.0) y en cuántas cosas, varios de una vez (0.94.0). Las dos salen de la misma lista de lugares: si una cuenta algo que
 * la otra no, alguien publica un grupo sin saber a quién le cambia lo que recibe.
 */

/** Un grupo usado una vez en cada lugar, con todo lo que no cuenta alrededor. */
function sguEverywhere(Workspace $ws): Segment
{
    $group = fn (string $name, ?array $definition = null): Segment => Segment::query()->create(['workspace_id' => $ws->id, 'name' => $name, 'kind' => 'dynamic', 'definition' => $definition ?? ['op' => 'and', 'conditions' => [['type' => 'attribute', 'field' => 'country', 'operator' => 'eq', 'value' => 'CO']]]]);
    $segment = $group('Compradores fieles');
    $id = '"'.$segment->publicId().'"';
    $in = fn (string $key): string => '{"'.$key.'":['.$id.']}';
    $add = function (string $table, array $row) use ($ws): string {
        DB::table($table)->insert($row + ['id' => $new = strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'created_at' => now(), 'updated_at' => now()]);

        return $new;
    };
    $add('campaigns', ['name' => 'Fin de mes', 'channel' => 'email', 'status' => 'scheduled', 'audience' => $in('segments_include')]);
    $add('campaigns', ['name' => 'La de ayer', 'channel' => 'email', 'status' => 'sent', 'audience' => $in('segments_include')]);
    $add('campaigns', ['name' => 'Saliendo', 'channel' => 'email', 'status' => 'sending', 'started_at' => now(), 'audience' => $in('segments_include')]);
    $add('flows', ['name' => 'Bienvenida', 'status' => 'active', 'trigger' => '{"type":"segment","segment_id":'.$id.'}']);
    $add('flows', ['name' => 'La vieja', 'status' => 'archived', 'trigger' => '{"type":"segment","segment_id":'.$id.'}']);
    $flow = $add('flows', ['name' => 'Con una condición', 'status' => 'draft', 'trigger' => '{"type":"manual"}']);
    $add('flow_versions', ['flow_id' => $flow, 'version' => 2, 'graph' => $in('nodes')]);
    $past = $add('flows', ['name' => 'Antes lo usaba', 'status' => 'active', 'trigger' => '{"type":"manual"}']);
    $add('flow_versions', ['flow_id' => $past, 'version' => 1, 'graph' => $in('nodes'), 'published_at' => now()]);
    $add('audience_syncs', ['name' => 'Público de Meta', 'segment_id' => $segment->id, 'destination_id' => strtoupper((string) Str::ulid())]);
    $add('onsite_widgets', ['name' => 'Club', 'kind' => 'popup', 'targeting' => $in('segments')]);
    $add('onsite_banners', ['name' => 'Aviso', 'audience' => 'segment', 'segment_id' => $segment->id, 'text' => 'Hola']);
    $add('base_syncs', ['connection_id' => strtoupper((string) Str::ulid()), 'source' => 'contacts', 'list_id' => '1', 'list_name' => 'Clientes', 'fields' => '[]', 'options' => '{"segment":"'.$segment->id.'"}']);
    $add('booking_services', ['name' => 'Asesoría', 'slug' => 'asesoria', 'access' => 'segment', 'access_rule' => $in('segments')]);
    $add('booking_services', ['name' => 'Para todos', 'slug' => 'para-todos', 'access' => 'public', 'access_rule' => $in('segments')]);
    $group('Fieles de otra ciudad', ['op' => 'and', 'conditions' => [['type' => 'segment', 'segment_id' => $segment->publicId(), 'operator' => 'in']]]);

    return $segment;
}

it('dice dónde se usa un grupo y en cuántas cosas, cada cual en su negocio', function () {
    [$one, $two] = [$this->workspaceFor($this->userWith2fa(), 'Tienda Uno'), $this->workspaceFor($this->userWith2fa(), 'Tienda Dos')];
    $in = fn (Workspace $ws, Closure $fn) => app(CurrentWorkspace::class)->run($ws, $fn);
    $a = $in($one, fn () => sguEverywhere($one));
    $b = $in($two, fn () => sguEverywhere($two));
    // En el otro negocio alguien escribió el grupo de este: no es suyo.
    DB::table('campaigns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $two->id, 'name' => 'Ajena', 'channel' => 'email', 'status' => 'draft', 'audience' => '{"segments_include":["'.$a->publicId().'"]}']);
    $free = $in($one, fn () => Segment::query()->create(['workspace_id' => $one->id, 'name' => 'Sin usar', 'kind' => 'static']));

    $places = ['campaign' => 1, 'flow' => 2, 'audience' => 1, 'widget' => 1, 'banner' => 1, 'base' => 1, 'booking_service' => 1, 'segment' => 1];
    $of = $in($one, fn () => SegmentUsage::of($a));
    expect(array_count_values(array_column($of, 'kind')))->toBe($places)->and(array_column($of, 'name'))->toContain('Fin de mes', 'Bienvenida', 'Con una condición', 'Clientes', 'Fieles de otra ciudad')->not->toContain('La vieja', 'Antes lo usaba', 'Para todos', 'Ajena')
        ->and(collect($of)->firstWhere('kind', 'campaign')['id'])->toStartWith('cmp_')->and(collect($of)->firstWhere('kind', 'audience')['id'])->toBeNull();
    // Varios grupos de varios negocios de una vez, y lo mismo que uno por uno.
    expect(SegmentUsage::counts([$a->id, $b->id, $free->id]))->toEqual([$a->id => $places, $b->id => $places])->and(SegmentUsage::counts([]))->toBe([]);
});
