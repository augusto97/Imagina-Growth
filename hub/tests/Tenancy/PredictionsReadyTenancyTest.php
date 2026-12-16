<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Jobs\ProcessImportedHistory;
use App\Domain\Intelligence\Predictions\Jobs\RunPredictionsJob;
use App\Domain\Intelligence\Predictions\Models\PredictionRun;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Predicciones desde el primer día (0.33.0, R12, hub/CLAUDE.md §4): la importación de un espacio de trabajo calcula
 * solo sus predicciones, y la pantalla de otro no ve sus corridas, su importación ni sus estrategias.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$site] = $this->connectedSite($ws, "tienda-{$k}.co");
        $contacts = [];
        foreach ([1, 2] as $n) {
            $contact = app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Cliente {$n}", 'country' => 'CO']));
            foreach ([120, 60] as $d) {
                $at = now()->subDays($d + $n);
                DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'site_id' => $site->id, 'external_id' => Str::random(8),
                    'contact_id' => $contact->id, 'status' => 'completed', 'is_paid' => true, 'currency' => 'COP', 'total' => 90000, 'total_ws' => 90000,
                    'channel_last' => 'direct', 'paid_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
            }
            $contacts[] = $contact;
        }
        $this->{$k} = (object) compact('owner', 'ws', 'site', 'contacts');
    }
    config(['igr-predictions.compute_after_import' => true, 'igr-predictions.thresholds.heuristic_repeat_customers' => 1]);
});

it('la importación de A calcula solo las predicciones de A', function () {
    Queue::fake([RunPredictionsJob::class]);
    ProcessImportedHistory::dispatchSync($this->a->ws->id);

    expect(PredictionRun::latestByModel($this->a->ws->id)['churn']->status)->toBe('heuristic')
        ->and(PredictionRun::latestByModel($this->b->ws->id))->toBe([])
        ->and(DB::table('contacts')->where('workspace_id', $this->a->ws->id)->whereNotNull('churn_band')->count())->toBe(2)
        ->and(DB::table('contacts')->where('workspace_id', $this->b->ws->id)->whereNotNull('churn_band')->count())->toBe(0);
});

it('la pantalla de B no ve las corridas, la importación ni las estrategias de A', function () {
    PredictionRun::record($this->a->ws->id, 'churn', 'heuristic', ['contacts' => 2]);
    DB::table('sites')->where('id', $this->a->site->id)->update(['backfill_state' => json_encode(['status' => 'running', 'reported_at' => now()->toIso8601String()])]);

    $a = $this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/predictions")->assertOk();
    expect($a->json('schedule.importing'))->toBeTrue();

    $b = $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/predictions")->assertOk();
    $churn = collect($b->json('models'))->firstWhere('key', 'churn');
    expect($churn['status'])->toBe('never')
        ->and($churn['ready']['when'])->toBe('at')
        ->and($b->json('schedule.importing'))->toBeFalse()
        ->and($b->json('schedule.imported_at'))->toBeNull();

    // B no puede leer la pantalla de A.
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->a->ws->publicId()}/predictions")->assertNotFound();
});

it('los clientes en riesgo de A no aparecen en B, van los de más valor primero y sin nombre para quien no ve contactos (0.61.0)', function () {
    [$rich, $poor] = $this->a->contacts;
    DB::table('contacts')->where('id', $rich->id)->update(['churn_band' => 'high', 'revenue_total_ws' => 900000, 'orders_count' => 4, 'p_alive' => 0.12, 'last_order_at' => now()->subDays(200)]);
    DB::table('contacts')->where('id', $poor->id)->update(['churn_band' => 'high', 'revenue_total_ws' => 50000, 'orders_count' => 1]);
    DB::table('contacts')->where('id', $this->b->contacts[0]->id)->update(['churn_band' => 'high', 'revenue_total_ws' => 5000000]);

    $a = $this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/predictions")->assertOk();
    expect($a->json('at_risk.count'))->toBe(2)
        ->and($a->json('at_risk.revenue'))->toBe('950000.00')
        ->and($a->json('at_risk.top.0.id'))->toBe($rich->publicId())
        ->and($a->json('at_risk.top.0.name'))->toBe('Cliente 1')
        ->and($a->json('at_risk.top.0.orders'))->toBe(4)
        ->and($a->json('at_risk.top.0.p_alive'))->toEqual(0.12)
        ->and($a->json('at_risk.top.1.id'))->toBe($poor->publicId());

    $b = $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/predictions")->assertOk();
    expect($b->json('at_risk.count'))->toBe(1)
        ->and(collect($b->json('at_risk.top'))->pluck('id')->all())->toBe([$this->b->contacts[0]->publicId()]);

    $viewer = $this->addMember($this->a->ws, WorkspaceRole::Viewer, true);
    $seen = $this->actingAs($viewer)->getJson("/api/w/{$this->a->ws->publicId()}/predictions")->assertOk();
    expect($seen->json('at_risk.top.0.name'))->toBeNull()
        ->and($seen->json('at_risk.top.0.revenue'))->toBe('900000.00');
});
