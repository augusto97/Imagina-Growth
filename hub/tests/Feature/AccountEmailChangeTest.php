<?php

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Notifications\ConfirmEmailChange;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use App\Domain\Workspaces\Support\EmailChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

/*
 * S11: cambiar el correo de la cuenta pide la contraseña actual (el correo es con lo que se recupera la cuenta). Desde la
 * 0.81.0, además, el correo nuevo no reemplaza al de siempre hasta que se confirma con el enlace que le llega (EmailChange).
 */

beforeEach(function () {
    Notification::fake();
    $this->user = $this->userWith2fa(['email' => 'ana@tienda.co', 'name' => 'Ana', 'password' => 'Clave-Actual-2026']);
    $this->change = fn (string $email, array $extra = []) => $this->actingAs($this->user)->putJson('/auth/user/profile-information',
        $extra + ['name' => 'Ana', 'email' => $email, 'current_password' => 'Clave-Actual-2026']);
    // El token del último enlace que se mandó a ese correo, y el enlace tal como llega.
    $this->link = function (string $email): string {
        $url = '';
        Notification::assertSentOnDemand(ConfirmEmailChange::class, function (ConfirmEmailChange $n, array $channels, object $to) use ($email, &$url) {
            if ($to->routes['mail'] === $email) {
                $url = $n->toMail($to)->actionUrl;
            }

            return true;
        });

        return $url;
    };
    $this->token = fn (string $email): string => (string) last(explode('/', ($this->link)($email)));
});

it('no cambia el correo sin la contraseña actual o con una equivocada, y no dice si ese correo ya tiene cuenta', function () {
    User::factory()->create(['email' => 'otra@tienda.co']);
    foreach ([[], ['current_password' => 'no-es']] as $password) {
        $this->actingAs($this->user)->putJson('/auth/user/profile-information', ['name' => 'Ana', 'email' => 'otra@tienda.co'] + $password)
            ->assertUnprocessable()->assertJsonValidationErrors('current_password')->assertJsonMissingValidationErrors('email');
    }
    expect($this->user->refresh()->email)->toBe('ana@tienda.co')->and($this->user->pending_email)->toBeNull();
    Notification::assertNothingSent();
});

it('con la contraseña correcta sigue el correo de siempre hasta confirmar el nuevo, y al de siempre le llega un aviso', function () {
    ($this->change)(' Ana.Ruiz@Tienda.co ', ['name' => 'Ana Ruiz'])->assertOk();
    expect($this->user->refresh()->email)->toBe('ana@tienda.co')->and($this->user->name)->toBe('Ana Ruiz')
        ->and($this->user->pending_email)->toBe('ana.ruiz@tienda.co');
    $this->actingAs($this->user)->getJson('/api/me')->assertOk()->assertJsonPath('user.email', 'ana@tienda.co')->assertJsonPath('user.pending_email.email', 'ana.ruiz@tienda.co');
    Notification::assertSentTo($this->user, SecurityNotice::class, fn (SecurityNotice $n) => $n->kind === 'email_change_requested'
        && ! str_contains(json_encode($n->context), 'ana.ruiz@tienda.co'));

    $url = ($this->link)('ana.ruiz@tienda.co');
    expect($url)->toStartWith(rtrim((string) config('app.url'), '/').'/confirmar-correo/')
        // En la base solo queda el hash del enlace.
        ->and(DB::table('users')->where('id', $this->user->id)->value('pending_email_token'))->toBe(hash('sha256', ($this->token)('ana.ruiz@tienda.co')));

    $this->actingAs($this->user)->postJson('/api/me/email/confirm', ['token' => ($this->token)('ana.ruiz@tienda.co')])->assertOk()->assertJsonPath('email', 'ana.ruiz@tienda.co');
    $this->user->refresh();
    expect($this->user->email)->toBe('ana.ruiz@tienda.co')->and($this->user->email_verified_at)->not->toBeNull()
        ->and($this->user->pending_email)->toBeNull()->and($this->user->getAttribute('pending_email_token'))->toBeNull();
    Notification::assertSentOnDemand(SecurityNotice::class, fn (SecurityNotice $n, array $c, object $to) => $n->kind === 'email_changed' && $to->routes['mail'] === 'ana@tienda.co');
    foreach (['user.email_change_requested', 'user.email_changed'] as $action) {
        $log = DB::table('audit_logs')->where('action', $action)->sole();
        expect((string) $log->changes)->not->toContain('ana.ruiz@tienda.co')->not->toContain('ana@tienda.co');
    }
    // El enlace sirve una sola vez.
    $this->actingAs($this->user)->postJson('/api/me/email/confirm', ['token' => ($this->token)('ana.ruiz@tienda.co')])->assertUnprocessable();
});

it('cambiar solo el nombre (o el correo en mayúsculas) no pide la contraseña', function () {
    $this->actingAs($this->user)->putJson('/auth/user/profile-information', ['name' => 'Ana María', 'email' => 'ANA@tienda.co'])->assertOk();
    expect($this->user->refresh()->name)->toBe('Ana María')->and($this->user->email)->toBe('ana@tienda.co');
    Notification::assertNothingSent();
});

it('el enlace no le da la cuenta al dueño del buzón: hace falta la sesión de esa misma cuenta', function () {
    ($this->change)('correo-mal-escrito@tienda.co')->assertOk();
    $token = ($this->token)('correo-mal-escrito@tienda.co');
    app('auth')->forgetGuards();
    $this->postJson('/api/me/email/confirm', ['token' => $token])->assertUnauthorized();
    $this->actingAs(User::factory()->create())->postJson('/api/me/email/confirm', ['token' => $token])->assertUnprocessable()->assertJsonValidationErrors('token');
    expect($this->user->refresh()->email)->toBe('ana@tienda.co');
});

it('un enlace vencido, cancelado, reemplazado o pedido antes de cambiar la contraseña ya no sirve', function (string $how) {
    ($this->change)('nueva@tienda.co')->assertOk();
    $token = ($this->token)('nueva@tienda.co');
    match ($how) {
        'vencido' => $this->travel(EmailChange::HOURS * 60 + 1)->minutes(),
        'cancelado' => $this->actingAs($this->user)->deleteJson('/api/me/email')->assertOk(),
        'reemplazado' => ($this->change)('otra-mas@tienda.co')->assertOk(),
        'contraseña' => $this->actingAs($this->user)->putJson('/auth/user/password', ['current_password' => 'Clave-Actual-2026', 'password' => 'Lirio-7-mar', 'password_confirmation' => 'Lirio-7-mar'])->assertOk(),
    };
    $this->actingAs($this->user->refresh())->postJson('/api/me/email/confirm', ['token' => $token])->assertUnprocessable()->assertJsonValidationErrors('token');
    expect($this->user->refresh()->email)->toBe('ana@tienda.co');
    if ($how !== 'reemplazado') {
        $this->getJson('/api/me')->assertJsonPath('user.pending_email', null);
    }
})->with(['vencido', 'cancelado', 'reemplazado', 'contraseña']);

it('si otra persona tomó ese correo mientras tanto, no se cambia', function () {
    ($this->change)('nueva@tienda.co')->assertOk();
    $token = ($this->token)('nueva@tienda.co');
    User::factory()->create(['email' => 'nueva@tienda.co']);
    $this->actingAs($this->user)->postJson('/api/me/email/confirm', ['token' => $token])->assertUnprocessable()->assertJsonValidationErrors('token');
    expect($this->user->refresh()->email)->toBe('ana@tienda.co');
});

it('al confirmar, un enlace de «Olvidé mi contraseña» pedido con el correo de antes deja de servir', function () {
    ($this->change)('nueva@tienda.co')->assertOk();
    $reset = Password::broker()->createToken($this->user);
    $this->actingAs($this->user)->postJson('/api/me/email/confirm', ['token' => ($this->token)('nueva@tienda.co')])->assertOk();
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    foreach (['ana@tienda.co', 'nueva@tienda.co'] as $email) {
        $this->postJson('/auth/reset-password', ['token' => $reset, 'email' => $email, 'password' => 'Lirio-7-mar', 'password_confirmation' => 'Lirio-7-mar'])->assertUnprocessable();
    }
});

it('hay un tope de cambios por hora: no se usa para mandar correos ni para averiguar quién tiene cuenta', function () {
    User::factory()->create(['email' => 'ya-existe@tienda.co']);
    for ($i = 0; $i < EmailChange::PER_HOUR; $i++) {
        ($this->change)("prueba{$i}@tienda.co")->assertOk();
    }
    ($this->change)('ya-existe@tienda.co')->assertUnprocessable()->assertJsonPath('errors.email.0', 'Pediste el cambio varias veces seguidas. Espera una hora y vuelve a intentarlo.');
    $this->travel(61)->minutes();
    ($this->change)('ya-existe@tienda.co')->assertUnprocessable()->assertJsonPath('errors.email.0', 'Ese correo ya tiene una cuenta. Escribe otro.');
});

it('un mismo correo ajeno no recibe más de unos pocos enlaces por hora, aunque los pidan cuentas distintas', function () {
    for ($i = 0; $i < EmailChange::PER_HOUR_TO; $i++) {
        $this->flushSession();
        $other = User::factory()->create(['password' => 'Clave-Actual-2026']);
        $this->actingAs($other)->putJson('/auth/user/profile-information', ['name' => 'X', 'email' => 'victima@tienda.co', 'current_password' => 'Clave-Actual-2026'])->assertOk();
    }
    $this->flushSession();
    ($this->change)('victima@tienda.co')->assertUnprocessable()->assertJsonValidationErrors('email');
    Notification::assertSentOnDemandTimes(ConfirmEmailChange::class, EmailChange::PER_HOUR_TO);
});
