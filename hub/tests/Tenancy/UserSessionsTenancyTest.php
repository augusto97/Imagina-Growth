<?php

use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\UserSession;

/*
 * Sesiones activas (0.34.0, A14): son de la persona. Nadie ve ni cierra las sesiones de otra, aunque compartan un
 * espacio de trabajo (también el dueño frente a su equipo).
 */

it('no deja ver ni cerrar las sesiones de otra persona', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $member = $this->addMember($ws, WorkspaceRole::Admin);
    $theirs = UserSession::query()->create([
        'user_id' => $member->id, 'device_type' => 'desktop', 'os' => 'macOS', 'browser' => 'Safari',
        'created_at' => now()->subHour(), 'last_seen_at' => now()->subMinute(),
    ]);
    $this->actingAs($owner);
    $spa = fn () => $this->withHeaders(['Referer' => 'http://localhost/']);

    $ids = array_column($spa()->getJson('/api/me/sessions')->assertOk()->json('sessions'), 'id');
    expect($ids)->not->toContain($theirs->publicId());

    $spa()->deleteJson('/api/me/sessions/'.$theirs->publicId())->assertNotFound();
    $spa()->postJson('/api/me/sessions/close-others')->assertOk()->assertJsonPath('closed', 0);
    expect($theirs->fresh()?->revoked_at)->toBeNull();
});
