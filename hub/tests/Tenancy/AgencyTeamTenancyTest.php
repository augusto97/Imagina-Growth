<?php

use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Workspaces\Actions\InviteToWorkspace;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Invitation;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Agency\AgencyWorld;

/*
 * Agencia → Equipo (0.87.0) es de cada agencia: nadie ve, da, cambia ni quita el acceso a los clientes de otra, tampoco mandando sus IDs, y
 * a quien trabaja con dos agencias, salir de una no le cambia nada en la otra.
 */

beforeEach(function () {
    Mail::fake();
    $this->w = AgencyWorld::make($this);
    $this->role = fn (string $account, string $user): ?string => DB::table('account_user')->where('account_id', $account)->where('user_id', $user)->value('role');
});

it('cada agencia ve solo a su gente y sus invitaciones', function () {
    $w = $this->w;
    app(InviteToWorkspace::class)->handle($w->a, $w->owner, 'nora@imagina.co', WorkspaceRole::Admin, AccountRole::AgencyMember);
    app(InviteToWorkspace::class)->handle($w->c, $w->foreignOwner, 'omar@otra.mx', WorkspaceRole::Admin, AccountRole::AgencyMember);

    $mine = $this->actingAs($w->owner)->getJson($w->api($w->a, 'agency/team'))->assertOk();
    expect($mine->json('accounts'))->toHaveCount(1)->and($mine->json('accounts.0.people'))->toHaveCount(2)->and($mine->json('accounts.0.businesses'))->toBe(2)
        ->and(array_column($mine->json('accounts.0.invitations'), 'email'))->toBe(['nora@imagina.co'])
        ->and($mine->getContent())->not->toContain('Otra Agencia')->not->toContain('Tienda Ajena')->not->toContain($w->foreignOwner->publicId());
    $theirs = $this->actingAs($w->foreignOwner)->getJson($w->api($w->c, 'agency/team'))->assertOk();
    expect($theirs->json('accounts.0.people'))->toHaveCount(1)->and(array_column($theirs->json('accounts.0.invitations'), 'email'))->toBe(['omar@otra.mx']);
    // Y quien es del equipo de un cliente no entra a esta pantalla, ni siquiera siendo su dueño.
    $this->actingAs($w->clientOwnerA)->getJson($w->api($w->a, 'agency/team'))->assertForbidden();
    $this->actingAs($w->foreignOwner)->getJson($w->api($w->a, 'agency/team'))->assertNotFound();
});

it('con los IDs de otra agencia no se da, cambia ni quita nada', function () {
    $w = $this->w;
    $invitation = app(InviteToWorkspace::class)->handle($w->a, $w->owner, 'nora@imagina.co', WorkspaceRole::Admin, AccountRole::AgencyMember)->invitation;
    $go = fn (string $method, string $path, array $body) => $this->actingAs($w->foreignOwner)->json($method, $w->api($w->c, 'agency/team'.$path), $body);
    foreach ([$w->agency, $w->foreign] as $account) { // la cuenta de la otra agencia, o la suya con gente de la otra
        $body = ['account_id' => $account->publicId()];
        $go('PATCH', '/'.$w->member->publicId(), $body + ['role' => 'owner'])->assertNotFound();
        $go('POST', '/'.$w->member->publicId().'/keep', $body)->assertNotFound();
        $go('DELETE', '/'.$w->member->publicId(), $body + ['teams' => true])->assertNotFound();
    }
    $go('POST', '', ['account_id' => $w->agency->publicId(), 'email' => $w->foreignOwner->email, 'role' => 'owner'])->assertNotFound();
    $go('POST', '/invitations/'.$invitation->publicId().'/resend', [])->assertNotFound();
    $go('DELETE', '/invitations/'.$invitation->publicId(), [])->assertNotFound();
    expect(($this->role)($w->agency->id, $w->member->id))->toBe('agency_member')->and(($this->role)($w->agency->id, $w->foreignOwner->id))->toBeNull()
        ->and(($this->role)($w->foreign->id, $w->member->id))->toBeNull()->and(Invitation::withoutWorkspaceScope()->whereKey($invitation->id)->exists())->toBeTrue();
});

it('un correo de otra agencia se trata como uno cualquiera: no dice que tiene cuenta', function () {
    $w = $this->w;
    $go = fn (string $email) => $this->actingAs($w->owner)->postJson($w->api($w->a, 'agency/team'), ['account_id' => $w->agency->publicId(), 'email' => $email, 'role' => 'member']);
    expect($go($w->foreignOwner->email)->assertUnprocessable()->json())->toBe($go('nadie@ejemplo.co')->assertUnprocessable()->json());
});

it('a quien está en dos agencias, salir de una no le cambia nada en la otra', function () {
    $w = $this->w;
    $w->foreign->users()->attach($w->member->id, ['role' => 'agency_owner']);
    foreach ([$w->a, $w->c] as $ws) {
        app(CurrentWorkspace::class)->run($ws, fn () => PushSubscription::query()->create(['workspace_id' => $ws->id, 'user_id' => $w->member->id, 'endpoint' => 'https://push.test/'.$ws->id, 'endpoint_hash' => hash('sha256', $ws->id), 'keys' => ['p256dh' => 'x', 'auth' => 'y']]));
    }
    $this->actingAs($w->member)->getJson($w->api($w->c))->assertOk();
    $both = $this->getJson($w->api($w->a, 'agency/team'))->assertOk();
    expect(array_column($both->json('accounts'), 'name'))->toBe(['Imagina La Web', 'Otra Agencia'])->and(array_column($both->json('accounts'), 'can_manage'))->toBe([false, true]);

    $this->actingAs($w->owner)->deleteJson($w->api($w->a, 'agency/team/'.$w->member->publicId()), ['account_id' => $w->agency->publicId(), 'teams' => true])->assertOk();
    expect(($this->role)($w->agency->id, $w->member->id))->toBeNull()->and(($this->role)($w->foreign->id, $w->member->id))->toBe('agency_owner')
        ->and(PushSubscription::withoutWorkspaceScope()->pluck('workspace_id')->all())->toBe([$w->c->id])
        ->and(DB::table('support_sessions')->where('workspace_id', $w->c->id)->whereNotNull('closed_at')->count())->toBe(0);
    $this->actingAs($w->member->fresh())->getJson($w->api($w->a))->assertNotFound();
    $this->actingAs($w->member->fresh())->getJson($w->api($w->c))->assertOk();
});

it('«Equipo» de un negocio nombra otros equipos solo de la misma agencia', function () {
    $w = $this->w;
    $w->a->users()->attach($w->member->id, ['role' => 'agent']);
    $w->b->users()->attach($w->member->id, ['role' => 'agent']);
    $w->c->users()->attach($w->member->id, ['role' => 'agent']);
    $row = collect($this->actingAs($w->owner)->getJson($w->api($w->a, 'members'))->assertOk()->json('members'))->firstWhere('id', $w->member->publicId());
    expect($row['also_in'])->toBe(['Café Sierra']);
});
