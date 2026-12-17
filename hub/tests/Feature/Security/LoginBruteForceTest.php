<?php

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use App\Support\Auth\DeviceTrust;
use App\Support\Auth\EmailKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;

/*
 * Auditoría de seguridad 0.67.0, frente A: fuerza bruta en el ingreso y en la verificación en dos pasos (A3, A4, A8, A9).
 * Los topes cuentan solo los fallos, por cuenta y por red; un navegador donde la persona ya entró va en otro balde.
 */

beforeEach(function () {
    Notification::fake();
    $this->ana = User::factory()->create(['email' => 'ana@tienda.co', 'password' => 'Clave-Actual-2026', 'created_at' => now()->subDays(30)]);
});

/** Cierra la sesión de la prueba (el guard y la sesión en memoria). */
function lbfOut(): void
{
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
}

function lbfLogin(object $test, string $email, string $password, string $ip = '190.85.12.34'): object
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/auth/login', ['email' => $email, 'password' => $password]);
}

it('cuenta solo los fallos: entrar bien no gasta el tope (A3, A8)', function () {
    for ($i = 1; $i <= 8; $i++) {
        lbfLogin($this, 'ana@tienda.co', 'Clave-Actual-2026')->assertOk();
        lbfOut();
    }
    for ($i = 1; $i <= 5; $i++) {
        lbfLogin($this, 'ana@tienda.co', 'no-es')->assertUnprocessable();
    }
    $res = lbfLogin($this, 'ana@tienda.co', 'no-es')->assertStatus(429)->assertJsonPath('error', 'rate_limited');
    expect($res->headers->get('Retry-After'))->not->toBeNull()
        ->and((string) $res->json('message'))->toContain('Espera');
});

it('cuenta los fallos también sin pedir JSON', function () {
    for ($i = 1; $i <= 5; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '190.85.12.34'])->post('/auth/login', ['email' => 'ana@tienda.co', 'password' => 'no-es'])->assertUnprocessable();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '190.85.12.34'])->post('/auth/login', ['email' => 'ana@tienda.co', 'password' => 'no-es'])->assertStatus(429);
});

it('quien prueba contraseñas desde muchas redes no deja fuera al dueño en su navegador (A8)', function () {
    // Ana entra una vez desde su computador: el navegador queda marcado.
    $device = lbfLogin($this, 'ana@tienda.co', 'Clave-Actual-2026')->assertOk()->getCookie(DeviceTrust::COOKIE);
    expect($device)->not->toBeNull();
    lbfOut();

    // Un atacante llena el balde de la cuenta desde 21 redes.
    for ($i = 1; $i <= 20; $i++) {
        lbfLogin($this, 'ana@tienda.co', 'no-es', '10.0.0.'.$i)->assertUnprocessable();
    }
    lbfLogin($this, 'ana@tienda.co', 'no-es', '10.0.0.99')->assertStatus(429);
    // Con la contraseña correcta, desde un navegador sin la marca, tampoco entra.
    lbfLogin($this, 'ana@tienda.co', 'Clave-Actual-2026', '10.0.1.1')->assertStatus(429);

    // Ana, en su navegador de siempre, sí entra.
    $this->withCredentials()->withCookie(DeviceTrust::COOKIE, (string) $device->getValue());
    lbfLogin($this, 'ana@tienda.co', 'Clave-Actual-2026')->assertOk();
});

it('el correo con caracteres invisibles se rechaza y cae en el mismo balde que el real (A9)', function () {
    $hidden = "an\u{200B}a@tienda.co";
    lbfLogin($this, $hidden, 'Clave-Actual-2026')->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Escribe el correo sin espacios ni caracteres invisibles.');

    // Cuatro fallos más con el correo real desde la misma red llenan el balde de 5 de esa cuenta.
    for ($i = 1; $i <= 4; $i++) {
        lbfLogin($this, 'ANA@tienda.co', 'no-es')->assertUnprocessable();
    }
    lbfLogin($this, 'ana@tienda.co', 'no-es')->assertStatus(429);

    // Todas las formas de escribir el mismo correo dan la misma clave.
    $key = EmailKey::key('ana@tienda.co');
    foreach (['ANA@tienda.co', ' ana@tienda.co ', "an\u{200B}a@tienda.co", "ana\u{FE0F}@tienda.co", 'ａｎａ@tienda.co', 'ána@tienda.co'] as $variant) {
        expect(EmailKey::key($variant))->toBe($key, $variant);
    }
    expect(EmailKey::key('ana2@tienda.co'))->not->toBe($key)
        ->and(EmailKey::hasHidden("an\u{200B}a@tienda.co"))->toBeTrue()
        ->and(EmailKey::hasHidden('ana@tienda.co'))->toBeFalse();
});

it('deja en el registro los muchos fallos de una cuenta, sin la contraseña (A11)', function () {
    for ($i = 1; $i <= 10; $i++) {
        lbfLogin($this, 'ana@tienda.co', 'contraseña-probada-'.$i, '10.1.0.'.$i)->assertUnprocessable();
    }
    $audit = DB::table('audit_logs')->where('action', 'user.login_failures')->first();
    expect($audit)->not->toBeNull()
        ->and($audit->user_id)->toBe($this->ana->id)
        ->and((string) $audit->changes)->not->toContain('contraseña-probada')
        ->and((string) $audit->changes)->not->toContain('10.1.0.10');
});

describe('verificación en dos pasos (A4)', function () {
    beforeEach(function () {
        $this->ana->forceFill([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => encrypt(json_encode(['codigo-uno', 'codigo-dos'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
        lbfLogin($this, 'ana@tienda.co', 'Clave-Actual-2026')->assertOk()->assertJsonPath('two_factor', true);
    });

    it('frena los códigos por minuto, por hora y por día, también los de recuperación', function () {
        $code = fn (array $body) => $this->withServerVariables(['REMOTE_ADDR' => '190.85.12.34'])->postJson('/auth/two-factor-challenge', $body);
        for ($i = 1; $i <= 5; $i++) {
            $code($i % 2 === 0 ? ['recovery_code' => 'no-es-'.$i] : ['code' => '00000'.$i])->assertUnprocessable();
        }
        $code(['code' => '000009'])->assertStatus(429);

        $this->travel(61)->seconds();
        for ($i = 1; $i <= 4; $i++) {
            $code(['code' => '11111'.$i])->assertUnprocessable();
        }
        // Al décimo fallo el reto se corta: hay que volver a escribir la contraseña, y le llega un aviso.
        $code(['code' => '222222'])->assertUnprocessable();
        $valid = app(Google2FA::class)->getCurrentOtp('JBSWY3DPEHPK3PXP');
        $code(['code' => $valid])->assertUnprocessable();
        $this->getJson('/api/me')->assertUnauthorized();
        Notification::assertSentTo($this->ana, SecurityNotice::class, fn (SecurityNotice $n) => $n->kind === 'two_factor_failures');
        expect(DB::table('audit_logs')->where('action', 'user.two_factor_failures')->where('user_id', $this->ana->id)->exists())->toBeTrue();

        // El tope por hora (15) sigue contando aunque vuelva a entrar con la contraseña. Sin pedir JSON también es un 422
        // que cuenta (antes, un error 500 que no contaba).
        $this->travel(61)->seconds();
        lbfLogin($this, 'ana@tienda.co', 'Clave-Actual-2026')->assertOk();
        for ($i = 1; $i <= 4; $i++) {
            $code(['code' => '33333'.$i])->assertUnprocessable();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '190.85.12.34'])->post('/auth/two-factor-challenge', ['code' => '333339'])->assertUnprocessable();
        $this->travel(61)->seconds();
        $code(['code' => '444444'])->assertStatus(429);
    });

    it('con el código correcto entra y se olvida el contador', function () {
        $this->postJson('/auth/two-factor-challenge', ['code' => '000001'])->assertUnprocessable();
        $this->postJson('/auth/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp('JBSWY3DPEHPK3PXP')])->assertNoContent();
        $this->getJson('/api/me')->assertOk();
    });
});
