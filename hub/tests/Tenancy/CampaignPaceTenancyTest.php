<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Support\Tenancy\CurrentWorkspace;

/* El ritmo de una campaña (0.93.0) entre espacios de trabajo: A no lo ve, no prueba otro, no lo cambia ni hace seguir la de B. */

it('el ritmo de una campaña es de su espacio de trabajo', function () {
    $ownerA = $this->userWith2fa();
    $a = $this->workspaceFor($ownerA);
    $b = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $theirs = app(CurrentWorkspace::class)->run($b, function () use ($b) {
        $campaign = new Campaign;
        $campaign->forceFill(['workspace_id' => $b->id, 'name' => 'De B', 'channel' => 'whatsapp', 'status' => 'sending', 'started_at' => now(),
            'pace' => ['size' => 50, 'every' => 10, 'hours' => 'legal', 'pause_at' => 30, 'resume_at' => 20]])->save();

        return $campaign;
    });
    $url = "/api/w/{$a->publicId()}/campaigns/{$theirs->publicId()}/pace";
    $pace = ['size' => 500, 'every' => 5, 'hours' => 'legal'];
    $this->actingAs($ownerA)->getJson($url)->assertNotFound();
    $this->patchJson($url, ['pace' => $pace])->assertNotFound();
    $this->postJson("{$url}/preview", ['pace' => $pace])->assertNotFound();
    $this->postJson("{$url}/chats", ['ignore' => true])->assertNotFound();
    $after = Campaign::withoutWorkspaceScope()->findOrFail($theirs->id);
    expect($after->pace['size'])->toBe(50)->and($after->pace_state)->toBeNull();
});
