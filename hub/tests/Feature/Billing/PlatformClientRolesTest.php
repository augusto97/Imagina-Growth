<?php

use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * 0.67.1: al crear un cliente desde Plataforma se elige el perfil de la persona (antes siempre entraba como dueña) y
 * desde la ficha del cliente se cambia o se quita su perfil y se anulan invitaciones.
 */

beforeEach(function () {
    Mail::fake();
    $this->admin = $this->userWith2fa(['is_platform_admin' => true]);
});

function roleClientPayload(array $over = []): array
{
    return array_replace_recursive([
        'name' => 'Panadería La Espiga',
        'type' => 'direct',
        'country' => 'CO',
        'plan_id' => null,
        'owner_email' => 'maria@laespiga.co',
        'workspace' => ['name' => 'La Espiga', 'country' => 'CO', 'currency' => 'COP', 'timezone' => 'America/Bogota'],
    ], $over);
}

/** Acepta la invitación pendiente de ese correo y devuelve a la persona. */
function acceptClientInvitation(object $test, string $email): User
{
    $invitation = Invitation::withoutWorkspaceScope()->where('email', $email)->whereNull('accepted_at')->sole();
    $token = 'tok-'.bin2hex(random_bytes(20));
    $invitation->forceFill(['token_hash' => hash('sha256', $token)])->save();
    $user = User::query()->where('email', $email)->first() ?? $test->userWith2fa(['email' => $email]);
    $test->actingAs($user)->postJson('/api/invitations/'.$token.'/accept')->assertOk();

    return $user->fresh();
}

it('sin elegir perfil, la persona entra como administradora, nunca como dueña', function () {
    $res = $this->actingAs($this->admin)->postJson('/api/platform/accounts', roleClientPayload())->assertCreated();
    expect($res->json('account.workspaces.0.invitations.0.role'))->toBe('admin');
});

it('entra con el perfil elegido y solo ve su negocio: sin plan ni Plataforma ni agencia', function () {
    $this->actingAs($this->admin)->postJson('/api/platform/accounts', roleClientPayload(['role' => 'agent']))->assertCreated();
    $maria = acceptClientInvitation($this, 'maria@laespiga.co');
    $ws = Workspace::query()->where('name', 'La Espiga')->sole();

    expect($ws->users()->whereKey($maria->id)->first()?->pivot?->getAttribute('role'))->toBe('agent')
        ->and((bool) $maria->fresh()->getAttributes()['is_platform_admin'])->toBeFalse()
        ->and($maria->accounts()->count())->toBe(0);

    $me = $this->actingAs($maria)->getJson('/api/me')->assertOk();
    expect($me->json('user.is_platform_admin'))->toBeFalse();
    $this->actingAs($maria)->getJson('/api/platform/overview')->assertForbidden();
    $this->actingAs($maria)->postJson('/api/platform/accounts', roleClientPayload(['name' => 'Otra']))->assertForbidden();
});

it('una agencia solo se crea con dueño o administrador, y el administrador queda como equipo de la agencia', function () {
    $this->actingAs($this->admin)->postJson('/api/platform/accounts', roleClientPayload(['type' => 'agency', 'role' => 'marketing']))
        ->assertUnprocessable()->assertJsonValidationErrors('role');

    $this->actingAs($this->admin)->postJson('/api/platform/accounts', roleClientPayload(['type' => 'agency', 'name' => 'Agencia Sur', 'role' => 'admin']))->assertCreated();
    $invitation = Invitation::withoutWorkspaceScope()->where('email', 'maria@laespiga.co')->sole();
    expect($invitation->role)->toBe(WorkspaceRole::Admin)->and($invitation->getAttribute('account_role'))->toBe('agency_member');
});

it('al agregar un negocio también se elige el perfil (administrador sin elegir)', function () {
    $id = (string) $this->actingAs($this->admin)->postJson('/api/platform/accounts', roleClientPayload())->assertCreated()->json('account.id');
    $ws = ['country' => 'CO', 'currency' => 'COP', 'timezone' => 'America/Bogota'];
    $res = $this->actingAs($this->admin)->postJson("/api/platform/accounts/{$id}/workspaces", $ws + ['name' => 'Sede 2', 'owner_email' => 'luis@laespiga.co', 'role' => 'viewer'])->assertCreated();
    $res2 = $this->actingAs($this->admin)->postJson("/api/platform/accounts/{$id}/workspaces", $ws + ['name' => 'Sede 3', 'owner_email' => 'ana@laespiga.co'])->assertCreated();

    $roles = collect($res2->json('account.workspaces'))->flatMap(fn ($w) => $w['invitations'])->pluck('role', 'email');
    expect($roles['luis@laespiga.co'])->toBe('viewer')->and($roles['ana@laespiga.co'])->toBe('admin');
    $this->actingAs($this->admin)->postJson("/api/platform/accounts/{$id}/workspaces", $ws + ['name' => 'Sede 4', 'owner_email' => 'x@laespiga.co', 'role' => 'superadmin'])
        ->assertUnprocessable()->assertJsonValidationErrors('role');
    expect($res->json('account.workspaces'))->toHaveCount(2);
});

it('Plataforma le cambia el perfil a quien quedó como dueño, aunque sea el único, y lo deja en el registro', function () {
    $res = $this->actingAs($this->admin)->postJson('/api/platform/accounts', roleClientPayload(['role' => 'owner']))->assertCreated();
    $id = (string) $res->json('account.id');
    $wsId = (string) $res->json('account.workspaces.0.id');
    $maria = acceptClientInvitation($this, 'maria@laespiga.co');

    $this->actingAs($this->admin)->putJson("/api/platform/accounts/{$id}/members/{$maria->publicId()}", ['workspace_id' => $wsId, 'role' => 'admin'])
        ->assertOk()->assertJsonPath('account.workspaces.0.members.0.role', 'admin');
    $ws = Workspace::findByPublicId($wsId);
    expect($ws->users()->whereKey($maria->id)->first()?->pivot?->getAttribute('role'))->toBe('admin');
    $log = DB::table('audit_logs')->where('action', 'member.role_changed')->where('user_id', $this->admin->id)->sole();
    expect(json_decode((string) $log->changes, true))->toMatchArray(['from' => 'owner', 'to' => 'admin', 'by' => 'platform']);

    // Sin ningún dueño hace sus veces con el plan (0.81.0); con otra persona como dueña, ya como administradora, no lo gestiona.
    $this->actingAs($maria)->getJson('/api/w/'.$wsId.'/billing')->assertOk()->assertJsonPath('can_manage_billing', true);
    $ws->users()->attach($this->userWith2fa()->id, ['role' => 'owner']);
    $this->actingAs($maria)->postJson('/api/w/'.$wsId.'/billing/plan-request', ['plan_id' => 'tienda_inicio'])->assertForbidden();
});

it('Plataforma saca a una persona del negocio y anula una invitación pendiente', function () {
    $res = $this->actingAs($this->admin)->postJson('/api/platform/accounts', roleClientPayload(['role' => 'owner']))->assertCreated();
    $id = (string) $res->json('account.id');
    $wsId = (string) $res->json('account.workspaces.0.id');
    $maria = acceptClientInvitation($this, 'maria@laespiga.co');
    $this->actingAs($this->admin)->postJson("/api/platform/accounts/{$id}/invitations", ['workspace_id' => $wsId, 'email' => 'pedro@laespiga.co', 'role' => 'owner'])->assertCreated();
    $pending = Invitation::withoutWorkspaceScope()->where('email', 'pedro@laespiga.co')->sole();

    $this->actingAs($this->admin)->deleteJson("/api/platform/accounts/{$id}/invitations/{$pending->publicId()}")->assertOk()
        ->assertJsonCount(0, 'account.workspaces.0.invitations');
    expect(Invitation::withoutWorkspaceScope()->whereKey($pending->id)->exists())->toBeFalse();

    $this->actingAs($this->admin)->deleteJson("/api/platform/accounts/{$id}/members/{$maria->publicId()}?workspace_id={$wsId}")->assertOk()
        ->assertJsonCount(0, 'account.workspaces.0.members');
    $this->actingAs($maria)->getJson('/api/w/'.$wsId.'/members')->assertNotFound();
});

it('en una agencia, el perfil de la cuenta sigue al del negocio', function () {
    $res = $this->actingAs($this->admin)->postJson('/api/platform/accounts', roleClientPayload(['type' => 'agency', 'name' => 'Agencia Sur', 'role' => 'owner']))->assertCreated();
    $id = (string) $res->json('account.id');
    $wsId = (string) $res->json('account.workspaces.0.id');
    $maria = acceptClientInvitation($this, 'maria@laespiga.co');
    $account = Account::findByPublicId($id);
    $accountRole = fn () => $maria->accounts()->whereKey($account->id)->first()?->pivot?->getAttribute('role');
    expect($accountRole())->toBe('agency_owner');

    $this->actingAs($this->admin)->putJson("/api/platform/accounts/{$id}/members/{$maria->publicId()}", ['workspace_id' => $wsId, 'role' => 'admin'])->assertOk();
    expect($accountRole())->toBe('agency_member');
    $this->actingAs($this->admin)->putJson("/api/platform/accounts/{$id}/members/{$maria->publicId()}", ['workspace_id' => $wsId, 'role' => 'viewer'])->assertOk();
    expect($accountRole())->toBeNull();
});

it('no toca personas ni invitaciones de otro cliente', function () {
    $a = $this->actingAs($this->admin)->postJson('/api/platform/accounts', roleClientPayload(['role' => 'owner']))->assertCreated();
    $b = $this->actingAs($this->admin)->postJson('/api/platform/accounts', roleClientPayload(['name' => 'Otro', 'owner_email' => 'otro@otro.co', 'workspace' => ['name' => 'Otro']]))->assertCreated();
    $maria = acceptClientInvitation($this, 'maria@laespiga.co');
    $idB = (string) $b->json('account.id');
    $wsA = (string) $a->json('account.workspaces.0.id');
    $wsB = (string) $b->json('account.workspaces.0.id');
    $pendingB = Invitation::withoutWorkspaceScope()->where('email', 'otro@otro.co')->sole();

    // Con la cuenta B no se llega a la persona ni al negocio de A.
    $this->actingAs($this->admin)->putJson("/api/platform/accounts/{$idB}/members/{$maria->publicId()}", ['workspace_id' => $wsA, 'role' => 'viewer'])->assertNotFound();
    $this->actingAs($this->admin)->putJson("/api/platform/accounts/{$idB}/members/{$maria->publicId()}", ['workspace_id' => $wsB, 'role' => 'viewer'])->assertNotFound();
    $this->actingAs($this->admin)->deleteJson('/api/platform/accounts/'.$a->json('account.id').'/invitations/'.$pendingB->publicId())->assertNotFound();
    expect(Workspace::findByPublicId($wsA)->users()->whereKey($maria->id)->first()?->pivot?->getAttribute('role'))->toBe('owner')
        ->and(Invitation::withoutWorkspaceScope()->whereKey($pendingB->id)->exists())->toBeTrue();
});

it('la agencia también elige el perfil al crear un cliente (administrador sin elegir)', function () {
    $agency = Account::query()->create(['type' => 'agency', 'name' => 'Imagina La Web', 'country' => 'CO', 'status' => 'active']);
    $staff = $this->userWith2fa();
    $staff->accounts()->attach($agency->id, ['role' => 'agency_member']);
    $home = Workspace::query()->create(['account_id' => $agency->id, 'name' => 'Casa', 'slug' => 'casa', 'status' => 'active']);
    $home->users()->attach($staff->id, ['role' => 'owner']);
    $body = ['account_id' => $agency->publicId(), 'country' => 'CO', 'currency' => 'COP', 'timezone' => 'America/Bogota'];

    $this->actingAs($staff)->postJson('/api/w/'.$home->publicId().'/agency/clients', $body + ['name' => 'Café Uno', 'invite_email' => 'uno@cafe.co'])->assertCreated();
    $this->actingAs($staff)->postJson('/api/w/'.$home->publicId().'/agency/clients', $body + ['name' => 'Café Dos', 'invite_email' => 'dos@cafe.co', 'invite_role' => 'agent'])->assertCreated();

    expect(Invitation::withoutWorkspaceScope()->where('email', 'uno@cafe.co')->sole()->role)->toBe(WorkspaceRole::Admin)
        ->and(Invitation::withoutWorkspaceScope()->where('email', 'dos@cafe.co')->sole()->role)->toBe(WorkspaceRole::Agent);
});
