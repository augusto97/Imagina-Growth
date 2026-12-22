<?php

use App\Domain\Platform\Http\PlatformTwoFactorResetController;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\UserSession;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use App\Domain\Workspaces\Support\AccountSecurity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Agency\AgencyWorld;

/*
 * Restablecer la verificación en dos pasos de quien perdió el celular (0.81.0, modulos.md M22): desde Plataforma → Clientes,
 * con motivo, contraseña y código de quien lo hace, o con `igr:two-factor:reset`. Es la llave de repuesto de una cuenta
 * ajena, así que aquí se prueba sobre todo lo que NO se puede.
 */

beforeEach(function () {
    Notification::fake();
    $this->admin = $this->userWith2fa(['name' => 'Ana Plataforma', 'is_platform_admin' => true, 'password' => 'Clave-Plataforma-26']);
    $this->owner = $this->userWith2fa(['name' => 'Laura Dueña', 'email' => 'laura@tienda.co', 'password' => 'Clave-Laura-2026']);
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
    $this->otp = function (): string {
        Cache::flush(); // un código no se usa dos veces: cada prueba parte de uno sin usar

        return app(Google2FA::class)->getCurrentOtp('JBSWY3DPEHPK3PXP');
    };
    $this->reset = fn (?User $target = null, array $body = [], ?User $as = null) => $this->actingAs($as ?? $this->admin)
        ->postJson('/api/platform/users/'.($target ?? $this->owner)->publicId().'/reset-two-factor', $body + [
            'reason' => 'Perdió el celular; la llamamos al número de siempre', 'password' => 'Clave-Plataforma-26', 'code' => ($this->otp)(),
        ]);
    $this->has2fa = fn (?User $user = null): bool => ($user ?? $this->owner)->fresh()->hasTwoFactorEnabled();
});

it('le quita la verificación, cierra todas sus sesiones, le avisa y queda en el registro del negocio', function () {
    $session = UserSession::query()->create(['user_id' => $this->owner->id, 'device_type' => 'mobile', 'os' => 'Android', 'browser' => 'Chrome', 'created_at' => now(), 'last_seen_at' => now()]);
    $this->owner->forceFill(['remember_token' => 'viejo'])->save();

    ($this->reset)()->assertOk()->assertJsonPath('user.two_factor', false)->assertJsonPath('sessions', 1);

    $owner = $this->owner->fresh();
    expect($owner->hasTwoFactorEnabled())->toBeFalse()->and($owner->two_factor_secret)->toBeNull()->and($owner->two_factor_recovery_codes)->toBeNull()
        ->and($owner->password)->toBe($this->owner->password)
        ->and($owner->remember_token)->not->toBe('viejo')
        ->and($session->fresh()->revoked_at)->not->toBeNull();
    Notification::assertSentTo($this->owner, SecurityNotice::class, fn (SecurityNotice $n) => $n->kind === 'two_factor_reset');

    // El dueño lo ve en su registro de actividad: quién, por qué y sin su correo completo.
    $log = DB::table('audit_logs')->where('action', 'support.platform_two_factor_reset')->sole();
    expect($log->workspace_id)->toBe($this->ws->id)->and($log->user_id)->toBe($this->admin->id)->and($log->subject_id)->toBe($this->owner->id)
        ->and((string) $log->changes)->not->toContain('laura@tienda.co');
    $this->flushSession();
    $row = collect($this->actingAs($this->addMember($this->ws, WorkspaceRole::Admin, true))->getJson("/api/w/{$this->ws->publicId()}/audit-logs")->assertOk()->json('data'))
        ->firstWhere('action', 'support.platform_two_factor_reset');
    expect($row['actor']['name'])->toBe('Soporte de la plataforma (Ana Plataforma)')
        ->and(collect($row['details'])->firstWhere('label', 'Motivo')['value'])->toStartWith('Perdió el celular');
});

it('al volver a entrar se le pide activarla otra vez, con cualquier rol y aunque la instalación no la exija; al activarla ya no', function (bool $required) {
    config(['igr.require_two_factor' => $required]);
    $agent = $this->userWith2fa(['email' => 'agente@tienda.co']);
    $this->ws->users()->attach($agent->id, ['role' => WorkspaceRole::Agent->value]);
    ($this->reset)($agent)->assertOk();

    $this->flushSession();
    $url = "/api/w/{$this->ws->publicId()}";
    $this->actingAs($agent->fresh())->getJson($url)->assertForbidden()->assertJsonPath('error', 'two_factor_required');
    $this->getJson('/api/me')->assertOk()->assertJsonPath('user.two_factor_reset', true);

    $agent->fresh()->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
    event(new TwoFactorAuthenticationConfirmed($agent->fresh()));
    $this->flushSession();
    $this->actingAs($agent->fresh())->getJson($url)->assertOk();
    $this->getJson('/api/me')->assertJsonPath('user.two_factor_reset', false);
    expect($agent->fresh()->two_factor_reset_at)->toBeNull();
    // Y si después la apaga por su cuenta, no se le vuelve a exigir por aquel restablecimiento.
    $agent->fresh()->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    $this->actingAs($agent->fresh())->getJson($url)->assertOk();
})->with(['la instalación la exige' => true, 'no la exige' => false]);

it('sin contraseña, sin código o sin motivo buenos no pasa nada', function (array $body, string $field) {
    ($this->reset)(null, $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(($this->has2fa)())->toBeTrue();
    Notification::assertNotSentTo($this->owner, SecurityNotice::class);
})->with([
    'contraseña equivocada' => [['password' => 'no-es'], 'password'],
    'código equivocado' => [['code' => '000000'], 'code'],
    'un código de recuperación no sirve' => [['code' => 'a-b'], 'code'],
    'sin código' => [['code' => ''], 'code'],
    'motivo muy corto' => [['reason' => 'ok'], 'reason'],
]);

it('el mismo código no sirve dos veces', function () {
    $other = $this->userWith2fa();
    $this->ws->users()->attach($other->id, ['role' => WorkspaceRole::Agent->value]);
    $code = ($this->otp)();
    ($this->reset)(null, ['code' => $code])->assertOk();
    $this->actingAs($this->admin)->postJson("/api/platform/users/{$other->publicId()}/reset-two-factor", ['reason' => 'También lo perdió', 'password' => 'Clave-Plataforma-26', 'code' => $code])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    expect(($this->has2fa)($other))->toBeTrue();
});

it('tras varios fallos se frena, queda en el registro y ni la contraseña buena pasa hasta la hora siguiente', function () {
    $post = fn (string $password, string $code) => $this->actingAs($this->admin)->postJson("/api/platform/users/{$this->owner->publicId()}/reset-two-factor",
        ['reason' => 'Perdió el celular', 'password' => $password, 'code' => $code]);
    for ($i = 0; $i < PlatformTwoFactorResetController::MAX_FAILURES; $i++) {
        $post('no-es', '123456')->assertUnprocessable();
    }
    $code = app(Google2FA::class)->getCurrentOtp('JBSWY3DPEHPK3PXP');
    $post('Clave-Plataforma-26', $code)->assertStatus(429);
    expect(($this->has2fa)())->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'platform.two_factor_reset_failures')->where('user_id', $this->admin->id)->count())->toBe(1);

    $this->travel(61)->minutes();
    $post('Clave-Plataforma-26', $code)->assertOk();
});

it('los fallos cuentan también para cerrar la sesión de quien prueba claves', function () {
    for ($i = 1; $i <= AccountSecurity::FAILURES; $i++) {
        RateLimiter::clear('two-factor-reset:'.$this->admin->id);
        $this->travel(1)->minutes();
        $this->actingAs($this->admin->fresh())->postJson("/api/platform/users/{$this->owner->publicId()}/reset-two-factor",
            ['reason' => 'Perdió el celular', 'password' => 'no-es', 'code' => '123456'])->assertUnprocessable();
    }
    Notification::assertSentTo($this->admin, SecurityNotice::class, fn (SecurityNotice $n) => $n->kind === 'password_check_failures');
    expect(($this->has2fa)())->toBeTrue();
});

it('a quien administra la plataforma no se le restablece desde el panel: solo con el comando', function () {
    $boss = $this->userWith2fa(['is_platform_admin' => true, 'email' => 'jefe@plataforma.co']);
    $this->ws->users()->attach($boss->id, ['role' => WorkspaceRole::Admin->value]);
    ($this->reset)($boss)->assertUnprocessable()->assertJsonPath('error', 'platform_admin');
    // Ni a uno mismo.
    ($this->reset)($this->admin)->assertNotFound();
    expect(($this->has2fa)($boss))->toBeTrue()->and(($this->has2fa)($this->admin))->toBeTrue();

    app('auth')->forgetGuards();
    $this->artisan('igr:two-factor:reset', ['email' => 'jefe@plataforma.co'])->expectsConfirmation("¿Quitar la verificación en dos pasos de {$boss->name} (jefe@plataforma.co) y cerrar todas sus sesiones?", 'no')->assertFailed();
    expect(($this->has2fa)($boss))->toBeTrue();
    $this->artisan('igr:two-factor:reset', ['email' => 'JEFE@plataforma.co', '--reason' => 'Perdió el celular', '--force' => true])->assertSuccessful();
    expect(($this->has2fa)($boss))->toBeFalse();
    Notification::assertSentTo($boss, SecurityNotice::class, fn (SecurityNotice $n) => $n->kind === 'two_factor_reset');
    expect(DB::table('audit_logs')->where('action', 'support.platform_two_factor_reset')->where('subject_id', $boss->id)->whereNull('user_id')->exists())->toBeTrue();
});

it('el comando no hace nada con un correo que no existe o sin la verificación activa', function () {
    $this->artisan('igr:two-factor:reset', ['email' => 'nadie@tienda.co', '--force' => true])->assertFailed();
    $plain = User::factory()->create();
    $this->artisan('igr:two-factor:reset', ['email' => $plain->email, '--force' => true])->assertSuccessful();
    expect($plain->fresh()->two_factor_reset_at)->toBeNull();
    Notification::assertNothingSent();
});

it('nadie más puede: ni el dueño del negocio, ni una agencia, ni un administrador de la plataforma sin 2FA', function () {
    $w = AgencyWorld::make($this);
    ($this->reset)($w->clientOwnerA, [], $w->owner)->assertForbidden();
    $this->flushSession();
    ($this->reset)($this->owner, [], $this->owner)->assertForbidden();
    $this->flushSession();
    ($this->reset)(null, [], User::factory()->create(['is_platform_admin' => true]))->assertForbidden();
    expect(($this->has2fa)())->toBeTrue()->and(($this->has2fa)($w->clientOwnerA))->toBeTrue();
});

it('la ficha del cliente ofrece restablecerla solo a quien la tiene activa, también al equipo de una agencia', function () {
    $w = AgencyWorld::make($this);
    $plain = $this->addMember($w->a, WorkspaceRole::Agent);
    $boss = $this->userWith2fa(['is_platform_admin' => true]);
    $w->a->users()->attach($boss->id, ['role' => WorkspaceRole::Admin->value]);
    $detail = $this->actingAs($this->admin)->getJson('/api/platform/accounts/'.$w->agency->publicId())->assertOk()->json('account');
    $members = collect(collect($detail['workspaces'])->firstWhere('id', $w->a->publicId())['members'])->pluck('can_reset_two_factor', 'id');
    expect($members[$w->clientOwnerA->publicId()])->toBeTrue()->and($members[$plain->publicId()])->toBeFalse()->and($members[$boss->publicId()])->toBeFalse();
    $team = collect($detail['account_users'])->pluck('can_reset_two_factor', 'id');
    expect($team[$w->member->publicId()])->toBeTrue();

    ($this->reset)($w->member)->assertOk();
    expect(($this->has2fa)($w->member))->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'support.platform_two_factor_reset')->whereIn('workspace_id', [$w->a->id, $w->b->id])->count())->toBe(2);
    ($this->reset)($plain)->assertUnprocessable()->assertJsonPath('error', 'not_enabled');
    ($this->reset)($this->userWith2fa())->assertNotFound();
});
