<?php

use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\Mail;

/*
 * Cuenta para el revisor de Meta o Google (0.44.1, hub/CLAUDE.md §4; prueba de aislamiento de la 0.67.0): quitar la
 * verificación en dos pasos a esa persona no le abre ningún otro negocio, no le quita la 2FA a nadie más del mismo
 * negocio y no le da nada de la plataforma.
 */

beforeEach(function () {
    Mail::fake();
    $this->admin = $this->userWith2fa(['name' => 'Ana Plataforma', 'is_platform_admin' => true]);
    $this->reviewer = User::factory()->create(['name' => 'Revisor Meta']);
    $this->demo = $this->workspaceFor($this->reviewer, 'Tienda de demostración');
    $this->ownerB = $this->userWith2fa(['name' => 'Bruno B']);
    $this->b = $this->workspaceFor($this->ownerB, 'Negocio B');

    $this->actingAs($this->admin)
        ->putJson("/api/platform/users/{$this->reviewer->publicId()}/review-access", ['days' => 14])
        ->assertOk();
    $this->reviewer = $this->reviewer->fresh();
});

it('el revisor solo ve el negocio de demostración', function () {
    $this->actingAs($this->reviewer)->getJson("/api/w/{$this->demo->publicId()}")->assertOk();
    $this->actingAs($this->reviewer)->getJson("/api/w/{$this->b->publicId()}")->assertNotFound();
    $this->actingAs($this->reviewer)->getJson("/api/w/{$this->b->publicId()}/contacts")->assertNotFound();

    $ids = collect($this->actingAs($this->reviewer)->getJson('/api/me')->assertOk()->json('workspaces'))->pluck('id')->all();
    expect($ids)->toBe([$this->demo->publicId()]);
});

it('la excepción es de esa persona: otro miembro del negocio sin 2FA sigue sin entrar', function () {
    $other = User::factory()->create(['name' => 'Otra persona']);
    $this->demo->users()->attach($other->id, ['role' => WorkspaceRole::Admin->value]);

    $this->actingAs($other)->getJson("/api/w/{$this->demo->publicId()}")
        ->assertForbidden()
        ->assertJsonPath('error', 'two_factor_required');
});

it('no le abre la plataforma ni los datos de los demás clientes', function () {
    $this->actingAs($this->reviewer)->getJson('/api/platform/overview')->assertForbidden();
    $this->actingAs($this->reviewer)
        ->putJson("/api/platform/users/{$this->reviewer->publicId()}/review-access", ['days' => 30])
        ->assertForbidden();
    $this->actingAs($this->reviewer)
        ->postJson("/api/platform/workspaces/{$this->b->publicId()}/support", ['reason' => 'Mirar otro negocio'])
        ->assertForbidden();
});
