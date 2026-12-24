<?php

use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Platform\Models\Impersonation;
use App\Domain\Platform\Support\Impersonations;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\UserSession;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * «Entrar como esta persona» desde Plataforma → Clientes (0.68.0, modulos.md M22, hub/CLAUDE.md §4): quien administra
 * la plataforma, con 2FA y un motivo, usa la cuenta de una persona de un cliente para ver exactamente su menú, sus
 * permisos y su pantalla, y hacer ajustes; todo queda con su nombre en el registro del cliente, lo delicado de la cuenta
 * no se toca, la entrada vence sola y «Volver a mi cuenta» la cierra.
 */

const IMP_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

/** Una petición de la SPA (con sesión: Sanctum la abre para el dominio del panel). */
function impSpa(object $test): object
{
    return $test->withHeaders(['Referer' => 'http://localhost/', 'User-Agent' => IMP_UA])
        ->withServerVariables(['REMOTE_ADDR' => '190.85.12.34']);
}

/** Entra como la persona desde Plataforma, con la sesión del navegador de quien administra. */
function impStart(object $test, ?User $target = null, ?User $as = null, array $body = []): object
{
    $test->actingAs($as ?? $test->admin);
    $target ??= $test->owner;

    return impSpa($test)->postJson("/api/platform/users/{$target->publicId()}/impersonate", $body + [
        'reason' => 'Dice que no le carga la bandeja',
        'workspace_id' => $test->ws->publicId(),
    ]);
}

/** @return list<array<string, mixed>> el registro de actividad del negocio, leído por su dueño sin sesión */
function impAudit(object $test): array
{
    return DB::table('audit_logs')->where('workspace_id', $test->ws->id)->orderBy('id')->get()
        ->map(fn ($row) => (array) $row)->all();
}

beforeEach(function () {
    Notification::fake();
    $this->travelTo(now()->setDate(2027, 1, 12)->setTime(10, 0));
    $this->admin = $this->userWith2fa(['name' => 'Ana Plataforma', 'is_platform_admin' => true]);
    $this->owner = $this->userWith2fa(['name' => 'Laura Dueña', 'last_login_at' => now()->subDays(3)]);
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
    $this->wsUrl = "/api/w/{$this->ws->publicId()}";
});

it('entra como la persona: la sesión es suya, con su menú y sus permisos, y sin la plataforma', function () {
    $res = impStart($this)->assertCreated();
    expect($res->json('redirect'))->toBe('/w/'.$this->ws->publicId())
        ->and($res->json('expires_at'))->not->toBeNull();

    $imp = Impersonation::query()->sole();
    expect($imp->impersonator_id)->toBe($this->admin->id)
        ->and($imp->user_id)->toBe($this->owner->id)
        ->and($imp->reason)->toBe('Dice que no le carga la bandeja')
        ->and($imp->ip_hash)->not->toBe('190.85.12.34')
        ->and($imp->ended_at)->toBeNull();

    $me = impSpa($this)->getJson('/api/me')->assertOk();
    expect($me->json('user.id'))->toBe($this->owner->publicId())
        ->and($me->json('user.is_platform_admin'))->toBeFalse()
        ->and($me->json('impersonation'))->toMatchArray(['by' => 'Ana Plataforma', 'user' => 'Laura Dueña', 'needs_two_factor' => false])
        ->and($me->json('impersonation.expires_at'))->not->toBeNull();
    $ws = collect($me->json('workspaces'))->firstWhere('id', $this->ws->publicId());
    expect($ws['role'])->toBe('owner')
        ->and($ws['support'])->toBeFalse();

    impSpa($this)->getJson($this->wsUrl)->assertOk();
    // Adentro no hay plataforma: lo que ve la persona es lo que ve quien entró.
    impSpa($this)->getJson('/api/platform/summary')->assertForbidden();

    // No es un inicio de sesión de la persona: ni «último ingreso» ni aviso de un equipo nuevo.
    expect($this->owner->fresh()->last_login_at?->toDateString())->toBe(now()->subDays(3)->toDateString());
    Notification::assertNotSentTo($this->owner, SecurityNotice::class);
});

it('lo que hace adentro queda en el registro del cliente con el nombre de quien entró', function () {
    impStart($this)->assertCreated();
    impSpa($this)->patchJson($this->wsUrl, ['name' => 'Pinturas La 14 SAS'])->assertOk();
    impSpa($this)->postJson('/api/impersonation/leave')->assertOk()
        ->assertJsonPath('redirect', '/plataforma'); // sin negocio propio, la plataforma abre sola (0.84.0)

    $rows = collect(impAudit($this));
    $started = $rows->firstWhere('action', 'support.impersonation_started');
    $edit = $rows->firstWhere('action', 'workspace.updated');
    $ended = $rows->firstWhere('action', 'support.impersonation_ended');
    foreach ([$started, $edit, $ended] as $row) {
        expect($row['user_id'])->toBe($this->owner->id)
            ->and($row['impersonator_id'])->toBe($this->admin->id);
    }
    expect(json_decode((string) $ended['changes'], true))->toMatchArray(['ended' => 'left', 'minutes_inside' => 1]);

    // El dueño lo ve en su registro de actividad, en palabras.
    $log = $this->actingAs($this->owner->fresh())->getJson("{$this->wsUrl}/audit-logs")->assertOk();
    $byAction = collect($log->json('data'))->keyBy('action');
    expect($byAction['support.impersonation_started']['actor'])->toMatchArray([
        'kind' => 'impersonation', 'name' => 'Soporte de la plataforma (Ana Plataforma) como Laura Dueña',
    ])
        ->and($byAction['support.impersonation_started']['label'])->toBe('Entró a la cuenta de esta persona desde la plataforma')
        ->and($byAction['workspace.updated']['actor']['kind'])->toBe('impersonation')
        ->and($byAction['support.impersonation_ended']['label'])->toBe('Salió de la cuenta de esta persona');
    $ended = collect($byAction['support.impersonation_ended']['details'] ?? [])->firstWhere('label', 'Cómo terminó');
    expect($ended['value'] ?? null)->toBe('Volvió a su cuenta');

    // El filtro «Soporte» del registro lo trae.
    $support = $this->getJson("{$this->wsUrl}/audit-logs?type=agency_support")->assertOk();
    expect(collect($support->json('data'))->pluck('action'))->toContain('workspace.updated', 'support.impersonation_started');
});

it('«Volver a mi cuenta» devuelve la sesión a quien entró y cierra la entrada', function () {
    $other = $this->workspaceFor($this->admin, 'Imagina La Web');
    impStart($this)->assertCreated();

    impSpa($this)->postJson('/api/impersonation/leave')->assertOk()
        ->assertJsonPath('redirect', '/w/'.$other->publicId().'/plataforma');

    $me = impSpa($this)->getJson('/api/me')->assertOk();
    expect($me->json('user.id'))->toBe($this->admin->publicId())
        ->and($me->json('impersonation'))->toBeNull();
    impSpa($this)->getJson('/api/platform/summary')->assertOk();
    $imp = Impersonation::query()->sole();
    expect($imp->ended_at)->not->toBeNull()
        ->and($imp->end_reason)->toBe(Impersonations::ENDED_LEFT);

    // Ya afuera, volver otra vez no hace nada.
    impSpa($this)->postJson('/api/impersonation/leave')->assertStatus(409);
});

it('las sesiones activas siguen siendo de quien entró: la persona no ve una sesión que no abrió', function () {
    impStart($this)->assertCreated();
    impSpa($this)->getJson($this->wsUrl)->assertOk();
    impSpa($this)->getJson('/api/me')->assertOk();

    expect(UserSession::query()->where('user_id', $this->owner->id)->count())->toBe(0)
        ->and(UserSession::query()->where('user_id', $this->admin->id)->count())->toBe(1);
});

it('no se cambia lo delicado de la cuenta ni se crean accesos nuevos', function () {
    impStart($this)->assertCreated();

    impSpa($this)->putJson('/auth/user/password', ['current_password' => 'x', 'password' => 'NuevaClave2027!', 'password_confirmation' => 'NuevaClave2027!'])
        ->assertForbidden()->assertJsonPath('error', 'impersonation_blocked');
    impSpa($this)->putJson('/auth/user/profile-information', ['name' => 'Laura', 'email' => 'otro@correo.co'])
        ->assertForbidden()->assertJsonPath('error', 'impersonation_blocked');
    impSpa($this)->deleteJson('/auth/user/two-factor-authentication')->assertForbidden();
    impSpa($this)->postJson('/api/me/sessions/close-others')->assertForbidden();
    // 0.81.0: ni confirmar o cancelar un cambio de correo, ni salir del negocio por ella.
    impSpa($this)->postJson('/api/me/email/confirm', ['token' => 'x'])->assertForbidden()->assertJsonPath('error', 'impersonation_blocked');
    impSpa($this)->deleteJson('/api/me/email')->assertForbidden();
    impSpa($this)->deleteJson('/api/me/workspaces/'.$this->ws->publicId())->assertForbidden()->assertJsonPath('error', 'impersonation_blocked');
    impSpa($this)->postJson('/api/workspaces', ['name' => 'Otro negocio', 'currency' => 'COP'])->assertForbidden();
    impSpa($this)->postJson("{$this->wsUrl}/close")->assertForbidden();
    impSpa($this)->postJson("{$this->wsUrl}/invitations", ['email' => 'nueva@cliente.co', 'role' => 'agent'])
        ->assertForbidden();
    // 0.85.0: las notificaciones de la persona no quedan llegando al navegador de quien entró.
    impSpa($this)->postJson("{$this->wsUrl}/inbox/push/subscriptions", ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc'])
        ->assertForbidden()->assertJsonPath('error', 'impersonation_blocked');
    impSpa($this)->postJson("{$this->wsUrl}/inbox/push/subscriptions/check", ['endpoint' => null])->assertOk();

    expect(DB::table('workspace_invitations')->count())->toBe(0)
        ->and(DB::table('users')->where('id', $this->owner->id)->value('two_factor_confirmed_at'))->not->toBeNull();
    // Leer sí: la persona ve sus sesiones como las vería ella.
    impSpa($this)->getJson('/api/me/sessions')->assertOk();
});

it('si este navegador había quedado recibiendo las notificaciones de la persona, dejan de llegar al volver a entrar (0.85.0)', function () {
    $mine = 'https://fcm.googleapis.com/fcm/send/soporte';
    $hers = 'https://fcm.googleapis.com/fcm/send/celular-de-laura';
    foreach ([$mine, $hers] as $endpoint) {
        PushSubscription::query()->withoutGlobalScopes()->create(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id,
            'endpoint' => $endpoint, 'endpoint_hash' => hash('sha256', $endpoint), 'keys' => ['p256dh' => 'p', 'auth' => 'a']]);
    }
    impStart($this)->assertCreated();

    impSpa($this)->postJson("{$this->wsUrl}/inbox/push/subscriptions/check", ['endpoint' => $mine])->assertOk()->assertJsonPath('active', false);

    // Las del celular de la persona siguen: solo se quita el navegador de quien entró.
    expect(PushSubscription::query()->withoutGlobalScopes()->pluck('endpoint_hash')->all())->toBe([hash('sha256', $hers)]);
});

it('vence a los 30 minutos sin actividad: la sesión vuelve a quien entró', function () {
    impStart($this)->assertCreated();
    $this->travel(Impersonations::IDLE_MINUTES + 1)->minutes();

    impSpa($this)->getJson('/api/me')->assertUnauthorized()
        ->assertJsonPath('reason', 'impersonation_ended');

    $me = impSpa($this)->getJson('/api/me')->assertOk();
    expect($me->json('user.id'))->toBe($this->admin->publicId());
    $imp = Impersonation::query()->sole();
    expect($imp->end_reason)->toBe(Impersonations::ENDED_EXPIRED);
    $ended = collect(impAudit($this))->firstWhere('action', 'support.impersonation_ended');
    expect(json_decode((string) $ended['changes'], true)['ended'])->toBe('expired');
});

it('con actividad dura como máximo 2 horas', function () {
    impStart($this)->assertCreated();
    foreach (range(1, 4) as $i) {
        $this->travel(29)->minutes();
        impSpa($this)->getJson('/api/me')->assertOk()->assertJsonPath('user.id', $this->owner->publicId());
    }
    $this->travel(5)->minutes();

    impSpa($this)->getJson('/api/me')->assertUnauthorized()->assertJsonPath('reason', 'impersonation_ended');
    expect(Impersonation::query()->sole()->end_reason)->toBe(Impersonations::ENDED_EXPIRED);
});

it('si quien entró deja de administrar la plataforma, la sesión se cierra del todo', function () {
    impStart($this)->assertCreated();
    DB::table('users')->where('id', $this->admin->id)->update(['is_platform_admin' => false]);

    impSpa($this)->getJson('/api/me')->assertUnauthorized()->assertJsonPath('reason', 'impersonation_ended');
    impSpa($this)->getJson($this->wsUrl)->assertUnauthorized();
    expect(Impersonation::query()->sole()->end_reason)->toBe(Impersonations::ENDED_INVALID);
});

it('cerrar sesión adentro cierra la entrada y la sesión completa', function () {
    impStart($this)->assertCreated();

    impSpa($this)->postJson('/auth/logout')->assertSuccessful();

    expect(Impersonation::query()->sole()->end_reason)->toBe(Impersonations::ENDED_LOGOUT);
    impSpa($this)->getJson('/api/me')->assertUnauthorized();
});

it('entra a una persona sin 2FA aunque su perfil la pida y lo avisa en la franja', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Admin);
    expect($agent->hasTwoFactorEnabled())->toBeFalse();

    impStart($this, $agent)->assertCreated();

    impSpa($this)->getJson($this->wsUrl)->assertOk();
    $me = impSpa($this)->getJson('/api/me')->assertOk();
    expect($me->json('require_two_factor'))->toBeFalse()
        ->and($me->json('impersonation.needs_two_factor'))->toBeTrue();
});

it('rechaza entrar como uno mismo, como otra persona de la plataforma o como alguien sin negocios', function () {
    impStart($this, $this->admin)->assertStatus(422)->assertJsonPath('reason', 'self');

    $otherAdmin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->workspaceFor($otherAdmin, 'Otro');
    impStart($this, $otherAdmin)->assertStatus(422)->assertJsonPath('reason', 'platform_admin');

    $lonely = $this->userWith2fa();
    impStart($this, $lonely)->assertStatus(422)->assertJsonPath('reason', 'no_business');

    impStart($this, body: ['reason' => 'no'])->assertStatus(422)->assertJsonValidationErrors('reason');
    expect(Impersonation::query()->count())->toBe(0);
});

it('solo quien administra la plataforma y con 2FA puede entrar', function () {
    $noTwoFactor = User::factory()->create(['is_platform_admin' => true]);
    impStart($this, as: $noTwoFactor)->assertForbidden();

    $client = $this->userWith2fa();
    $this->workspaceFor($client, 'Otro cliente');
    impStart($this, as: $client)->assertForbidden();

    expect(Impersonation::query()->count())->toBe(0);
});

it('no se entra como otra persona estando ya dentro de una', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    impStart($this)->assertCreated();

    // Adentro la sesión es de la persona: la ruta de la plataforma ni siquiera responde.
    impSpa($this)->postJson("/api/platform/users/{$agent->publicId()}/impersonate", ['reason' => 'Revisar su bandeja'])
        ->assertForbidden();
    expect(Impersonation::query()->count())->toBe(1);
});

it('llega al negocio pedido solo si la persona está en él', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Ajeno');

    impStart($this, body: ['workspace_id' => $other->publicId()])->assertCreated()
        ->assertJsonPath('redirect', '/');
});
