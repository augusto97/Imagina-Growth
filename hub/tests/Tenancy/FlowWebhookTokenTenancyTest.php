<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\FlowSecrets;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/*
 * El webhook de entrada de un flujo (0.67.0, auditoría C15) entre espacios de trabajo: A no ve ni regenera la URL del
 * flujo de B, y regenerar la de A no toca la de B. Prefijo: «fwt».
 */

beforeEach(function () {
    $this->ownerA = $this->userWith2fa();
    $this->a = $this->workspaceFor($this->ownerA);
    $this->ownerB = $this->userWith2fa();
    $this->b = $this->workspaceFor($this->ownerB, 'Otro negocio');
    $this->flowA = fwtFlow($this->a);
    $this->flowB = fwtFlow($this->b);
});

function fwtFlow($ws): Flow
{
    return app(CurrentWorkspace::class)->run($ws, fn () => Flow::query()->create([
        'workspace_id' => $ws->id, 'name' => 'Desde el CRM', 'status' => 'draft', 'trigger' => ['type' => 'webhook'],
    ]));
}

it('A no lee ni regenera la URL del webhook del flujo de B', function () {
    $tokenB = FlowSecrets::inboundToken($this->flowB);
    $apiA = "/api/w/{$this->a->publicId()}/flows";
    $this->actingAs($this->ownerA)->getJson("{$apiA}/{$this->flowB->publicId()}")->assertNotFound();
    $this->actingAs($this->ownerA)->postJson("{$apiA}/{$this->flowB->publicId()}/webhook-token")->assertNotFound();
    expect(FlowSecrets::inboundToken(Flow::withoutWorkspaceScope()->findOrFail($this->flowB->id)))->toBe($tokenB);

    // Regenerar la de A no cambia la de B, y el token de A no abre el flujo de B.
    $url = (string) $this->actingAs($this->ownerA)->postJson("{$apiA}/{$this->flowA->publicId()}/webhook-token")->assertOk()->json('webhook.url');
    $secretA = substr(basename($url), -32);
    expect(FlowSecrets::inboundToken(Flow::withoutWorkspaceScope()->findOrFail($this->flowB->id)))->toBe($tokenB)
        ->and(FlowSecrets::flowFor($this->flowB->publicId().'.'.$secretA))->toBeNull()
        ->and(FlowSecrets::flowFor($tokenB)?->id)->toBe($this->flowB->id)
        ->and(DB::table('audit_logs')->where('action', 'flow.webhook_token_rotated')->where('workspace_id', $this->b->id)->count())->toBe(0);
});
