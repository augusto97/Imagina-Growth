<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Segments\Models\Segment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

uses(CampaignFixtures::class);

/*
 * Los grupos de una campaña (0.78.0, modulos.md M04 y M10): un grupo en uso no se borra, y si falta uno (de antes) la
 * campaña no sale; los que se arman solos se calculan otra vez justo antes de enviar.
 */

beforeEach(function () {
    $this->campaignWorkspace();
    $this->fake = FakeMessageDispatcher::install();
    $this->travelTo(now('America/Bogota')->startOfWeek()->addWeek()->addDay()->setTime(10, 0)); // un martes a las 10:00
    $this->segments = "/api/w/{$this->ws->publicId()}/segments";
});

it('un grupo en uso no se borra y dice dónde está; al soltarlo, sí', function () {
    $ana = $this->contact('Ana');
    $group = $this->segmentOf('Mayoristas', [$ana]);
    $ref = $group->publicId();
    $campaign = $this->readyCampaign([$this->segmentOf('Todos', [$ana])]);
    $this->inWs(function () use ($campaign, $group, $ref): void {
        $ws = $this->ws->id;
        $row = fn (array $more) => $more + ['id' => (string) Str::ulid(), 'workspace_id' => $ws, 'created_at' => now(), 'updated_at' => now()];
        $campaign->forceFill(['name' => 'Navidad', 'audience' => ['segments_exclude' => [$ref]] + $campaign->audience])->save();
        // Una campaña que ya salió no cuenta: sus personas quedaron fijas.
        DB::table('campaigns')->insert($row(['name' => 'La de ayer', 'channel' => 'email', 'status' => 'sent', 'started_at' => now(), 'audience' => json_encode(['segments_include' => [$ref]])]));
        DB::table('flows')->insert($row(['name' => 'Bienvenida mayorista', 'status' => 'active', 'trigger' => json_encode(['type' => 'segment', 'segment_id' => $ref])]));
        DB::table('flows')->insert($row(['name' => 'Archivada', 'status' => 'archived', 'trigger' => json_encode(['type' => 'segment', 'segment_id' => $ref])]));
        DB::table('flows')->insert($draft = $row(['name' => 'Con borrador', 'status' => 'draft', 'trigger' => '{}']));
        DB::table('flow_versions')->insert($row(['flow_id' => $draft['id'], 'version' => 1, 'graph' => json_encode(['nodes' => [['id' => 'a', 'config' => ['segment_id' => $ref]]]])]));
        DB::table('audience_syncs')->insert($row(['segment_id' => $group->id, 'destination_id' => (string) Str::ulid(), 'name' => 'Meta mayoristas']));
        DB::table('onsite_widgets')->insert($row(['name' => 'Popup', 'kind' => 'popup', 'status' => 'active', 'targeting' => json_encode(['segments' => [$ref]])]));
        DB::table('onsite_banners')->insert($row(['name' => 'Banner', 'audience' => 'segment', 'segment_id' => $group->id, 'text' => 'Hola']));
        Segment::query()->create(['workspace_id' => $ws, 'name' => 'Mayoristas de Cali', 'kind' => 'dynamic', 'definition' => ['op' => 'and', 'conditions' => [['type' => 'segment', 'segment_id' => $ref, 'operator' => 'in']]]]);
    });

    $usage = $this->actingAs($this->owner)->deleteJson("{$this->segments}/{$ref}")->assertUnprocessable()->assertJsonPath('error', 'segment_in_use')->json('usage');
    expect(array_map(fn (array $u) => $u['kind'].':'.$u['name'], $usage))->toBe(['campaign:Navidad', 'flow:Bienvenida mayorista', 'flow:Con borrador', 'audience:Meta mayoristas', 'widget:Popup', 'banner:Banner', 'segment:Mayoristas de Cali'])
        ->and($usage[0]['id'])->toBe($campaign->publicId());
    $this->actingAs($this->owner)->getJson("{$this->segments}/{$ref}/usage")->assertOk()->assertJsonCount(7, 'data');
    expect($this->inWs(fn () => Segment::query()->find($group->id)))->not->toBeNull();

    $free = $this->segmentOf('Sin uso', [$ana]);
    $this->actingAs($this->owner)->deleteJson("{$this->segments}/{$free->publicId()}")->assertOk();
});

it('si falta un grupo que se excluía, la campaña programada no sale: vuelve a borrador y avisa', function () {
    [$ana, $luis] = [$this->contact('Ana'), $this->contact('Luis')];
    $exclude = $this->segmentOf('Ya compraron', [$luis]);
    $campaign = $this->readyCampaign([$this->segmentOf('Todos', [$ana, $luis])], ['send_mode' => 'scheduled', 'send_at' => now()->addHour()->toIso8601String()]);
    $this->inWs(fn () => $campaign->forceFill(['audience' => ['segments_exclude' => [$exclude->publicId()]] + $campaign->audience])->save());
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
    $this->inWs(fn () => $exclude->delete()); // como se podía antes de la 0.78.0

    $this->travel(61)->minutes();
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    expect($this->fake->dispatched)->toBeEmpty()
        ->and($this->inWs(fn () => CampaignRecipient::query()->count()))->toBe(0)
        ->and($campaign->fresh()->status)->toBe(Campaign::DRAFT)
        ->and(DB::table('audit_logs')->where('action', 'campaign.group_missing')->count())->toBe(1)
        ->and(DB::table('notices')->where('kind', 'campaign.group_missing')->count())->toBeGreaterThan(0);

    // Aprobarla otra vez sin arreglarlo tampoco la envía.
    $this->actingAs($this->owner)->patchJson($this->api("/{$campaign->publicId()}"), ['send_mode' => 'now'])->assertOk();
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertUnprocessable()
        ->assertJsonPath('errors.audience.0', 'El grupo «Ya compraron» de esta campaña ya no existe. Elige otra vez a quién enviarla y a quién no.');
});

it('recalcula los grupos que se arman solos justo antes de enviar', function () {
    $ana = $this->contact('Ana', attrs: ['city' => 'Cali']);
    $luis = $this->contact('Luis', attrs: ['city' => 'Pasto']);
    $group = $this->segmentOf('De Cali', [$luis]); // la lista de anoche: Luis se mudó y Ana llegó sin que nadie avisara
    $this->inWs(fn () => $group->forceFill(['kind' => 'dynamic', 'last_computed_at' => now()->subHours(8),
        'definition' => ['op' => 'and', 'conditions' => [['type' => 'attribute', 'field' => 'city', 'operator' => 'eq', 'value' => 'Cali']]]])->save());
    $campaign = $this->readyCampaign([$group], ['send_mode' => 'now']);
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
    expect($this->inWs(fn () => CampaignRecipient::query()->pluck('contact_id')->all()))->toBe([$ana->id]);
});
