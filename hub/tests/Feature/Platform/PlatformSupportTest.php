<?php

use App\Domain\Agency\Models\SupportSession;
use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Agency\AgencyWorld;

/*
 * Entrar como soporte a un negocio desde Plataforma → Clientes (0.44.0, modulos.md M22, hub/CLAUDE.md §4): solo quien
 * administra la plataforma y con la verificación en dos pasos, con un motivo, como administrador del negocio, con su
 * nombre en el registro de actividad del cliente, con «Salir del soporte» y con vencimiento por inactividad o por tope.
 */

beforeEach(function () {
    Mail::fake();
    $this->admin = $this->userWith2fa(['name' => 'Ana Plataforma', 'is_platform_admin' => true]);
    $this->clientOwner = $this->userWith2fa(['name' => 'Laura Dueña']);
    $this->ws = $this->workspaceFor($this->clientOwner, 'Pinturas La 14');
    $this->enterUrl = "/api/platform/workspaces/{$this->ws->publicId()}/support";
    $this->wsUrl = "/api/w/{$this->ws->publicId()}";
});

function psEnter($test, ?User $as = null, string $reason = 'No le llegan los mensajes de WhatsApp'): TestResponse
{
    return $test->actingAs($as ?? $test->admin)->postJson($test->enterUrl, ['reason' => $reason]);
}

/** @return array<string, mixed>|null el negocio en `/api/me` de esa persona */
function psMeWorkspace($test, User $user, Workspace $ws): ?array
{
    $me = $test->actingAs($user->fresh() ?? $user)->getJson('/api/me')->assertOk();

    return collect($me->json('workspaces'))->firstWhere('id', $ws->publicId());
}

it('sin entrar, quien administra la plataforma no ve el negocio de un cliente', function () {
    $this->actingAs($this->admin)->getJson($this->wsUrl)->assertNotFound();
    expect(psMeWorkspace($this, $this->admin, $this->ws))->toBeNull();
});

it('entra con un motivo como administrador y queda en el registro del cliente con su nombre', function () {
    $res = psEnter($this)->assertCreated();
    expect($res->json('workspace_id'))->toBe($this->ws->publicId())
        ->and($res->json('support_session'))->toStartWith('sup_')
        ->and($res->json('expires_at'))->not->toBeNull();

    $session = SupportSession::withoutWorkspaceScope()->where('user_id', $this->admin->id)->sole();
    expect($session->kind)->toBe(SupportSession::KIND_PLATFORM)
        ->and($session->workspace_id)->toBe($this->ws->id)
        ->and($session->reason)->toBe('No le llegan los mensajes de WhatsApp')
        ->and($session->closed_at)->toBeNull()
        ->and($session->ip_hash)->not->toBe('127.0.0.1');

    // Adentro: administrador (sin cobros ni cerrar el negocio) y con la franja de soporte de la plataforma.
    $this->actingAs($this->admin)->getJson($this->wsUrl)->assertOk();
    $ws = psMeWorkspace($this, $this->admin, $this->ws);
    expect($ws['role'])->toBe(WorkspaceRole::Admin->value)
        ->and($ws['support'])->toBeTrue()
        ->and($ws['support_via'])->toBe('platform')
        ->and($ws['abilities'])->toContain('manageWorkspace')->not->toContain('manageBilling', 'deleteWorkspace');

    // Lo que hace adentro queda con «Soporte de la plataforma (nombre)», y el dueño lo encuentra en el filtro de personas.
    $this->actingAs($this->admin)->patchJson($this->wsUrl, ['name' => 'Pinturas La 14 SAS'])->assertOk();
    $log = $this->actingAs($this->clientOwner)->getJson("{$this->wsUrl}/audit-logs")->assertOk();
    $entered = collect($log->json('data'))->firstWhere('action', 'support.platform_entered');
    $edit = collect($log->json('data'))->firstWhere('action', 'workspace.updated');
    expect($entered['actor']['kind'])->toBe('platform_support')
        ->and($entered['actor']['name'])->toBe('Soporte de la plataforma (Ana Plataforma)')
        ->and($entered['label'])->toBe('Entró al negocio como soporte de la plataforma')
        ->and($edit['actor']['kind'])->toBe('platform_support')
        ->and($edit['actor']['name'])->toBe('Soporte de la plataforma (Ana Plataforma)');
    $person = collect($log->json('meta.people'))->firstWhere('id', $this->admin->publicId());
    expect($person['kind'])->toBe('platform_support');

    // El tipo «Soporte de la agencia o de la plataforma» trae su entrada.
    $byType = $this->actingAs($this->clientOwner)->getJson("{$this->wsUrl}/audit-logs?type=agency_support")->assertOk()->json('data');
    expect(collect($byType)->pluck('action')->all())->toContain('support.platform_entered');
});

it('la lista de la plataforma muestra sus entradas abiertas con el motivo y hasta cuándo', function () {
    psEnter($this)->assertCreated();
    $list = $this->actingAs($this->admin)->getJson('/api/platform/support')->assertOk()->json('data');

    expect($list)->toHaveCount(1)
        ->and($list[0]['workspace_id'])->toBe($this->ws->publicId())
        ->and($list[0]['workspace_name'])->toBe('Pinturas La 14')
        ->and($list[0]['reason'])->toBe('No le llegan los mensajes de WhatsApp')
        ->and($list[0]['expires_at'])->not->toBeNull();
});

it('«Salir del soporte» cierra la entrada, deja de ver el negocio y lo anota', function () {
    psEnter($this)->assertCreated();
    $this->travel(12)->minutes();
    $this->actingAs($this->admin)->deleteJson($this->enterUrl)->assertOk()->assertJsonPath('closed', true);

    $this->actingAs($this->admin)->getJson($this->wsUrl)->assertNotFound();
    expect(psMeWorkspace($this, $this->admin, $this->ws))->toBeNull()
        ->and(SupportSession::withoutWorkspaceScope()->where('user_id', $this->admin->id)->sole()->closed_at)->not->toBeNull();
    $left = DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'support.platform_left')->sole();
    expect(json_decode((string) $left->changes, true))->toMatchArray(['minutes_inside' => 12]);

    // Salir otra vez no hace nada.
    $this->actingAs($this->admin)->deleteJson($this->enterUrl)->assertOk()->assertJsonPath('closed', false);
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'support.platform_left')->count())->toBe(1);
});

it('vence tras una hora sin actividad y la actividad la mantiene abierta', function () {
    psEnter($this)->assertCreated();
    $this->travel(50)->minutes();
    $this->actingAs($this->admin)->getJson($this->wsUrl)->assertOk();
    $this->travel(50)->minutes();
    // 100 minutos desde la entrada, pero 50 desde la última actividad: sigue adentro.
    $this->actingAs($this->admin)->getJson($this->wsUrl)->assertOk();
    $this->travel(61)->minutes();
    $this->actingAs($this->admin)->getJson($this->wsUrl)->assertNotFound();
    expect($this->actingAs($this->admin)->getJson('/api/platform/support')->json('data'))->toBe([]);
});

it('vence a las ocho horas aunque siga trabajando', function () {
    psEnter($this)->assertCreated();
    for ($i = 0; $i < 9; $i++) {
        $this->travel(55)->minutes();
        $this->actingAs($this->admin)->getJson($this->wsUrl);
    }
    // 8 h 15 min después de entrar, con actividad cada 55 minutos.
    $this->actingAs($this->admin)->getJson($this->wsUrl)->assertNotFound();

    // Con un motivo nuevo vuelve a entrar; la entrada vieja no se reabre.
    psEnter($this, reason: 'Sigue revisando el agente con IA')->assertCreated();
    $this->actingAs($this->admin)->getJson($this->wsUrl)->assertOk();
    expect(SupportSession::withoutWorkspaceScope()->where('user_id', $this->admin->id)->count())->toBe(2);
});

it('entrar otra vez al mismo negocio cierra la entrada anterior: cada motivo es una sesión', function () {
    psEnter($this)->assertCreated();
    psEnter($this, reason: 'Ahora revisa la tienda conectada')->assertCreated();

    $sessions = SupportSession::withoutWorkspaceScope()->where('user_id', $this->admin->id)->orderBy('started_at')->orderBy('id')->get();
    expect($sessions)->toHaveCount(2)
        ->and($sessions->whereNull('closed_at'))->toHaveCount(1)
        ->and($sessions->whereNull('closed_at')->first()->reason)->toBe('Ahora revisa la tienda conectada');
});

it('pide la verificación en dos pasos para entrar y sin ella no deja usar una entrada abierta', function () {
    $noTwoFactor = User::factory()->create(['is_platform_admin' => true]);
    psEnter($this, $noTwoFactor)->assertForbidden()->assertJsonPath('error', 'two_factor_required');
    expect(SupportSession::withoutWorkspaceScope()->count())->toBe(0);

    // Si apaga la verificación después de entrar, la entrada deja de valer.
    psEnter($this)->assertCreated();
    $this->admin->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    $this->actingAs($this->admin->fresh())->getJson($this->wsUrl)->assertNotFound();
});

it('solo quien administra la plataforma puede entrar', function () {
    $someone = $this->userWith2fa(['name' => 'Pedro Curioso']);
    psEnter($this, $someone)->assertForbidden();
    $this->actingAs($someone)->getJson('/api/platform/support')->assertForbidden();
    $this->actingAs($someone)->deleteJson($this->enterUrl)->assertForbidden();
    $this->actingAs($someone)->getJson($this->wsUrl)->assertNotFound();
});

it('pide un motivo de verdad', function () {
    psEnter($this, reason: '')->assertUnprocessable()->assertJsonValidationErrors('reason');
    psEnter($this, reason: 'eh')->assertUnprocessable()->assertJsonValidationErrors('reason');
    psEnter($this, reason: str_repeat('a', PlatformSupport::REASON_MAX + 1))->assertUnprocessable()->assertJsonValidationErrors('reason');
    expect(SupportSession::withoutWorkspaceScope()->count())->toBe(0);
});

it('no entra a un negocio cerrado ni a uno que no existe', function () {
    DB::table('workspaces')->where('id', $this->ws->id)->update(['status' => 'closed', 'closed_at' => now()]);
    psEnter($this)->assertUnprocessable()->assertJsonValidationErrors('reason');

    $this->actingAs($this->admin)->postJson('/api/platform/workspaces/ws_NOEXISTE/support', ['reason' => 'Revisar algo'])->assertNotFound();
    expect(SupportSession::withoutWorkspaceScope()->count())->toBe(0);
});

it('si ya es del equipo del negocio entra como siempre, sin entrada de soporte', function () {
    $this->ws->users()->attach($this->admin->id, ['role' => WorkspaceRole::Viewer->value]);
    $res = psEnter($this)->assertOk();

    expect($res->json('support_session'))->toBeNull()
        ->and(SupportSession::withoutWorkspaceScope()->count())->toBe(0)
        ->and(psMeWorkspace($this, $this->admin, $this->ws)['support_via'])->toBeNull();
});

it('la franja de la agencia sigue igual y dice que es soporte de la agencia', function () {
    $w = AgencyWorld::make($this);
    $ws = psMeWorkspace($this, $w->member, $w->a);

    expect($ws['support'])->toBeTrue()->and($ws['support_via'])->toBe('agency');
});
