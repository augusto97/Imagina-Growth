<?php

use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Mail\InvitationMail;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Support\TeamSeats;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * El límite de personas del plan (`users`, M21) se revisa al invitar (E20 de la revisión de 2026-12): cuentan los
 * miembros y las invitaciones pendientes; el mensaje dice el límite y a quién pedir más. Sin la clave, sin tope.
 */

beforeEach(function () {
    Mail::fake();
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->url = "/api/w/{$this->ws->publicId()}";
    // Tienda · Inicio: 3 personas.
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'tienda_inicio']);
    app(PlanResolver::class)->refresh($this->ws);
});

it('cuenta miembros e invitaciones pendientes y no deja pasar del límite del plan', function () {
    $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($this->owner)->getJson($this->url.'/members')->assertOk()
        ->assertJsonPath('seats.used', 2)->assertJsonPath('seats.limit', 3);

    $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'ana@cafe.co', 'role' => 'agent'])->assertCreated();
    $this->actingAs($this->owner)->getJson($this->url.'/members')->assertJsonPath('seats.used', 3);

    // El cuarto no cabe: el mensaje dice el límite y, al dueño, dónde cambiar el plan.
    $res = $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'luis@cafe.co', 'role' => 'agent'])->assertUnprocessable();
    expect($res->json('errors.email.0'))->toContain('Tu plan permite 3 personas')->toContain('Configuración → Plan');
    Mail::assertQueuedCount(1);

    // Volver a invitar a quien ya tiene una invitación pendiente la reemplaza: no ocupa otro lugar.
    $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'ANA@cafe.co', 'role' => 'viewer'])->assertCreated();
    expect(Invitation::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(1);

    // Una invitación vencida ya no ocupa lugar.
    Invitation::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->update(['expires_at' => now()->subDay()]);
    $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'luis@cafe.co', 'role' => 'agent'])->assertCreated();
});

it('a un administrador le dice que se lo pida al dueño', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, twoFactor: true);
    $this->addMember($this->ws, WorkspaceRole::Agent);

    $res = $this->actingAs($admin)->postJson($this->url.'/invitations', ['email' => 'luis@cafe.co', 'role' => 'agent'])->assertUnprocessable();
    expect($res->json('errors.email.0'))->toContain('pídele al dueño del negocio')->not->toContain('Configuración → Plan');
    Mail::assertNothingQueued();
});

it('sin límite en el plan no hay tope', function () {
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'plataforma']);
    app(PlanResolver::class)->refresh($this->ws);
    foreach (range(1, 4) as $i) {
        $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => "p{$i}@cafe.co", 'role' => 'viewer'])->assertCreated();
    }
    $this->actingAs($this->owner)->getJson($this->url.'/members')->assertJsonPath('seats.used', 5)->assertJsonPath('seats.limit', null);
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => app(TeamSeats::class)->hasRoom($this->ws)))->toBeTrue();
    Mail::assertQueued(InvitationMail::class, 4);
});
