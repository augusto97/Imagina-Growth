<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Insights\Queries\ActionedSales;
use App\Domain\Intelligence\Models\Insight;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Lo que vendió cada recomendación atendida (0.33.0, R11, hub/CLAUDE.md §4): las ventas de un espacio de trabajo nunca
 * suman en otro, ni con una recomendación que apunte a propósito al flujo del otro.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 10:00:00', 'UTC'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'currency' => 'COP'])->save();
        $flow = app(CurrentWorkspace::class)->run($ws, fn () => Flow::query()->create(['workspace_id' => $ws->id, 'name' => "Carrito {$k}", 'status' => 'active', 'trigger' => ['type' => 'manual']]));
        $this->{$k} = (object) compact('owner', 'ws', 'flow');
    }
    $insight = fn (object $w, string $flowId) => app(CurrentWorkspace::class)->run($w->ws, fn () => Insight::query()->create([
        'detector_key' => 'cart_abandonment_products', 'severity' => 'opportunity', 'title' => 'Carritos', 'facts' => [], 'status' => 'actioned',
        'recommended_action' => ['label' => 'Activa', 'kind' => 'activate_flow', 'payload' => ['library_key' => 'abandoned_cart'],
            'done' => ['result' => 'flow_activated', 'at' => '2026-12-05T10:00:00+00:00', 'refs' => ['flows' => [$flowId]]]],
        'fingerprint' => 'cart:'.Str::random(6), 'valid_until' => now()->addDays(7), 'dismissed_at' => '2026-12-05 10:00:00',
    ]));
    $order = fn (object $w, string $flowId, float $total) => DB::table('orders')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $w->ws->id, 'site_id' => 'S1', 'external_id' => (string) random_int(1, 999_999_999),
        'status' => 'processing', 'is_paid' => true, 'paid_at' => '2026-12-10 10:00:00', 'currency' => 'COP', 'total' => $total, 'total_ws' => $total,
        'attributed_flow_id' => $flowId, 'created_at' => '2026-12-10 10:00:00', 'updated_at' => now(),
    ]);
    $this->a->insight = $insight($this->a, (string) $this->a->flow->id);
    // B apunta a propósito al flujo de A: nunca ve las ventas de A.
    $this->b->insight = $insight($this->b, (string) $this->a->flow->id);
    $order($this->a, $this->a->flow->id, 150000);
    $order($this->b, $this->b->flow->id, 999000);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('cada espacio de trabajo ve solo lo que vendieron sus recomendaciones atendidas', function () {
    $a = $this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/insights?status=actioned")->assertOk();
    expect($a->json('data'))->toHaveCount(1)
        ->and($a->json('data.0.outcome'))->toMatchArray(['revenue' => '150000.00', 'orders' => 1])
        ->and($a->json('meta.actioned_sales'))->toMatchArray(['revenue' => '150000.00', 'orders' => 1, 'measured' => 1]);

    $b = $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/insights?status=actioned")->assertOk();
    expect($b->json('data'))->toHaveCount(1)
        ->and($b->json('data.0.id'))->toBe($this->b->insight->publicId())
        ->and($b->json('data.0.outcome'))->toMatchArray(['revenue' => '0.00', 'orders' => 0])
        ->and($b->json('meta.actioned_sales'))->toMatchArray(['revenue' => '0.00', 'orders' => 0]);

    // La recomendación de A no se abre ni se atiende desde B.
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/insights/{$this->a->insight->publicId()}")->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->b->ws->publicId()}/insights/{$this->a->insight->publicId()}/act")->assertNotFound();
    // Pedir a ActionedSales la recomendación de A dentro de B no trae las ventas de A.
    $rows = app(CurrentWorkspace::class)->run($this->b->ws, fn () => app(ActionedSales::class)->forInsights($this->b->ws, [$this->a->insight]));
    expect($rows[$this->a->insight->publicId()]['revenue'])->toBe('0.00');
});
