<?php

use App\Domain\Agency\Alerts\AgencyPeople;
use App\Domain\Agency\Models\SupportSession;
use App\Domain\Api\Models\ApiClient;
use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Workspaces\Actions\ChangeAgencyTeam;
use App\Domain\Workspaces\Actions\ChangeMemberRole;
use App\Domain\Workspaces\Actions\InviteToWorkspace;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Jobs\ReleaseAgencyMember;
use App\Domain\Workspaces\Mail\InvitationMail;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\AuditActions;
use App\Domain\Workspaces\Support\TeamMembership;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Agency\AgencyWorld;

require_once __DIR__.'/../Api/ApiHelpers.php';
require_once __DIR__.'/../Mcp/McpOAuthHelpers.php';

/*
 * Quién entra a los negocios de todos los clientes de una agencia (0.87.0, modulos.md M01 y M22). Hasta la 0.86.0, a quien se quitaba en
 * «Equipo» le quedaba ese acceso: seguía entrando a todos los clientes, también al negocio del que la habían quitado, y nadie lo podía
 * cambiar desde la agencia.
 */

beforeEach(function () {
    Mail::fake();
    $this->w = AgencyWorld::make($this);
    // El negocio propio de la agencia: el primero de su cuenta. Ana es su dueña y Beto trabaja ahí.
    $own = $this->workspaceFor($this->w->owner, 'Imagina La Web');
    $old = $own->account_id;
    $own->forceFill(['account_id' => $this->w->agency->id, 'created_at' => now()->subYear()])->save();
    DB::table('accounts')->where('id', $old)->delete();
    $this->own = $own->refresh();
    $this->own->users()->attach($this->w->member->id, ['role' => 'admin']);
});

/** El perfil de esa persona en la agencia, o null si no entra. */
function agteRole(object $test, User $who): ?string
{
    return DB::table('account_user')->where('account_id', $test->w->agency->id)->where('user_id', $who->id)->value('role');
}

it('a quien se quita en «Equipo» con el acceso a los clientes ya no le abre ninguna puerta', function () {
    $w = $this->w;
    apiEntitlements(perMinute: 300);
    mcpOAuthKeys();
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.app_id' => 'a']);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
    $channel = fn (Workspace $ws) => $this->actingAs($w->member)->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-workspace.'.$ws->publicId().'.inbox']);

    // Beto trabaja en la agencia, abre a un cliente y conecta su Claude con otro.
    $this->actingAs($w->member)->getJson($w->api($w->a))->assertOk()->assertJsonPath('role', 'admin');
    $channel($w->a)->assertOk();
    $claude = mcpRegister($this);
    $token = (string) mcpExchange($this, $claude, mcpCode(mcpApprove($this, $claude, $w->b->publicId())))->assertOk()->json('access_token');
    $this->postJson('/api/mcp', mcpInit(), apiHeaders($token))->assertOk();

    $this->actingAs($w->owner)->deleteJson($w->api($this->own, 'members/'.$w->member->publicId()), ['agency' => true])->assertOk()->assertJsonPath('agency', null);

    expect(agteRole($this, $w->member))->toBeNull();
    $me = $this->actingAs($w->member->fresh())->getJson('/api/me')->assertOk();
    expect($me->json('workspaces'))->toBe([]);
    foreach ([$this->own, $w->a, $w->b] as $ws) {
        $this->actingAs($w->member->fresh())->getJson($w->api($ws))->assertNotFound();
        $channel($ws)->assertForbidden();
    }
    $this->actingAs($w->member->fresh())->getJson($w->api($w->a, 'agency/overview'))->assertNotFound();
    $this->postJson('/api/mcp', mcpInit(), apiHeaders($token))->assertUnauthorized();
    expect(ApiClient::withoutWorkspaceScope()->where('user_id', $w->member->id)->whereNull('revoked_at')->count())->toBe(0);
});

/** Quita a alguien en «Equipo» de un negocio. */
function agteKick(object $test, User $by, Workspace $ws, User $who, array $body = []): TestResponse
{
    return $test->actingAs($by)->deleteJson($test->w->api($ws, 'members/'.$who->publicId()), $body);
}

/** Cuántas veces quedó esa acción en el registro y la última. */
function agteAudit(string $action): ?object
{
    return DB::table('audit_logs')->where('action', $action)->orderByDesc('id')->first();
}

function agteRemoved(object $test): array
{
    return array_keys(AgencyPeople::gone($test->w->agency->id));
}

it('sin la casilla, sale del equipo y la respuesta dice que sigue entrando por la agencia', function () {
    $w = $this->w;
    agteKick($this, $w->owner, $this->own, $w->member, ['agency' => false])->assertOk()->assertExactJson(['ok' => true, 'agency' => 'member']);

    expect(agteRole($this, $w->member))->toBe('agency_member')->and($this->own->users()->whereKey($w->member->id)->exists())->toBeFalse();
    $this->actingAs($w->member)->getJson($w->api($w->a))->assertOk()->assertJsonPath('role', 'admin');
    // Fue una decisión: no queda señalado como alguien que salió y le siguen llegando los avisos de los clientes.
    expect(agteRemoved($this))->toBe([])->and(collect(AgencyPeople::of($w->agency->id))->pluck('id'))->toContain($w->member->id)
        ->and(agteAudit('account.member_kept')?->workspace_id)->toBe($this->own->id);
});

it('una pantalla abierta desde antes de actualizar quita del equipo, como hacía, y queda señalado', function () {
    $w = $this->w;
    agteKick($this, $w->owner, $this->own, $w->member)->assertOk()->assertExactJson(['ok' => true, 'agency' => 'member']);
    expect(agteRole($this, $w->member))->toBe('agency_member')->and(agteRemoved($this))->toBe([$w->member->id])->and(agteAudit('account.member_kept'))->toBeNull();

    // «Equipo» se lo cuenta al dueño de la agencia, que decide en Agencia → Equipo; a los demás no.
    $review = fn (User $who, Workspace $ws) => $this->actingAs($who)->getJson($w->api($ws, 'members'))->assertOk()->json('agency.review');
    expect($review($w->owner, $this->own))->toBe(1)->and($review($w->owner, $w->a))->toBe(1)->and($review($w->clientOwnerA, $w->a))->toBe(0);
    app(ChangeAgencyTeam::class)->remove($w->agency, $w->member, $w->owner);
    expect($review($w->owner, $this->own))->toBe(0);
});

it('el dueño de un cliente lo saca de su equipo, pero no lo puede sacar de la agencia', function () {
    $w = $this->w;
    $w->a->users()->attach($w->member->id, ['role' => 'agent']);
    // Pedirlo a mano no quita nada: ni de la agencia ni del equipo.
    agteKick($this, $w->clientOwnerA, $w->a, $w->member, ['agency' => true])->assertForbidden();
    expect(agteRole($this, $w->member))->toBe('agency_member')->and($w->a->users()->whereKey($w->member->id)->exists())->toBeTrue();

    agteKick($this, $w->clientOwnerA, $w->a, $w->member, ['agency' => false])->assertOk()->assertJsonPath('agency', 'member');
    expect($w->a->users()->whereKey($w->member->id)->exists())->toBeFalse()->and(agteAudit('account.member_kept'))->toBeNull();
    $this->actingAs($w->member)->getJson($w->api($w->a))->assertOk()->assertJsonPath('role', 'admin');
});

it('alguien del equipo de la agencia que administra ese negocio tampoco saca a nadie de la agencia', function () {
    $w = $this->w;
    $otro = $this->userWith2fa(['name' => 'Diego Díaz']);
    $w->agency->users()->attach($otro->id, ['role' => 'agency_member']);
    $this->own->users()->attach($otro->id, ['role' => 'agent']);
    agteKick($this, $w->member, $this->own, $otro, ['agency' => true])->assertForbidden();
    expect(agteRole($this, $otro))->toBe('agency_member')->and($this->own->users()->whereKey($otro->id)->exists())->toBeTrue();
});

it('a quien no es de la agencia se le quita como siempre, venga o no la casilla', function () {
    $w = $this->w;
    $ventas = $this->addMember($this->own, WorkspaceRole::Agent);
    agteKick($this, $w->owner, $this->own, $ventas, ['agency' => true])->assertOk()->assertExactJson(['ok' => true, 'agency' => null]);
    expect(agteAudit('account.member_removed'))->toBeNull()->and(agteAudit('member.removed')?->subject_id)->toBe($ventas->id);
});

it('«Equipo» dice quién entra a todos los clientes, a quien administra el equipo', function () {
    $w = $this->w;
    $w->a->users()->attach($w->member->id, ['role' => 'agent']);
    $row = fn (array $json, User $who): array => collect($json['members'])->firstWhere('id', $who->publicId());

    $own = $this->actingAs($w->owner)->getJson($w->api($this->own, 'members'))->assertOk()->json();
    expect($own['agency'])->toBe(['name' => 'Imagina La Web', 'owners' => ['Ana Agencia'], 'can_remove' => true, 'review' => 0])
        ->and($row($own, $w->owner)['agency'])->toBe('owner')
        ->and($row($own, $w->member))->toMatchArray(['agency' => 'member', 'also_in' => ['Pinturas La 14']]);

    // El dueño de un cliente ve quién entra por la agencia y a quién pedírselo; nunca de qué otros negocios es.
    $client = $this->actingAs($w->clientOwnerA)->getJson($w->api($w->a, 'members'))->assertOk()->json();
    expect($client['agency'])->toBe(['name' => 'Imagina La Web', 'owners' => ['Ana Agencia'], 'can_remove' => false, 'review' => 0])
        ->and($row($client, $w->member))->toMatchArray(['agency' => 'member', 'also_in' => []])
        ->and($row($client, $w->clientOwnerA)['agency'])->toBeNull()
        ->and(json_encode($client))->not->toContain('Imagina La Web","role')->not->toContain('Café Sierra');

    // Quien no administra el equipo no lo ve, y en un negocio que no es de una agencia no hay nada que decir.
    $agent = $this->addMember($w->a, WorkspaceRole::Agent);
    $plain = $this->actingAs($agent)->getJson($w->api($w->a, 'members'))->assertOk()->json();
    expect($plain['agency'])->toBeNull()->and($row($plain, $w->member)['agency'])->toBeNull();
    $solo = $this->workspaceFor($this->userWith2fa());
    expect($this->actingAs($solo->users()->first())->getJson($w->api($solo, 'members'))->assertOk()->json('agency'))->toBeNull();
});

it('cambiarle el rol en un negocio no toca la agencia', function () {
    $w = $this->w;
    $this->actingAs($w->owner)->patchJson($w->api($this->own, 'members/'.$w->member->publicId()), ['role' => 'agent'])->assertOk();
    expect(agteRole($this, $w->member))->toBe('agency_member');
    $this->actingAs($w->member)->getJson($w->api($this->own))->assertJsonPath('role', 'agent');
    $this->actingAs($w->member)->getJson($w->api($w->a))->assertJsonPath('role', 'admin');
});

it('quitar el acceso se lleva sus avisos y sus entradas de soporte de donde no es del equipo', function () {
    $w = $this->w;
    $w->b->users()->attach($w->member->id, ['role' => 'agent']);
    foreach ([$w->a, $w->b] as $ws) {
        app(CurrentWorkspace::class)->run($ws, fn () => PushSubscription::query()->create(['workspace_id' => $ws->id, 'user_id' => $w->member->id, 'endpoint' => 'https://push.test/'.$ws->id, 'endpoint_hash' => hash('sha256', $ws->id), 'keys' => ['p256dh' => 'x', 'auth' => 'y']]));
    }
    $old = SupportSession::withoutWorkspaceScope()->create(['workspace_id' => $w->a->id, 'user_id' => $w->member->id, 'reason' => 'Ayer', 'started_at' => now()->subDay(), 'ended_at' => now()->subDay()]);
    $this->actingAs($w->member)->getJson($w->api($w->a))->assertOk();
    $open = SupportSession::withoutWorkspaceScope()->where('user_id', $w->member->id)->whereKeyNot($old->id)->sole();
    expect($open->closed_at)->toBeNull();

    $this->actingAs($w->owner)->deleteJson($w->api($this->own, 'agency/team/'.$w->member->publicId()), ['account_id' => $w->agency->publicId()])->assertOk();
    expect(PushSubscription::withoutWorkspaceScope()->where('user_id', $w->member->id)->pluck('workspace_id')->all())->toBe([$w->b->id])
        ->and($open->refresh()->closed_at)->not->toBeNull()->and($old->refresh()->closed_at)->toBeNull();

    // Si vuelve, entrar queda como una entrada nueva y no como la que se cerró.
    app(ChangeAgencyTeam::class)->give($w->agency, $w->member, AccountRole::AgencyMember, $w->owner);
    $this->actingAs($w->member)->getJson($w->api($w->a))->assertOk();
    expect(SupportSession::withoutWorkspaceScope()->where('user_id', $w->member->id)->whereNull('closed_at')->whereKeyNot($old->id)->count())->toBe(1);
});

it('lo que quedó a su nombre en un cliente donde no es del equipo sale también, y donde sí es del equipo sigue', function () {
    $w = $this->w;
    $w->b->users()->attach($w->member->id, ['role' => 'agent']);
    $mine = [];
    foreach ([$w->a, $w->b] as $ws) {
        $mine[$ws->id] = app(CurrentWorkspace::class)->run($ws, fn () => [
            BookingStaff::query()->create(['workspace_id' => $ws->id, 'name' => 'Beto', 'email' => $w->member->email, 'active' => true]),
            InboxTeam::query()->create(['workspace_id' => $ws->id, 'name' => 'Ventas', 'member_ids' => [$w->member->id, $w->owner->id]]),
        ]);
    }
    app(ChangeAgencyTeam::class)->remove($w->agency, $w->member, $w->owner);
    expect($mine[$w->a->id][0]->refresh()->active)->toBeFalse()->and($mine[$w->a->id][1]->refresh()->members())->toBe([$w->owner->id])
        ->and($mine[$w->b->id][0]->refresh()->active)->toBeTrue()->and($mine[$w->b->id][1]->refresh()->members())->toBe([$w->member->id, $w->owner->id]);

    // Si volvió antes de que corriera, no se le quita nada.
    app(ChangeAgencyTeam::class)->give($w->agency, $w->member, AccountRole::AgencyMember, $w->owner);
    $mine[$w->a->id][0]->forceFill(['active' => true])->save();
    ReleaseAgencyMember::dispatchSync($w->agency->id, $w->member->id);
    expect($mine[$w->a->id][0]->refresh()->active)->toBeTrue();
});

it('un aviso escrito a mano con su correo deja de salirle, en todos los clientes donde no es del equipo', function () {
    $w = $this->w;
    $w->b->users()->attach($w->member->id, ['role' => 'agent']);
    $left = fn (Workspace $ws) => app(CurrentWorkspace::class)->run($ws, fn () => TeamMembership::withoutFormer($ws->id, [mb_strtoupper($w->member->email), 'contadora@afuera.co']));
    expect($left($w->a))->toHaveCount(2);
    app(ChangeAgencyTeam::class)->remove($w->agency, $w->member, $w->owner);
    expect($left($w->a))->toBe(['contadora@afuera.co'])->and($left($w->b))->toHaveCount(2)->and($left($w->c))->toHaveCount(2);
    // Si vuelve a la agencia, también vuelve a ese correo.
    app(ChangeAgencyTeam::class)->give($w->agency, $w->member, AccountRole::AgencyMember, $w->owner);
    expect($left($w->a))->toHaveCount(2);
});

it('un enlace de invitación viejo no le devuelve el acceso a quien se lo quitaron', function () {
    $w = $this->w;
    $issued = app(InviteToWorkspace::class)->handle($w->a, $w->owner, $w->member->email, WorkspaceRole::Admin, AccountRole::AgencyOwner);
    $plain = app(InviteToWorkspace::class)->handle($w->b, $w->owner, $w->member->email, WorkspaceRole::Agent);
    app(ChangeAgencyTeam::class)->remove($w->agency, $w->member, $w->owner);

    $this->actingAs($w->member)->postJson('/api/invitations/'.basename($issued->url).'/accept')->assertUnprocessable();
    expect(agteRole($this, $w->member))->toBeNull();
    // La del equipo de un negocio, sin el acceso a los clientes, sigue en pie: es otra decisión.
    $this->actingAs($w->member)->postJson('/api/invitations/'.basename($plain->url).'/accept')->assertOk();
    expect(agteRole($this, $w->member))->toBeNull();
});

it('las invitaciones que mandó para entrar a los clientes se cancelan con su salida; las de otros, no', function () {
    $w = $this->w;
    $otra = $this->addMember($this->own, WorkspaceRole::Owner, twoFactor: true);
    $w->agency->users()->attach($otra->id, ['role' => 'agency_owner']);
    $sent = app(InviteToWorkspace::class)->handle($this->own, $otra, 'nora@imagina.co', WorkspaceRole::Admin, AccountRole::AgencyOwner);
    app(InviteToWorkspace::class)->handle($this->own, $w->owner, 'omar@imagina.co', WorkspaceRole::Admin, AccountRole::AgencyMember);
    app(InviteToWorkspace::class)->handle($this->own, $otra, 'pedro@imagina.co', WorkspaceRole::Agent);
    // La confirmación lo dice antes: cada invitación trae quién la mandó.
    expect(array_column(agteList($this, $w->owner)['invitations'], 'by', 'email'))->toEqual(['nora@imagina.co' => $otra->publicId(), 'omar@imagina.co' => $w->owner->publicId()]);

    app(ChangeAgencyTeam::class)->remove($w->agency, $otra, $w->owner);
    expect(Invitation::withoutWorkspaceScope()->orderBy('email')->pluck('email')->all())->toBe(['omar@imagina.co', 'pedro@imagina.co']);
    $this->getJson('/api/invitations/'.basename($sent->url))->assertNotFound();
});

it('aceptar una invitación vieja no baja a un dueño de la agencia ni le quita lo que tiene', function () {
    $w = $this->w;
    $issued = app(InviteToWorkspace::class)->handle($w->b, $w->owner, $w->owner->email, WorkspaceRole::Admin, AccountRole::AgencyMember);
    $this->actingAs($w->owner)->postJson('/api/invitations/'.basename($issued->url).'/accept')->assertOk();
    expect(agteRole($this, $w->owner))->toBe('agency_owner');

    $up = app(InviteToWorkspace::class)->handle($w->b, $w->owner, $w->member->email, WorkspaceRole::Admin, AccountRole::AgencyOwner);
    $this->actingAs($w->member)->postJson('/api/invitations/'.basename($up->url).'/accept')->assertOk();
    expect(agteRole($this, $w->member))->toBe('agency_owner')->and(agteAudit('account.member_role_changed')?->user_id)->toBe($w->owner->id);
});

it('una invitación que lo trae no abre nada si la cuenta dejó de ser de una agencia', function () {
    $w = $this->w;
    $nuevo = $this->userWith2fa();
    $issued = app(InviteToWorkspace::class)->handle($this->own, $w->owner, $nuevo->email, WorkspaceRole::Admin, AccountRole::AgencyMember);
    $w->agency->forceFill(['type' => 'direct'])->save();
    $this->getJson('/api/invitations/'.basename($issued->url))->assertOk()->assertJsonPath('agency', false);
    $this->actingAs($nuevo)->postJson('/api/invitations/'.basename($issued->url).'/accept')->assertOk();
    expect(agteRole($this, $nuevo))->toBeNull()->and($this->own->users()->whereKey($nuevo->id)->exists())->toBeTrue();
});

it('lo que pasa con el acceso queda en el registro del negocio propio, en palabras, y nunca en el de un cliente', function () {
    $w = $this->w;
    $nueva = $this->addMember($this->own, WorkspaceRole::Agent);
    $team = app(ChangeAgencyTeam::class);
    $team->give($w->agency, $nueva, AccountRole::AgencyMember, $w->owner);
    $team->change($w->agency, $nueva, AccountRole::AgencyOwner, $w->owner);
    $team->remove($w->agency, $nueva, $w->owner);

    $rows = $this->actingAs($w->owner)->getJson($w->api($this->own, 'audit-logs'))->assertOk()->json('data');
    $by = collect($rows)->keyBy('action');
    expect($by['account.member_added']['label'])->toBe('Le dio a alguien acceso a los negocios de todos los clientes')
        ->and($by['account.member_added']['group'])->toBe('agency')
        ->and(collect($by['account.member_added']['details'])->pluck('value', 'label')['Perfil en la agencia'])->toBe('Equipo de la agencia')
        ->and($by['account.member_role_changed']['changes'][0])->toMatchArray(['label' => 'Perfil en la agencia', 'before' => 'Equipo de la agencia', 'after' => 'Dueño de la agencia'])
        ->and(AuditActions::groupOf('account.member_removed'))->toBe('agency')
        ->and(json_encode($rows))->not->toContain($nueva->email)
        ->and(DB::table('audit_logs')->whereIn('workspace_id', [$w->a->id, $w->b->id])->where('action', 'like', 'account.%')->count())->toBe(0);
});

/** Una petición de Agencia → Equipo sobre la agencia. */
function agteTeam(object $test, User $by, string $method, string $path = '', array $body = []): TestResponse
{
    return $test->actingAs($by)->json($method, $test->w->api($test->own, 'agency/team'.$path), $body + ['account_id' => $test->w->agency->publicId()]);
}

/** Lo que ve esa persona en Agencia → Equipo de su agencia. */
function agteList(object $test, User $who): array
{
    return $test->actingAs($who)->getJson($test->w->api($test->own, 'agency/team'))->assertOk()->json('accounts.0');
}

it('Agencia → Equipo dice quién entra, con qué perfil, de qué equipos es y a quién se quitó y todavía entra', function () {
    $w = $this->w;
    $w->a->users()->attach($w->member->id, ['role' => 'agent']);
    $solo = $this->userWith2fa(['name' => 'Zoe Zapata']);
    $w->agency->users()->attach($solo->id, ['role' => 'agency_member']);

    $all = agteList($this, $w->owner);
    expect($all)->toMatchArray(['id' => $w->agency->publicId(), 'name' => 'Imagina La Web', 'can_manage' => true, 'owners' => ['Ana Agencia'], 'businesses' => 3, 'invite_to' => 'Imagina La Web', 'invitations' => []])
        ->and(collect($all['people'])->pluck('name')->all())->toBe(['Ana Agencia', 'Beto Agencia', 'Zoe Zapata']);
    [$ana, $beto, $zoe] = $all['people'];
    expect($ana)->toMatchArray(['role' => 'owner', 'only_owner' => true, 'two_factor_enabled' => true, 'removed' => null])
        ->and($ana['teams'])->toBe([['id' => $this->own->publicId(), 'name' => 'Imagina La Web', 'role' => 'owner', 'only_owner' => true]])
        ->and($beto)->toMatchArray(['role' => 'member', 'only_owner' => false, 'email' => $w->member->email])
        ->and(array_column($beto['teams'], 'role', 'name'))->toBe(['Imagina La Web' => 'admin', 'Pinturas La 14' => 'agent'])
        ->and($zoe)->toMatchArray(['teams' => [], 'removed' => null]);

    // El equipo de la agencia lo ve, con los correos de los demás tapados y sin poder cambiarlo.
    $seen = agteList($this, $w->member);
    expect($seen)->toMatchArray(['can_manage' => false, 'invite_to' => null])->and(json_encode($seen))->not->toContain($w->owner->email)
        ->and(collect($seen['people'])->firstWhere('id', $w->member->publicId())['email'])->toBe($w->member->email);

    // A quien quitaron antes de la 0.87.0 se le nota, con la fecha y el negocio.
    $this->travel(3)->minutes();
    $this->actingAs($w->owner);
    app(ChangeMemberRole::class)->handle($this->own, $w->member, null, WorkspaceRole::Owner);
    $gone = collect(agteList($this, $w->owner)['people'])->firstWhere('name', 'Beto Agencia')['removed'];
    expect($gone)->toMatchArray(['business' => 'Imagina La Web', 'by_you' => true])->and(now()->diffInMinutes($gone['at'], true))->toBeLessThan(1);
    $w->agency->users()->attach($this->addMember($this->own, WorkspaceRole::Admin, twoFactor: true)->id, ['role' => 'agency_owner']);
    $luis = $w->agency->users()->wherePivot('role', 'agency_owner')->where('users.id', '!=', $w->owner->id)->sole();
    expect(collect(agteList($this, $luis)['people'])->firstWhere('name', 'Beto Agencia')['removed']['by_you'])->toBeFalse();

    // «Que siga entrando» lo deja como alguien más de la agencia.
    agteTeam($this, $w->owner, 'POST', '/'.$w->member->publicId().'/keep')->assertOk();
    expect(agteRemoved($this))->toBe([])->and(agteRole($this, $w->member))->toBe('agency_member');
});

it('agregar a alguien que ya es del equipo del negocio propio queda de una vez', function () {
    $w = $this->w;
    $ventas = $this->addMember($this->own, WorkspaceRole::Agent, twoFactor: true);
    $ventas->forceFill(['name' => 'Vera Ventas'])->save();
    agteTeam($this, $w->owner, 'POST', '', ['email' => mb_strtoupper($ventas->email), 'role' => 'member'])->assertCreated()->assertExactJson(['status' => 'added', 'name' => 'Vera Ventas']);
    expect(agteRole($this, $ventas))->toBe('agency_member')->and($this->own->users()->whereKey($ventas->id)->first()->pivot->role)->toBe('agent');
    $this->actingAs($ventas)->getJson($w->api($w->b))->assertOk()->assertJsonPath('role', 'admin');
    Mail::assertNothingQueued();

    agteTeam($this, $w->owner, 'POST', '', ['email' => $ventas->email, 'role' => 'owner'])->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Vera Ventas ya entra a los negocios de todos tus clientes. Si quieres, cámbiale el perfil en la lista.');
    expect(agteRole($this, $ventas))->toBe('agency_member');
});

it('agregar a alguien del equipo de un cliente pide confirmar antes de abrirle los negocios de los demás', function () {
    $w = $this->w;
    agteTeam($this, $w->owner, 'POST', '', ['email' => $w->clientOwnerA->email, 'role' => 'member'])->assertOk()
        ->assertExactJson(['status' => 'confirm', 'name' => 'Carla Cliente', 'teams' => ['Pinturas La 14']]);
    expect(agteRole($this, $w->clientOwnerA))->toBeNull();
    $this->actingAs($w->clientOwnerA)->getJson($w->api($w->b))->assertNotFound();

    agteTeam($this, $w->owner, 'POST', '', ['email' => $w->clientOwnerA->email, 'role' => 'member', 'confirm' => true])->assertCreated()->assertJsonPath('status', 'added');
    $this->actingAs($w->clientOwnerA->fresh())->getJson($w->api($w->b))->assertOk();
});

it('agregar a alguien nuevo manda la invitación al negocio propio, y al aceptar entra también a los clientes', function (string $role, string $team, string $enters) {
    $w = $this->w;
    $res = agteTeam($this, $w->owner, 'POST', '', ['email' => 'Nora@Imagina.co', 'role' => $role])->assertCreated()->assertJsonPath('status', 'invited')->assertJsonPath('business', 'Imagina La Web')
        ->assertJsonPath('invitation.role', $role)->assertJsonPath('invitation.email', 'nora@imagina.co');
    $invitation = Invitation::withoutWorkspaceScope()->where('email', 'nora@imagina.co')->sole();
    expect($invitation->workspace_id)->toBe($this->own->id)->and($invitation->role->value)->toBe($team);
    $mail = Mail::queued(InvitationMail::class)->sole();
    expect($mail->hasTo('nora@imagina.co'))->toBeTrue()->and($mail->render())->toContain('Al aceptar también entras a los negocios de todos los clientes de la agencia.');
    expect(agteList($this, $w->owner)['invitations'])->toHaveCount(1)
        ->and($this->actingAs($w->owner)->getJson($w->api($this->own, 'members'))->json('invitations.0.agency'))->toBe($role);

    // Lo sabe antes de aceptar.
    $this->getJson('/api/invitations/'.basename((string) $res->json('invite_url')))->assertOk()->assertJsonPath('agency', true)->assertJsonPath('workspace', 'Imagina La Web');
    $nora = $this->userWith2fa(['email' => 'nora@imagina.co', 'name' => 'Nora Nueva']);
    $this->actingAs($nora)->postJson('/api/invitations/'.basename((string) $res->json('invite_url')).'/accept')->assertOk();
    $this->actingAs($nora->fresh())->getJson($w->api($this->own))->assertOk()->assertJsonPath('role', $team);
    $this->actingAs($nora->fresh())->getJson($w->api($w->a))->assertOk()->assertJsonPath('role', $enters);
    // En el registro, quien le dio el acceso es quien la invitó.
    expect(agteAudit('account.member_added'))->toMatchObject(['user_id' => $w->owner->id, 'subject_id' => $nora->id, 'workspace_id' => $this->own->id])
        ->and(agteList($this, $w->owner)['invitations'])->toBe([]);
})->with(['equipo de la agencia' => ['member', 'admin', 'admin'], 'dueño de la agencia' => ['owner', 'owner', 'owner']]);

it('invitar cuenta en los topes del plan del negocio propio', function () {
    $w = $this->w;
    apiEntitlements();
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function allows(Workspace $workspace, string $module): bool
        {
            return true;
        }

        public function limit(Workspace $workspace, string $key): ?int
        {
            return $key === 'users' ? 2 : null;
        }

        public function planFor(Workspace $workspace): ?string
        {
            return null;
        }
    });
    agteTeam($this, $w->owner, 'POST', '', ['email' => 'nora@imagina.co', 'role' => 'member'])->assertUnprocessable()->assertJsonValidationErrors('email');
    expect(Invitation::withoutWorkspaceScope()->count())->toBe(0);
});

it('quien no es del equipo de ningún negocio propio no puede invitar por el de un cliente, y se le dice qué hacer', function () {
    $w = $this->w;
    $this->own->users()->detach($w->owner->id);
    $w->a->users()->attach($w->owner->id, ['role' => 'admin']); // ayuda en el de Carla, que es la dueña
    expect(agteList($this, $w->owner)['invite_to'])->toBeNull();
    agteTeam($this, $w->owner, 'POST', '', ['email' => 'nora@imagina.co', 'role' => 'member'])->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Esa persona todavía no es del equipo de ningún negocio de la agencia. Invítala primero en Equipo de tu negocio y, cuando acepte, agrégala aquí.');

    // Tampoco por uno que solo administra alguien del cliente.
    DB::table('workspace_user')->where('workspace_id', $w->a->id)->where('user_id', $w->clientOwnerA->id)->update(['role' => 'admin']);
    expect(agteList($this, $w->owner)['invite_to'])->toBeNull()->and(Invitation::withoutWorkspaceScope()->count())->toBe(0);
});

it('la invitación se copia, se reenvía y se cancela desde la agencia', function () {
    $w = $this->w;
    $res = agteTeam($this, $w->owner, 'POST', '', ['email' => 'nora@imagina.co', 'role' => 'member'])->assertCreated();
    $id = $res->json('invitation.id');
    $copy = agteTeam($this, $w->owner, 'POST', "/invitations/$id/resend", ['send_email' => false])->assertOk()->assertJsonPath('role', 'member');
    expect($copy->json('invite_url'))->not->toBe($res->json('invite_url'));
    Mail::assertQueued(InvitationMail::class, 1);
    agteTeam($this, $w->owner, 'POST', "/invitations/$id/resend", ['send_email' => true])->assertOk();
    expect(Mail::queued(InvitationMail::class))->toHaveCount(2)->and(Mail::queued(InvitationMail::class)->last()->agency)->toBeTrue();

    agteTeam($this, $w->member, 'DELETE', "/invitations/$id")->assertForbidden();
    agteTeam($this, $w->owner, 'DELETE', "/invitations/$id")->assertOk();
    expect(Invitation::withoutWorkspaceScope()->count())->toBe(0);
    agteTeam($this, $w->owner, 'DELETE', "/invitations/$id")->assertNotFound();

    // Una del equipo de un negocio, sin el acceso a los clientes, se maneja en «Equipo» de ese negocio.
    $plain = app(InviteToWorkspace::class)->handle($w->a, $w->owner, 'pedro@pinturas.co', WorkspaceRole::Agent);
    agteTeam($this, $w->owner, 'DELETE', '/invitations/'.$plain->invitation->publicId())->assertNotFound();
});

it('cambiar el perfil es del dueño de la agencia y nunca la deja sin dueño', function () {
    $w = $this->w;
    agteTeam($this, $w->owner, 'PATCH', '/'.$w->owner->publicId(), ['role' => 'member'])->assertUnprocessable()
        ->assertJsonPath('errors.role.0', 'Eres la única persona dueña de la agencia. Antes de cambiar tu perfil, haz dueña a otra en Agencia → Equipo.');
    agteTeam($this, $w->owner, 'DELETE', '/'.$w->owner->publicId())->assertUnprocessable()
        ->assertJsonPath('errors.member.0', 'Eres la única persona dueña de la agencia. Antes de quitarte el acceso, haz dueña a otra en Agencia → Equipo.');
    expect(agteRole($this, $w->owner))->toBe('agency_owner');

    agteTeam($this, $w->owner, 'PATCH', '/'.$w->member->publicId(), ['role' => 'owner'])->assertOk();
    $this->actingAs($w->member->fresh())->getJson($w->api($w->a))->assertJsonPath('role', 'owner');
    // Ya hay otra persona: ahora sí puede bajar o salir.
    agteTeam($this, $w->owner, 'PATCH', '/'.$w->owner->publicId(), ['role' => 'member'])->assertOk();
    expect(agteRole($this, $w->owner))->toBe('agency_member')->and(agteRole($this, $w->member))->toBe('agency_owner');
});

it('el equipo de la agencia, el dueño de un cliente y otra agencia no lo cambian', function (string $who, int $status) {
    $w = $this->w;
    $otra = $this->userWith2fa();
    $w->agency->users()->attach($otra->id, ['role' => 'agency_member']);
    $by = $w->{$who};
    $ws = match ($who) {
        'member' => $this->own, 'clientOwnerA' => $w->a, default => $w->c
    };
    $go = fn (string $method, string $path, array $body = []) => $this->actingAs($by)->json($method, $w->api($ws, 'agency/team'.$path), $body + ['account_id' => $w->agency->publicId()]);
    $go('POST', '', ['email' => 'nora@imagina.co', 'role' => 'member'])->assertStatus($status);
    $go('PATCH', '/'.$otra->publicId(), ['role' => 'owner'])->assertStatus($status);
    $go('POST', '/'.$otra->publicId().'/keep')->assertStatus($status);
    $go('DELETE', '/'.$otra->publicId())->assertStatus($status);
    expect(agteRole($this, $otra))->toBe('agency_member')->and(Invitation::withoutWorkspaceScope()->count())->toBe(0);
})->with([['member', 403], ['clientOwnerA', 403], ['foreignOwner', 404]]);

it('quitar el acceso dice de dónde sale y dónde sigue; con los equipos sale de todos menos de donde es la única dueña', function () {
    $w = $this->w;
    $w->a->users()->attach($w->member->id, ['role' => 'agent']);
    $w->b->users()->sync([$w->member->id => ['role' => 'owner']]); // el único dueño de «Café Sierra»
    $stays = agteTeam($this, $w->owner, 'DELETE', '/'.$w->member->publicId())->assertOk()->json();
    expect($stays['left'])->toBe([])->and(array_column($stays['stays'], 'only_owner', 'name'))->toEqual(['Imagina La Web' => false, 'Pinturas La 14' => false, 'Café Sierra' => true]);
    $this->actingAs($w->member->fresh())->getJson($w->api($w->a))->assertOk()->assertJsonPath('role', 'agent');

    app(ChangeAgencyTeam::class)->give($w->agency, $w->member, AccountRole::AgencyMember, $w->owner);
    $all = agteTeam($this, $w->owner, 'DELETE', '/'.$w->member->publicId(), ['teams' => true])->assertOk()->json();
    expect($all['left'])->toEqualCanonicalizing(['Imagina La Web', 'Pinturas La 14'])->and($all['stays'])->toBe([['name' => 'Café Sierra', 'only_owner' => true]]);
    foreach ([[$this->own, 404], [$w->a, 404], [$w->b, 200]] as [$ws, $status]) {
        $this->actingAs($w->member->fresh())->getJson($w->api($ws))->assertStatus($status);
    }
});

it('el dueño de la agencia ve las claves de la API que dejó creadas quien sale: son del negocio y siguen sirviendo', function () {
    $w = $this->w;
    [$token, $client] = apiToken($w->a, ['contacts:read']);
    $client->forceFill(['created_by' => $w->member->id])->save();
    apiToken($w->a, ['contacts:read'])[1]->forceFill(['created_by' => $w->member->id, 'revoked_at' => now()])->save();
    $row = fn (User $who) => collect(agteList($this, $who)['people'])->firstWhere('name', 'Beto Agencia')['keys'];
    expect($row($w->owner))->toBe([['id' => $w->a->publicId(), 'business' => 'Pinturas La 14', 'count' => 1]])->and($row($w->member))->toBe([]);

    app(ChangeAgencyTeam::class)->remove($w->agency, $w->member, $w->owner);
    expect($client->refresh()->revoked_at)->toBeNull();
    $this->getJson('/api/v1/contacts', apiHeaders($token))->assertOk();
});

it('dos dueños que se quitan a la vez no dejan a la agencia sin dueño', function (string $case) {
    $w = $this->w;
    $w->agency->users()->updateExistingPivot($w->member->id, ['role' => 'agency_owner']);
    [$ana, $beto] = [$w->owner, $w->member];
    $team = app(ChangeAgencyTeam::class);
    // La otra petición termina justo antes de que esta consiga el bloqueo de la cuenta.
    $first = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$first, $case, $w, $ana): void {
        if ($first && str_contains($sql, '`accounts`') && str_contains($sql, 'for update')) {
            $first = false;
            match ($case) {
                'cada uno al otro' => DB::table('account_user')->where('account_id', $w->agency->id)->where('user_id', $ana->id)->delete(),
                'cada uno a sí mismo' => DB::table('account_user')->where('account_id', $w->agency->id)->where('user_id', $ana->id)->delete(),
                'cada uno se baja' => DB::table('account_user')->where('account_id', $w->agency->id)->where('user_id', $ana->id)->update(['role' => 'agency_member']),
            };
        }
    });
    match ($case) {
        'cada uno al otro' => expect(fn () => $team->remove($w->agency, $beto, $ana))->toThrow(AuthorizationException::class),
        'cada uno a sí mismo' => expect(fn () => $team->remove($w->agency, $beto, $beto))->toThrow(ValidationException::class, 'Eres la única persona dueña de la agencia.'),
        'cada uno se baja' => expect(fn () => $team->change($w->agency, $beto, AccountRole::AgencyMember, $beto))->toThrow(ValidationException::class, 'Eres la única persona dueña de la agencia.'),
    };
    expect(agteRole($this, $beto))->toBe('agency_owner');
})->with(['cada uno al otro', 'cada uno a sí mismo', 'cada uno se baja']);

it('Plataforma sigue pudiendo dejar la agencia sin dueño, y quitar por ahí también es quitar', function () {
    $w = $this->w;
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    app(CurrentWorkspace::class)->run($w->a, fn () => PushSubscription::query()->create(['workspace_id' => $w->a->id, 'user_id' => $w->owner->id, 'endpoint' => 'https://push.test/1', 'endpoint_hash' => 'h1', 'keys' => ['p256dh' => 'x', 'auth' => 'y']]));
    $this->actingAs($admin)->deleteJson("/api/platform/accounts/{$w->agency->publicId()}/members/{$w->owner->publicId()}?workspace_id={$this->own->publicId()}")->assertOk();
    expect(agteRole($this, $w->owner))->toBeNull()->and(PushSubscription::withoutWorkspaceScope()->count())->toBe(0)
        ->and(agteAudit('account.member_removed'))->toMatchObject(['workspace_id' => null, 'user_id' => $admin->id, 'account_id' => $w->agency->id]);
    // Sin dueño, la pestaña dice que nadie lo puede cambiar.
    expect(agteList($this, $w->member))->toMatchArray(['can_manage' => false, 'owners' => []]);
});

it('si la plataforma vuelve la agencia un negocio normal, nadie sigue entrando por ella', function () {
    $w = $this->w;
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $save = fn (string $type) => $this->actingAs($admin)->patchJson('/api/platform/accounts/'.$w->agency->publicId(), ['name' => 'Imagina La Web', 'type' => $type]);
    // Un cliente al que solo se entra por la agencia: nadie lo podría manejar después.
    $w->b->users()->detach();
    $save('direct')->assertUnprocessable()->assertJsonPath('errors.type.0', "Hoy a {$w->b->name} solo se entra por la agencia. Antes de cambiar el tipo, invita ahí a alguien como dueño o administrador.");
    expect(agteRole($this, $w->owner))->toBe('agency_owner')->and($w->agency->refresh()->type->value)->toBe('agency');

    $w->b->users()->attach($w->clientOwnerB->id, ['role' => 'owner']);
    $save('direct')->assertOk()->assertJsonPath('account.type', 'direct')->assertJsonPath('account.account_users', []);
    expect(agteRole($this, $w->owner))->toBeNull()->and(agteRole($this, $w->member))->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'account.member_removed')->where('account_id', $w->agency->id)->where('user_id', $admin->id)->count())->toBe(2);
    $this->actingAs($w->owner)->getJson('/api/w/'.$w->a->publicId().'/members')->assertNotFound();
    $this->getJson('/api/w/'.$this->own->publicId().'/members')->assertOk(); // de su negocio sigue siendo dueña

    // Volverla agencia otra vez no le devuelve el acceso a nadie.
    $save('agency')->assertOk()->assertJsonPath('account.account_users', []);
});

it('como otra persona no se da ni se cambia el acceso', function () {
    $w = $this->w;
    $spa = $this->withHeaders(['Referer' => 'http://localhost/']);
    $spa->actingAs($this->userWith2fa(['is_platform_admin' => true]))->postJson('/api/platform/users/'.$w->owner->publicId().'/impersonate', ['reason' => 'Dice que no puede cambiar su equipo', 'workspace_id' => $this->own->publicId()])->assertCreated();
    $go = fn (string $method, string $path, array $body = []) => $spa->json($method, $w->api($this->own, 'agency/team'.$path), $body + ['account_id' => $w->agency->publicId()]);
    $go('POST', '', ['email' => 'nora@imagina.co', 'role' => 'member'])->assertForbidden();
    $go('PATCH', '/'.$w->member->publicId(), ['role' => 'owner'])->assertForbidden();
    $go('POST', '/'.$w->member->publicId().'/keep')->assertForbidden();
    expect(agteRole($this, $w->member))->toBe('agency_member');
});

it('quien quiere salir por su cuenta sabe a dónde ir', function () {
    $w = $this->w;
    $leave = fn (User $who) => $this->actingAs($who)->deleteJson('/api/me/workspaces/'.$this->own->publicId())->assertUnprocessable()->assertJsonPath('error', 'via_agency')->json('message');
    expect($leave($w->owner))->toContain('quítate el acceso en Agencia → Equipo')
        ->and($leave($w->member))->toBe('Entras a este negocio por la agencia que lo administra (Imagina La Web). Para dejar de verlo, pídele a Ana Agencia que te quite el acceso en Agencia → Equipo.');
    DB::table('account_user')->where('user_id', $w->owner->id)->delete();
    expect($leave($w->member))->toContain('no tiene quien la maneje')->toContain('pídele a quien administra Imagina Growth');
});

it('la lista cuesta lo mismo con más clientes y con más gente', function () {
    $w = $this->w;
    $count = function () use ($w): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($w->owner)->getJson($w->api($this->own, 'agency/team'))->assertOk();

        return count(DB::getQueryLog());
    };
    $before = $count();
    for ($i = 1; $i <= 6; $i++) {
        $client = $this->workspaceFor($this->userWith2fa(), 'Cliente '.$i);
        $client->forceFill(['account_id' => $w->agency->id])->save();
        $person = $this->userWith2fa();
        $w->agency->users()->attach($person->id, ['role' => 'agency_member']);
        $client->users()->attach($person->id, ['role' => 'agent']);
        app(InviteToWorkspace::class)->handle($client, $w->owner, "persona{$i}@imagina.co", WorkspaceRole::Admin, AccountRole::AgencyMember);
    }
    expect($count())->toBe($before)->and(agteList($this, $w->owner)['people'])->toHaveCount(8);
});
