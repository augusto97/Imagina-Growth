<?php

use App\Domain\Flows\Health\FlowHealthNotices;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Notices\Models\Notice;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * El estado de las automatizaciones (0.89.0) es de cada negocio: ni la lista, ni «Es normal», ni los avisos cruzan.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $flow = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k): Flow {
            $flow = Flow::query()->create(['workspace_id' => $ws->id, 'name' => "Carrito {$k}", 'status' => 'active', 'trigger' => ['type' => 'event', 'event' => 'cart.abandoned'], 'holdout_pct' => 0, 'activated_at' => now()->subYear(), 'resumed_at' => now()->subYear()]);
            $version = FlowVersion::query()->create(['workspace_id' => $ws->id, 'flow_id' => $flow->id, 'version' => 1, 'published_at' => now()->subYear(), 'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []]], 'edges' => []]]);
            $flow->forceFill(['current_version_id' => $version->id])->save();

            return $flow;
        });
        DB::table('flow_health')->insert(['flow_id' => $flow->id, 'workspace_id' => $ws->id, 'state' => 'stopped', 'cause' => 'no_events', 'facts' => json_encode(['event' => 'cart.abandoned', 'last' => now()->subDays(20)->toIso8601String()]),
            'shared_key' => 'events:store', 'alarm' => true, 'since' => now()->subDays(20), 'checked_at' => now()->subMinute()]);
        app(CurrentWorkspace::class)->run($ws, fn () => app(FlowHealthNotices::class)->handle($ws, CarbonImmutable::now()));
        $this->{$k} = (object) compact('owner', 'ws', 'flow');
    }
    $this->notices = fn (object $w): int => Notice::withoutWorkspaceScope()->where('workspace_id', $w->ws->id)->where('kind', 'flow.stopped')->count();
});

it('«Es normal» no toca la automatización, el estado ni el aviso de otro negocio', function () {
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->b->ws->publicId()}/flows/{$this->a->flow->publicId()}/health/accept")->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->a->ws->publicId()}/flows/{$this->a->flow->publicId()}/health/accept")->assertNotFound();
    expect(FlowHealthCheck::withoutWorkspaceScope()->find($this->a->flow->id)->state)->toBe('stopped')->and(($this->notices)($this->a))->toBe(1);

    // Las dos pararon por lo mismo (`events:store`): aceptar la de B no acepta la de A ni quita su aviso.
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->b->ws->publicId()}/flows/{$this->b->flow->publicId()}/health/accept")->assertOk()->assertJsonPath('accepted', 1);
    expect(FlowHealthCheck::withoutWorkspaceScope()->find($this->a->flow->id))->state->toBe('stopped')->normal_since->toBeNull()
        ->and(($this->notices)($this->a))->toBe(1)->and(($this->notices)($this->b))->toBe(0);
});

it('quien solo mira los resultados no puede decir «Es normal»', function () {
    $viewer = $this->userWith2fa();
    $this->a->ws->users()->attach($viewer->id, ['role' => 'viewer', 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs($viewer)->postJson("/api/w/{$this->a->ws->publicId()}/flows/{$this->a->flow->publicId()}/health/accept")->assertForbidden();
});

it('la lista de cada negocio muestra solo su estado', function () {
    DB::table('flow_health')->where('flow_id', $this->b->flow->id)->update(['state' => 'working', 'cause' => null, 'alarm' => false]);
    expect($this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/flows")->assertOk()->json('data.*.health.state'))->toBe(['stopped'])
        ->and($this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/flows")->assertOk()->json('data.*.health.state'))->toBe(['waiting']);
});
