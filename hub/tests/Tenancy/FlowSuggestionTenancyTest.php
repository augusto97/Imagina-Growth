<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Suggestions\ReviewSuggestions;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * La mejora de la semana (0.89.0) es de cada negocio: nadie ve, aplica ni descarta la de otro, y la revisión de uno no toca las demás.
 */

beforeEach(function () {
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => 6, 'unit' => 'hours']]]], 'edges' => [['from' => 'trigger', 'to' => 'w1']]];
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $this->{$k} = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $owner, $graph, $k): object {
            $flow = Flow::query()->create(['workspace_id' => $ws->id, 'name' => "Carrito {$k}", 'status' => 'active', 'trigger' => ['type' => 'event', 'event' => 'cart.abandoned'], 'holdout_pct' => 0, 'activated_at' => now()->subYear()]);
            $version = FlowVersion::query()->create(['workspace_id' => $ws->id, 'flow_id' => $flow->id, 'version' => 1, 'published_at' => now()->subYear(), 'graph' => $graph]);
            $flow->forceFill(['current_version_id' => $version->id])->save();
            $after = $graph;
            $after['nodes'][1]['config']['duration']['value'] = 1;
            $suggestion = FlowSuggestion::query()->create(['workspace_id' => $ws->id, 'flow_id' => $flow->id, 'rule' => 'late', 'week' => now()->startOfWeek()->toDateString(), 'status' => 'open', 'base_version_id' => $version->id,
                'change' => ['graph' => $after, 'marks' => ['added' => [], 'changed' => ['w1'], 'removed' => []], 'templates' => []], 'facts' => ['seconds' => 21600, 'event' => 'cart.abandoned']]);

            return (object) compact('ws', 'owner', 'flow', 'suggestion', 'version');
        });
    }
});

it('nadie ve ni decide sobre la mejora de otro negocio', function () {
    [$a, $b] = [$this->a, $this->b];
    $id = $a->suggestion->publicId();
    $this->actingAs($b->owner)->getJson("/api/w/{$b->ws->publicId()}/flows/suggestions/{$id}")->assertNotFound();
    $this->actingAs($b->owner)->getJson("/api/w/{$a->ws->publicId()}/flows/suggestion")->assertNotFound();
    foreach (['apply', 'draft', 'dismiss', 'revert', 'keep', 'close'] as $decision) {
        $this->actingAs($b->owner)->postJson("/api/w/{$b->ws->publicId()}/flows/suggestions/{$id}/{$decision}")->assertNotFound();
    }

    expect(FlowSuggestion::withoutWorkspaceScope()->find($a->suggestion->id))->status->toBe('open')->closed_at->toBeNull()
        ->and(Flow::withoutWorkspaceScope()->find($a->flow->id)->current_version_id)->toBe($a->version->id)
        ->and(FlowVersion::withoutWorkspaceScope()->where('flow_id', $a->flow->id)->count())->toBe(1);
});

it('cada uno ve solo la suya, y descartarla no toca la del otro', function () {
    [$a, $b] = [$this->a, $this->b];
    $this->actingAs($b->owner)->getJson("/api/w/{$b->ws->publicId()}/flows/suggestion")->assertOk()->assertJsonPath('suggestion.id', $b->suggestion->publicId());
    $this->actingAs($b->owner)->postJson("/api/w/{$b->ws->publicId()}/flows/suggestions/{$b->suggestion->publicId()}/dismiss")->assertOk()->assertJsonPath('suggestion', null);
    $this->actingAs($a->owner)->getJson("/api/w/{$a->ws->publicId()}/flows/suggestion")->assertOk()->assertJsonPath('suggestion.id', $a->suggestion->publicId());
});

it('la revisión de un negocio no retira ni propone nada en otro', function () {
    $this->travel(29)->days(); // las dos llevan cuatro semanas sin respuesta
    app(CurrentWorkspace::class)->run($this->b->ws, fn () => app(ReviewSuggestions::class)->handle($this->b->ws));

    expect(FlowSuggestion::withoutWorkspaceScope()->find($this->b->suggestion->id)->status)->toBe('expired')
        ->and(FlowSuggestion::withoutWorkspaceScope()->find($this->a->suggestion->id)->status)->toBe('open')
        ->and(FlowSuggestion::withoutWorkspaceScope()->where('workspace_id', $this->a->ws->id)->count())->toBe(1);
});
