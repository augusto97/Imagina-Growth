<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Support\Tenancy\CurrentWorkspace;

/* Archivar y volver a mostrar una campaña (0.84.0) entre espacios de trabajo: A no toca la de B. */

it('A no archiva, no vuelve a mostrar ni borra la campaña de B', function () {
    $ownerA = $this->userWith2fa();
    $a = $this->workspaceFor($ownerA);
    $b = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $theirs = app(CurrentWorkspace::class)->run($b, function () use ($b) {
        $campaign = new Campaign;
        $campaign->forceFill(['workspace_id' => $b->id, 'name' => 'De B', 'channel' => 'email', 'status' => 'cancelled'])->save();

        return $campaign;
    });
    $url = "/api/w/{$a->publicId()}/campaigns/{$theirs->publicId()}";
    $this->actingAs($ownerA)->postJson("{$url}/archive")->assertNotFound();
    $this->postJson("{$url}/restore")->assertNotFound();
    $this->deleteJson($url)->assertNotFound();
    expect(Campaign::withoutWorkspaceScope()->findOrFail($theirs->id)->archived_at)->toBeNull();
});
