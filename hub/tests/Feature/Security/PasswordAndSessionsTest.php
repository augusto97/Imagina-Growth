<?php

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\UserSession;
use App\Domain\Workspaces\Notifications\ResetPasswordNotification;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use App\Http\Responses\Auth\NeutralPasswordResetLinkResponse;
use App\Rules\NotCommonPassword;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;

require_once __DIR__.'/../Api/ApiHelpers.php';
require_once __DIR__.'/../Mcp/McpOAuthHelpers.php';

/*
 * Auditoría de seguridad 0.67.0, frente A: revisar la contraseña con sesión (A3, A17), olvidar y restablecer (A5, A1),
 * contraseñas fáciles (A10), cerrar sesiones y desconectar aplicaciones al cambiar la contraseña (A2, A19) y los avisos
 * de seguridad (A11).
 */

beforeEach(function () {
    Notification::fake();
    $this->ana = $this->userWith2fa(['email' => 'ana@tienda.co', 'name' => 'Ana Gómez', 'password' => 'Clave-Actual-2026']);
});

/** Otra sesión abierta de la persona, en otro equipo. */
function pasOther(User $user): UserSession
{
    return UserSession::query()->create([
        'user_id' => $user->id, 'device_type' => 'mobile', 'os' => 'Android', 'browser' => 'Chrome',
        'ip_hint' => '181.49.x.x', 'created_at' => now()->subHour(), 'last_seen_at' => now()->subMinutes(10),
    ]);
}

it('frena la confirmación de la contraseña y al décimo fallo cierra la sesión (A3)', function () {
    $this->ana->forceFill(['remember_token' => 'token-de-antes'])->save();
    $this->actingAs($this->ana);
    $confirm = fn (string $password) => $this->postJson('/auth/user/confirm-password', ['password' => $password]);
    for ($i = 1; $i <= 5; $i++) {
        $confirm('no-es-'.$i)->assertUnprocessable();
    }
    $confirm('no-es-6')->assertStatus(429)->assertJsonPath('error', 'rate_limited');

    $this->travel(61)->seconds();
    for ($i = 1; $i <= 4; $i++) {
        $confirm('otra-'.$i)->assertUnprocessable();
    }
    $confirm('la-decima')->assertUnprocessable();

    // La sesión se cerró, el token de «recordarme» cambió y llegó el aviso.
    $this->getJson('/api/me')->assertUnauthorized();
    expect(DB::table('users')->where('id', $this->ana->id)->value('remember_token'))->not->toBe('token-de-antes')
        ->and(DB::table('audit_logs')->where('action', 'user.password_check_failures')->where('user_id', $this->ana->id)->exists())->toBeTrue();
    Notification::assertSentTo($this->ana, SecurityNotice::class, fn (SecurityNotice $n) => $n->kind === 'password_check_failures');
});

it('una contraseña nueva que no cumple las reglas no cuenta como fallo; la actual equivocada sí', function () {
    $this->actingAs($this->ana);
    $update = fn (string $current, string $new) => $this->putJson('/auth/user/password', ['current_password' => $current, 'password' => $new, 'password_confirmation' => $new]);
    for ($i = 1; $i <= 7; $i++) {
        $update('Clave-Actual-2026', 'corta'.$i)->assertUnprocessable()->assertJsonValidationErrors('password')->assertJsonMissingValidationErrors('current_password');
    }
    for ($i = 1; $i <= 5; $i++) {
        $update('no-es', 'Lirio-7-mar-'.$i)->assertUnprocessable()->assertJsonValidationErrors('current_password');
    }
    $update('no-es', 'Lirio-7-mar')->assertStatus(429);
});

it('la confirmación de la contraseña dura 15 minutos, no 3 horas (A17)', function () {
    expect(config('auth.password_timeout'))->toBe(900);
    $this->actingAs($this->ana->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->refresh());

    $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])
        ->postJson('/auth/user/two-factor-authentication')->assertStatus(423);
    $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(10)->unix()])
        ->postJson('/auth/user/two-factor-authentication')->assertOk();
});

it('olvidé mi contraseña responde igual exista o no la cuenta, por la cola y con tope por correo (A5)', function () {
    $known = $this->postJson('/auth/forgot-password', ['email' => 'ana@tienda.co'])->assertOk()->json();
    $unknown = $this->postJson('/auth/forgot-password', ['email' => 'nadie@tienda.co'])->assertOk()->json();
    expect($known)->toBe($unknown)
        ->and($known['message'])->toBe(NeutralPasswordResetLinkResponse::message())
        ->and(new ResetPasswordNotification('x'))->toBeInstanceOf(ShouldQueue::class);
    Notification::assertSentTo($this->ana, ResetPasswordNotification::class);

    // Tres por hora para un correo, escrito como sea.
    $this->withServerVariables(['REMOTE_ADDR' => '10.5.0.1'])->postJson('/auth/forgot-password', ['email' => 'ANA@tienda.co'])->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '10.5.0.2'])->postJson('/auth/forgot-password', ['email' => ' ana@tienda.co '])->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '10.5.0.3'])->postJson('/auth/forgot-password', ['email' => 'ana@tienda.co'])->assertStatus(429);
});

it('restablecer con un enlace malo da un solo error, exista o no la cuenta (A5)', function () {
    $bad = fn (string $email) => $this->postJson('/auth/reset-password', ['token' => str_repeat('a', 64), 'email' => $email, 'password' => 'Lirio-7-mar', 'password_confirmation' => 'Lirio-7-mar']);
    $a = $bad('ana@tienda.co')->assertUnprocessable()->json('errors');
    $b = $bad('nadie@tienda.co')->assertUnprocessable()->json('errors');
    expect($a)->toBe($b)->and(array_keys($a))->toBe(['email']);
});

it('restablecer cierra todas las sesiones, desconecta Claude y avisa (A2, A19, A11)', function () {
    apiEntitlements(perMinute: 300);
    mcpOAuthKeys();
    $ws = $this->workspaceFor($this->ana);
    $clientId = mcpRegister($this);
    $this->actingAs($this->ana);
    $access = (string) mcpExchange($this, $clientId, mcpCode(mcpApprove($this, $clientId, $ws->publicId())))->assertOk()->json('access_token');
    $this->postJson('/api/mcp', mcpInit(), apiHeaders($access))->assertOk();
    $other = pasOther($this->ana);
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();

    $token = Password::broker()->createToken($this->ana->refresh());
    $this->postJson('/auth/reset-password', ['token' => $token, 'email' => 'ana@tienda.co', 'password' => 'Lirio-7-mar', 'password_confirmation' => 'Lirio-7-mar'])->assertOk();

    expect($other->fresh()?->revoked_at)->not->toBeNull()
        ->and(Hash::check('Lirio-7-mar', (string) $this->ana->refresh()->password))->toBeTrue();
    $this->postJson('/api/mcp', mcpInit(), apiHeaders($access))->assertUnauthorized();
    $changes = json_decode((string) DB::table('audit_logs')->where('action', 'user.password_reset')->value('changes'), true);
    expect($changes['apps'])->toBe(1)->and($changes['sessions'])->toBeGreaterThanOrEqual(1);
    Notification::assertSentTo($this->ana, SecurityNotice::class, fn (SecurityNotice $n) => $n->kind === 'password_reset');
});

it('cambiar la contraseña cierra las otras sesiones y deja este equipo dentro (A2, A11)', function () {
    $other = pasOther($this->ana);
    $recaller = auth()->guard('web')->getRecallerName();
    $this->ana->forceFill(['remember_token' => 'token-de-antes'])->save();
    $oldCookie = $this->ana->id.'|token-de-antes|'.auth()->guard('web')->hashPasswordForCookie((string) $this->ana->password);
    $this->actingAs($this->ana->refresh());

    $this->putJson('/auth/user/password', ['current_password' => 'Clave-Actual-2026', 'password' => 'Lirio-7-mar', 'password_confirmation' => 'Lirio-7-mar'])->assertOk();

    $this->getJson('/api/me')->assertOk();
    expect($other->fresh()?->revoked_at)->not->toBeNull();
    Notification::assertSentTo($this->ana, SecurityNotice::class, fn (SecurityNotice $n) => $n->kind === 'password_changed');

    // Otro navegador con la cookie de «recordarme» de antes ya no entra.
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    $this->withCredentials()->withHeaders(['Referer' => 'http://localhost/'])->withCookie($recaller, $oldCookie)->getJson('/api/me')->assertUnauthorized();
});

it('una cookie de «recordarme» de antes de un cambio de contraseña ya no servía en Laravel 13 (A2, lo que ya estaba bien)', function () {
    $recaller = auth()->guard('web')->getRecallerName();
    $this->ana->forceFill(['remember_token' => 'token-fijo'])->save();
    $cookie = $this->ana->id.'|token-fijo|'.auth()->guard('web')->hashPasswordForCookie((string) $this->ana->password);
    $this->withCredentials()->withHeaders(['Referer' => 'http://localhost/'])->withCookie($recaller, $cookie)->getJson('/api/me')->assertOk();
    app('auth')->forgetGuards();

    // Sin tocar el token, solo con otra contraseña: la cookie lleva un HMAC de la contraseña y deja de servir.
    $this->ana->forceFill(['password' => Hash::make('Lirio-7-mar')])->save();
    $this->withCredentials()->withHeaders(['Referer' => 'http://localhost/'])->withCookie($recaller, $cookie)->getJson('/api/me')->assertUnauthorized();
});

it('«Cerrar las demás sesiones» también desconecta las aplicaciones conectadas (A19)', function () {
    apiEntitlements(perMinute: 300);
    mcpOAuthKeys();
    $ws = $this->workspaceFor($this->ana);
    $clientId = mcpRegister($this);
    $this->actingAs($this->ana);
    $access = (string) mcpExchange($this, $clientId, mcpCode(mcpApprove($this, $clientId, $ws->publicId())))->assertOk()->json('access_token');

    $this->withHeaders(['Referer' => 'http://localhost/'])->postJson('/api/me/sessions/close-others')->assertOk()->assertJsonPath('apps', 1);
    $this->postJson('/api/mcp', mcpInit(), apiHeaders($access))->assertUnauthorized();
});

it('restablecer una cuenta sin correo verificado le quita la 2FA que pudo poner otra persona (A1)', function () {
    $unverified = $this->userWith2fa(['email' => 'nueva@tienda.co', 'email_verified_at' => null]);
    $token = Password::broker()->createToken($unverified);
    $this->postJson('/auth/reset-password', ['token' => $token, 'email' => 'nueva@tienda.co', 'password' => 'Lirio-7-mar', 'password_confirmation' => 'Lirio-7-mar'])->assertOk();
    $unverified->refresh();
    expect($unverified->two_factor_secret)->toBeNull()
        ->and($unverified->email_verified_at)->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'user.two_factor_reset_by_email')->where('user_id', $unverified->id)->exists())->toBeTrue();

    // Con el correo ya verificado, restablecer no toca la 2FA.
    $token = Password::broker()->createToken($this->ana);
    $this->postJson('/auth/reset-password', ['token' => $token, 'email' => 'ana@tienda.co', 'password' => 'Lirio-7-mar', 'password_confirmation' => 'Lirio-7-mar'])->assertOk();
    expect($this->ana->refresh()->two_factor_secret)->not->toBeNull();
});

it('avisa por correo cuando cambia la 2FA, el correo o se entra desde un equipo nuevo (A11)', function () {
    event(new TwoFactorAuthenticationConfirmed($this->ana));
    Notification::assertSentTo($this->ana, SecurityNotice::class, fn (SecurityNotice $n) => $n->kind === 'two_factor_enabled');
    expect(DB::table('audit_logs')->where('action', 'user.two_factor_enabled')->exists())->toBeTrue();

    $this->actingAs($this->ana)->putJson('/auth/user/profile-information', ['name' => 'Ana', 'email' => 'ana.nueva@tienda.co', 'current_password' => 'Clave-Actual-2026'])->assertOk();
    // El aviso va al correo de siempre, sin el nuevo completo. Desde la 0.81.0 sale al pedirlo; al confirmarlo va
    // `email_changed` (AccountEmailChangeTest).
    Notification::assertSentTo($this->ana, SecurityNotice::class, fn (SecurityNotice $n) => $n->kind === 'email_change_requested'
        && ! str_contains(json_encode($n->context), 'ana.nueva@tienda.co'));
    expect($this->ana->refresh()->email)->toBe('ana@tienda.co');

    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    $luis = User::factory()->create(['email' => 'luis@tienda.co', 'password' => 'Clave-Actual-2026', 'created_at' => now()->subDays(40)]);
    $device = $this->postJson('/auth/login', ['email' => 'luis@tienda.co', 'password' => 'Clave-Actual-2026'])->assertOk()->getCookie('igr_device');
    Notification::assertSentToTimes($luis, SecurityNotice::class, 1);
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    // Desde el mismo navegador, no se repite.
    $this->withCredentials()->withCookie('igr_device', (string) $device?->getValue())->postJson('/auth/login', ['email' => 'luis@tienda.co', 'password' => 'Clave-Actual-2026'])->assertOk();
    Notification::assertSentToTimes($luis, SecurityNotice::class, 1);
});

it('rechaza contraseñas comunes, secuencias y datos de la persona, sin llamar a nadie (A10)', function () {
    foreach (['password123', 'Contraseña2024', 'Colombia2026!', 'qwertyuiop', 'aaaaaaaaaaaa', '1234567890', 'abcabcabcabc', 'P@ssw0rd2026', 'Te-amo-1234', 'clave123456', 'Millonarios10'] as $weak) {
        expect(NotCommonPassword::isWeak($weak))->toBeTrue($weak);
    }
    expect(NotCommonPassword::isWeak('Augusto2026!', ['augusto@tienda.co', 'Augusto Pérez']))->toBeTrue()
        ->and(NotCommonPassword::isWeak('Perez-2026', ['augusto@tienda.co', 'Augusto Pérez']))->toBeTrue();
    foreach (['Lirio-7-mar', 'tres palabras azules 9', 'Nevera roja 2031', 'Clave-segura-2026'] as $strong) {
        expect(NotCommonPassword::isWeak($strong, ['augusto@tienda.co', 'Augusto Pérez']))->toBeFalse($strong);
    }

    config(['igr.registration_open' => true]);
    $this->postJson('/auth/register', ['name' => 'Ana', 'email' => 'otra@tienda.co', 'password' => 'Colombia2026!', 'password_confirmation' => 'Colombia2026!'])
        ->assertUnprocessable()->assertJsonPath('errors.password.0', 'Esa contraseña es muy fácil de adivinar. Usa una frase que solo tú conozcas, por ejemplo tres palabras y un número.');
});

it('quien acaba de crear su cuenta activa la verificación en dos pasos sin repetir la contraseña; a los 15 minutos, sí (0.84.0)', function () {
    config(['igr.registration_open' => true]);
    $this->postJson('/auth/register', ['name' => 'Sara', 'email' => 'sara@clinica.co', 'password' => 'Lirio-7-mar', 'password_confirmation' => 'Lirio-7-mar'])->assertCreated();
    $this->postJson('/auth/user/two-factor-authentication')->assertOk();
    $this->getJson('/auth/user/two-factor-qr-code')->assertOk()->assertJsonStructure(['svg', 'url']);

    $this->travel(16)->minutes();
    $this->getJson('/auth/user/two-factor-qr-code')->assertStatus(423);
});

it('entrar con la contraseña no abre lo delicado: la verificación en dos pasos la vuelve a pedir', function () {
    User::factory()->create(['email' => 'luis@tienda.co', 'password' => 'Clave-Actual-2026']);
    $this->postJson('/auth/login', ['email' => 'luis@tienda.co', 'password' => 'Clave-Actual-2026'])->assertOk();
    $this->postJson('/auth/user/two-factor-authentication')->assertStatus(423);
});

it('si el ingreso venció en el segundo paso lo dice, en vez de culpar al código (0.84.0)', function () {
    $this->postJson('/auth/two-factor-challenge', ['code' => '123456'])->assertUnprocessable()
        ->assertJsonPath('errors.login.0', 'Tu ingreso venció. Vuelve a escribir tu correo y tu contraseña.');
    $this->postJson('/auth/login', ['email' => 'ana@tienda.co', 'password' => 'Clave-Actual-2026'])->assertOk()->assertJsonPath('two_factor', true);
    $this->postJson('/auth/two-factor-challenge', ['code' => '000000'])->assertUnprocessable()->assertJsonValidationErrors('code');
});
