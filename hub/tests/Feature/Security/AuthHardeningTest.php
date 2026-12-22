<?php

use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Agency\AgencyWorld;

require_once __DIR__.'/../Bookings/BookingFixtures.php';
require_once __DIR__.'/../Api/ApiHelpers.php';

/*
 * Auditoría de seguridad (0.42.0): crear espacios de trabajo en la cuenta de una agencia, correos en minúsculas,
 * el guard de Sanctum solo para personas, los topes del inicio de sesión y la vuelta de Google Calendar con un
 * state de un solo uso amarrado a la sesión.
 */

/** Empieza la conexión de Google Calendar como $user y devuelve el state de la URL de Google. */
function ahGoogleState($test, User $user, BookingStaff $staff): string
{
    $url = $test->actingAs($user)->postJson("/api/w/{$test->ws->publicId()}/bookings/staff/{$staff->publicId()}/google")->assertOk()->json('url');
    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $q);

    return (string) $q['state'];
}

function ahCallback(string $state, string $extra = '&code=c0de'): string
{
    return '/p/_google/calendar/callback?state='.urlencode($state).$extra;
}

function ahConnected($test, BookingStaff $staff): bool
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => BookingStaff::query()->findOrFail($staff->id)->calendarConnected());
}

beforeEach(function () {
    $this->owner = $this->userWith2fa(['email' => 'ana@tienda.co', 'password' => 'Clave-Actual-2026']);
    $this->ws = $this->workspaceFor($this->owner);
});

it('el dueño de un cliente de una agencia no crea espacios de trabajo en la cuenta de la agencia', function () {
    $w = AgencyWorld::make($this);

    $this->actingAs($w->clientOwnerA)->postJson('/api/workspaces', ['name' => 'Sucursal', 'account_id' => 'acc_'.$w->agency->id])->assertForbidden();
    $this->actingAs($w->member)->postJson('/api/workspaces', ['name' => 'Cliente nuevo', 'account_id' => 'acc_'.$w->agency->id])->assertCreated();
    // En una cuenta directa, el dueño sí crea otro espacio de trabajo.
    $this->actingAs($this->owner)->postJson('/api/workspaces', ['name' => 'Segunda tienda', 'account_id' => 'acc_'.$this->ws->account_id])->assertCreated();
});

it('guarda el correo en minúsculas al cambiarlo y al registrarse, y no deja repetirlo con otras mayúsculas', function () {
    $this->userWith2fa(['email' => 'luis@tienda.co']);

    $this->actingAs($this->owner)->putJson('/auth/user/profile-information', ['name' => 'Ana', 'email' => ' Nuevo@Correo.CO ', 'current_password' => 'Clave-Actual-2026'])
        ->assertOk();
    // Desde la 0.81.0 el correo nuevo espera a que lo confirmen (AccountEmailChangeTest): aquí ya lo confirmó.
    expect($this->owner->refresh()->pending_email)->toBe('nuevo@correo.co');
    $this->owner->forceFill(['email' => 'nuevo@correo.co', 'pending_email' => null])->save();

    $this->actingAs($this->owner)->putJson('/auth/user/profile-information', ['name' => 'Ana', 'email' => 'LUIS@Tienda.co', 'current_password' => 'Clave-Actual-2026'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    expect($this->owner->refresh()->email)->toBe('nuevo@correo.co');

    $this->app['auth']->forgetGuards();
    config(['igr.registration_open' => true]);
    $register = fn (string $email) => $this->postJson('/auth/register', [
        'name' => 'Persona', 'email' => $email, 'password' => 'Clave-segura-2026', 'password_confirmation' => 'Clave-segura-2026',
    ]);
    $register('LUIS@tienda.co')->assertUnprocessable()->assertJsonValidationErrors('email');
    $register('Nueva@Tienda.CO')->assertCreated();
    expect(User::query()->where('email', 'nueva@tienda.co')->exists())->toBeTrue();
});

it('un token de la API pública no entra a las rutas de las personas', function () {
    apiEntitlements();
    [$plain] = apiToken($this->ws, ['contacts:read']);
    expect($plain)->toStartWith('igr_');

    // El token sirve en la API pública…
    $this->getJson('/api/v1/me', apiHeaders($plain))->assertOk();
    // …pero no en la SPA, ni tal cual ni sin el prefijo (que es un token de Sanctum válido).
    foreach ([$plain, substr($plain, 4)] as $token) {
        $this->getJson('/api/me', apiHeaders($token))->assertUnauthorized();
        $this->getJson("/api/w/{$this->ws->publicId()}", apiHeaders($token))->assertUnauthorized();
        $this->app['auth']->forgetGuards();
    }
});

it('limita los intentos de inicio de sesión desde una IP con muchos correos', function () {
    $try = fn (int $i) => $this->postJson('/auth/login', ['email' => "persona{$i}@tienda.co", 'password' => 'no-es']);
    for ($i = 1; $i <= 50; $i++) {
        $try($i)->assertUnprocessable();
    }
    $try(51)->assertStatus(429);
    // Desde otra IP se puede intentar.
    $this->withServerVariables(['REMOTE_ADDR' => '10.9.8.7'])->postJson('/auth/login', ['email' => 'otra@tienda.co', 'password' => 'no-es'])->assertUnprocessable();
});

it('limita los intentos de inicio de sesión de un correo desde muchas IP', function () {
    $try = fn (int $i) => $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i])
        ->postJson('/auth/login', ['email' => 'ANA@tienda.co', 'password' => 'no-es']);
    for ($i = 1; $i <= 20; $i++) {
        $try($i)->assertUnprocessable();
    }
    $try(21)->assertStatus(429);
    // Con la contraseña correcta tampoco: el correo quedó frenado (sin importar mayúsculas).
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])->postJson('/auth/login', ['email' => 'ana@tienda.co', 'password' => 'Clave-Actual-2026'])->assertStatus(429);
});

describe('vuelta de Google Calendar', function () {
    beforeEach(function () {
        config(['igr-bookings.google.client_id' => 'cid', 'igr-bookings.google.client_secret' => 'secret']);
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'at', 'refresh_token' => 'rt', 'expires_in' => 3600])]);
        $this->staff = bookingStaff($this->ws);
        $this->panel = rtrim((string) config('app.url'), '/')."/w/{$this->ws->publicId()}/agenda?pestana=personas&google=";
        $this->home = rtrim((string) config('app.url'), '/').'/';
    });

    it('solo la acepta la sesión de quien empezó y una sola vez', function () {
        $state = ahGoogleState($this, $this->owner, $this->staff);

        // Sin sesión no se acepta, y el state queda gastado.
        $this->app['auth']->forgetGuards();
        $this->get(ahCallback($state))->assertRedirect($this->home);
        $this->actingAs($this->owner)->get(ahCallback($state))->assertRedirect($this->home);

        // Otra persona con sesión tampoco.
        $state = ahGoogleState($this, $this->owner, $this->staff);
        $this->actingAs($this->userWith2fa())->get(ahCallback($state))->assertRedirect($this->home);
        $this->actingAs($this->owner)->get(ahCallback($state))->assertRedirect($this->home);
        expect(ahConnected($this, $this->staff))->toBeFalse();
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'oauth2.googleapis.com/token'));

        // Quien empezó conecta una vez; repetir la vuelta ya no sirve.
        $state = ahGoogleState($this, $this->owner, $this->staff);
        $this->actingAs($this->owner)->get(ahCallback($state))->assertRedirect($this->panel.'ok');
        expect(ahConnected($this, $this->staff))->toBeTrue();
        $this->actingAs($this->owner)->get(ahCallback($state, '&code=otra'))->assertRedirect($this->home);
        Http::assertSentCount(1);
        expect(DB::table('audit_logs')->where('action', 'booking_staff.calendar_connected')->where('user_id', $this->owner->id)->count())->toBe(1);
    });

    it('pide seguir pudiendo manejar la agenda y respeta la cancelación', function () {
        $state = ahGoogleState($this, $this->owner, $this->staff);
        $this->ws->users()->updateExistingPivot($this->owner->id, ['role' => 'marketing']);
        $this->actingAs($this->owner->refresh())->get(ahCallback($state))->assertRedirect($this->panel.'error&motivo=forbidden');
        expect(ahConnected($this, $this->staff))->toBeFalse();

        $this->ws->users()->updateExistingPivot($this->owner->id, ['role' => 'owner']);
        $state = ahGoogleState($this, $this->owner->refresh(), $this->staff);
        $this->actingAs($this->owner)->get(ahCallback($state, '&error=access_denied'))->assertRedirect($this->panel.'cancelado');
        expect(ahConnected($this, $this->staff))->toBeFalse();
        Http::assertNothingSent();
    });
});
