<?php

use App\Domain\Agency\Models\SupportSession;
use Illuminate\Support\Facades\Mail;

/*
 * Soporte de la plataforma (0.44.0, hub/CLAUDE.md §4): una entrada abre solo el negocio elegido y solo para quien
 * entró. No da acceso a otro negocio del mismo cliente ni de otro, ni a otra persona que también administre la
 * plataforma, y lo que se anota queda solo en el registro del negocio donde entró.
 */

beforeEach(function () {
    Mail::fake();
    $this->admin = $this->userWith2fa(['name' => 'Ana Plataforma', 'is_platform_admin' => true]);
    $this->otherAdmin = $this->userWith2fa(['name' => 'Óscar Plataforma', 'is_platform_admin' => true]);
    $this->ownerA = $this->userWith2fa(['name' => 'Laura A']);
    $this->a = $this->workspaceFor($this->ownerA, 'Negocio A');
    // Otro negocio de la misma cuenta y uno de otro cliente.
    $this->a2 = $this->workspaceFor($this->ownerA, 'Negocio A2');
    $this->ownerB = $this->userWith2fa(['name' => 'Bruno B']);
    $this->b = $this->workspaceFor($this->ownerB, 'Negocio B');

    $this->actingAs($this->admin)
        ->postJson("/api/platform/workspaces/{$this->a->publicId()}/support", ['reason' => 'Revisar la conexión de WhatsApp'])
        ->assertCreated();
});

it('la entrada abre solo el negocio elegido', function () {
    $this->actingAs($this->admin)->getJson("/api/w/{$this->a->publicId()}")->assertOk();
    $this->actingAs($this->admin)->getJson("/api/w/{$this->a2->publicId()}")->assertNotFound();
    $this->actingAs($this->admin)->getJson("/api/w/{$this->b->publicId()}")->assertNotFound();
    $this->actingAs($this->admin)->getJson("/api/w/{$this->b->publicId()}/audit-logs")->assertNotFound();

    $ids = collect($this->actingAs($this->admin->fresh() ?? $this->admin)->getJson('/api/me')->assertOk()->json('workspaces'))->pluck('id')->all();
    expect($ids)->toContain($this->a->publicId())->not->toContain($this->a2->publicId(), $this->b->publicId());
});

it('no sirve a otra persona que también administra la plataforma', function () {
    $this->actingAs($this->otherAdmin)->getJson("/api/w/{$this->a->publicId()}")->assertNotFound();
    expect($this->actingAs($this->otherAdmin)->getJson('/api/platform/support')->assertOk()->json('data'))->toBe([]);
    // Tampoco puede cerrar la entrada de otra persona.
    $this->actingAs($this->otherAdmin)->deleteJson("/api/platform/workspaces/{$this->a->publicId()}/support")->assertOk()->assertJsonPath('closed', false);
    $this->actingAs($this->admin)->getJson("/api/w/{$this->a->publicId()}")->assertOk();
});

it('lo que anota queda solo en el registro del negocio donde entró', function () {
    $peopleB = $this->actingAs($this->ownerB)->getJson("/api/w/{$this->b->publicId()}/audit-logs")->assertOk();
    expect(collect($peopleB->json('data'))->pluck('action')->all())->not->toContain('support.platform_entered')
        ->and(collect($peopleB->json('meta.people'))->pluck('id')->all())->not->toContain($this->admin->publicId());

    $session = SupportSession::withoutWorkspaceScope()->where('user_id', $this->admin->id)->sole();
    expect($session->workspace_id)->toBe($this->a->id);
});
