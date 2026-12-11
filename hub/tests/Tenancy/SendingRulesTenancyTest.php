<?php

use App\Domain\Consent\Support\DeferralLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * Reglas de envío (0.34.0, revisión de módulos M10): los límites, lo aplazado y lo que espera son de cada espacio de
 * trabajo. Ajustar los de uno no cambia los de otro, y nadie ve ni cambia los de un negocio ajeno.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        $this->{$k} = (object) compact('owner', 'ws');
    }
});

it('lo aplazado y los límites de un negocio no se ven ni se cambian desde otro', function () {
    DeferralLog::record($this->a->ws, 'outside_hours');
    DeferralLog::record($this->a->ws, 'outside_hours');
    DeferralLog::record($this->b->ws, 'frequency_day');
    DB::table('messages')->insert(['id' => '01JWAITMSG000000000000000A', 'workspace_id' => $this->a->ws->id, 'channel' => 'whatsapp', 'direction' => 'out',
        'kind' => 'marketing', 'source_type' => 'flow', 'status' => 'deferred', 'deferred_until' => '2026-12-16 12:00:00', 'created_at' => now(), 'updated_at' => now()]);

    $api = fn (object $w) => "/api/w/{$w->ws->publicId()}/consent/sending-rules";
    $a = $this->actingAs($this->a->owner)->getJson($api($this->a))->assertOk()->json();
    $b = $this->actingAs($this->b->owner)->getJson($api($this->b))->assertOk()->json();
    expect($a['week']['reasons'])->toBe([['reason' => 'outside_hours', 'n' => 2]])->and($a['waiting']['total'])->toBe(1)
        ->and($b['week']['reasons'])->toBe([['reason' => 'frequency_day', 'n' => 1]])->and($b['waiting']['total'])->toBe(0);

    $this->actingAs($this->a->owner)->putJson($api($this->a), ['marketing_per_week' => 1])->assertOk();
    expect($this->b->ws->fresh()->setting('frequency.marketing_per_week'))->toBe(3)
        ->and(DB::table('audit_logs')->where('workspace_id', $this->b->ws->id)->where('action', 'workspace.sending_rules_updated')->exists())->toBeFalse();

    $this->actingAs($this->b->owner)->getJson($api($this->a))->assertNotFound();
    $this->actingAs($this->b->owner)->putJson($api($this->a), ['marketing_per_week' => 6])->assertNotFound();
    expect($this->a->ws->fresh()->setting('frequency.marketing_per_week'))->toBe(1);
});
