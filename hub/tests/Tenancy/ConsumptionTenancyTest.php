<?php

use App\Domain\Intelligence\Ai\Data\AiUsage;
use App\Domain\Intelligence\Ai\Support\AiActor;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/* «Consumo» (0.40.0): cada espacio de trabajo ve solo su IA y sus mensajes. */

it('no mezcla la IA ni los mensajes de otro espacio de trabajo', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 15:00', 'UTC'));
    $a = $this->userWith2fa();
    $b = $this->userWith2fa();
    $wsA = $this->workspaceFor($a);
    $wsB = $this->workspaceFor($b);
    AiActor::as($b->id, fn () => app(AiMeter::class)->record($wsB->id, 'copilot', 'claude-sonnet-5-5', new AiUsage(100, 10, 0, 0, 2.5, 1)));
    app(AiMeter::class)->record($wsA->id, 'copilot', 'claude-sonnet-5-5', new AiUsage(100, 10, 0, 0, 0.5, 1));
    DB::table('messages')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $wsB->id, 'contact_id' => (string) Str::ulid(), 'channel' => 'whatsapp', 'direction' => 'out',
        'kind' => 'marketing', 'source_type' => 'flow', 'status' => 'delivered', 'sent_at' => now(), 'delivered_at' => now(),
        'cost_estimated' => 0.5, 'cost_currency' => 'USD', 'created_at' => now()->subHour(), 'updated_at' => now(),
    ]);

    $data = $this->actingAs($a)->getJson("/api/w/{$wsA->publicId()}/consumption")->assertOk()->json();
    expect($data['ai']['spent_usd'])->toEqual(0.5)
        ->and($data['ai']['people'])->toBe([])
        ->and($data['channels'])->toBe([]);
    // Ni con el ID del otro espacio de trabajo.
    $this->actingAs($a)->getJson("/api/w/{$wsB->publicId()}/consumption")->assertNotFound();
});
