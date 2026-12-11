<?php

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\UserSession;
use App\Domain\Workspaces\Support\UserSessions;
use Illuminate\Support\Facades\DB;

/*
 * Sesiones activas (0.34.0, revisión de módulos A14, modulos.md M01): la SPA anota cada sesión (sin la IP completa),
 * Seguridad las lista y cierra una o todas las demás, con confirmación en la pantalla y en el registro de actividad.
 */

const USS_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

/** Una petición de la SPA (con sesión: Sanctum la abre para el dominio del panel). */
function ussSpa(object $test): object
{
    return $test->withHeaders(['Referer' => 'http://localhost/', 'User-Agent' => USS_CHROME])
        ->withServerVariables(['REMOTE_ADDR' => '190.85.12.34']);
}

/** Otra sesión abierta de la persona, en otro equipo. */
function ussOther(User $user, array $attributes = []): UserSession
{
    return UserSession::query()->create($attributes + [
        'user_id' => $user->id, 'device_type' => 'mobile', 'os' => 'Android', 'browser' => 'Chrome',
        'ip_hint' => '181.49.x.x', 'created_at' => now()->subHour(), 'last_seen_at' => now()->subMinutes(10),
    ]);
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2027, 1, 12)->setTime(10, 0));
});

it('anota la sesión de este equipo con el navegador y sin la IP completa', function () {
    $user = $this->userWith2fa();
    $this->actingAs($user);

    $res = ussSpa($this)->getJson('/api/me/sessions')->assertOk();

    expect($res->json('sessions'))->toHaveCount(1)
        ->and($res->json('sessions.0'))->toMatchArray(['current' => true, 'browser' => 'Chrome', 'os' => 'Windows', 'device_type' => 'desktop', 'ip_hint' => '190.85.x.x']);
    $row = DB::table('user_sessions')->where('user_id', $user->id)->first();
    expect(json_encode($row))->not->toContain('190.85.12.34')
        ->and($row->ip_hash)->toBe(hash_hmac('sha256', '190.85.12.34', (string) config('app.key')));
});

it('no anota nada en una petición sin sesión (un token de la API)', function () {
    $user = $this->userWith2fa();
    $this->actingAs($user);

    $this->getJson('/api/me/sessions')->assertOk()->assertJsonPath('sessions', []);

    expect(UserSession::query()->count())->toBe(0);
});

it('lista las demás sesiones abiertas y deja fuera las cerradas y las viejas', function () {
    $user = $this->userWith2fa();
    $other = ussOther($user);
    ussOther($user, ['revoked_at' => now()->subMinute()]);
    ussOther($user, ['last_seen_at' => now()->subDays(2)]);
    $this->actingAs($user);

    $res = ussSpa($this)->getJson('/api/me/sessions')->assertOk();

    expect(array_column($res->json('sessions'), 'id'))->toHaveCount(2)
        ->and($res->json('sessions.0.current'))->toBeTrue()
        ->and($res->json('sessions.1'))->toMatchArray(['id' => $other->publicId(), 'current' => false, 'os' => 'Android']);
});

it('cierra una sesión de otro equipo: queda en el registro y ese navegador sale en su siguiente petición', function () {
    $user = $this->userWith2fa(['remember_token' => 'token-de-antes']);
    $other = ussOther($user);
    $this->actingAs($user);
    ussSpa($this)->getJson('/api/me/sessions')->assertOk();

    ussSpa($this)->deleteJson('/api/me/sessions/'.$other->publicId())->assertOk()->assertJsonPath('closed', 1);

    expect($other->fresh()?->revoked_at)->not->toBeNull()
        ->and(DB::table('users')->where('id', $user->id)->value('remember_token'))->not->toBe('token-de-antes');
    $audit = DB::table('audit_logs')->where('action', 'user.session_closed')->first();
    expect($audit)->not->toBeNull()
        ->and($audit->user_id)->toBe($user->id)
        ->and($audit->workspace_id)->toBeNull()
        ->and(json_decode((string) $audit->changes, true))->toBe(['device' => 'Chrome en Android']);

    // El otro equipo vuelve: su sesión ya no sirve.
    ussSpa($this)->withSession([UserSessions::KEY => $other->id])->getJson('/api/me/sessions')
        ->assertStatus(401)->assertJsonPath('reason', 'session_revoked');
});

it('cierra las demás sesiones y deja la de este equipo', function () {
    $user = $this->userWith2fa();
    $a = ussOther($user);
    $b = ussOther($user, ['os' => 'iOS', 'browser' => 'Safari']);
    $this->actingAs($user);
    ussSpa($this)->getJson('/api/me/sessions')->assertOk();

    ussSpa($this)->postJson('/api/me/sessions/close-others')->assertOk()->assertJsonPath('closed', 2);

    expect($a->fresh()?->revoked_at)->not->toBeNull()
        ->and($b->fresh()?->revoked_at)->not->toBeNull();
    $left = ussSpa($this)->getJson('/api/me/sessions')->assertOk()->json('sessions');
    expect($left)->toHaveCount(1)->and($left[0]['current'])->toBeTrue();
    $audit = DB::table('audit_logs')->where('action', 'user.sessions_closed')->first();
    expect(json_decode((string) $audit->changes, true))->toBe(['count' => 2]);
});

it('la sesión de este equipo no se cierra desde la lista', function () {
    $user = $this->userWith2fa();
    $this->actingAs($user);
    $current = ussSpa($this)->getJson('/api/me/sessions')->json('sessions.0.id');

    ussSpa($this)->deleteJson('/api/me/sessions/'.$current)->assertStatus(422)->assertJsonPath('error', 'current_session');
    ussSpa($this)->deleteJson('/api/me/sessions/uss_01JXXXXXXXXXXXXXXXXXXXXXXX')->assertNotFound();
});

it('al cerrar sesión se borra la fila de este equipo', function () {
    $user = $this->userWith2fa();
    $this->actingAs($user);
    ussSpa($this)->getJson('/api/me/sessions')->assertOk();
    expect(UserSession::query()->count())->toBe(1);

    ussSpa($this)->postJson('/auth/logout')->assertSuccessful();

    expect(UserSession::query()->count())->toBe(0);
});

it('la pista de la IP deja solo los dos primeros bloques', function () {
    expect(UserSessions::ipHint('190.85.12.34'))->toBe('190.85.x.x')
        ->and(UserSessions::ipHint('2800:e2:1a80:12::5'))->toBe('2800:e2::…')
        ->and(UserSessions::ipHint('no-es-ip'))->toBeNull()
        ->and(UserSessions::ipHint(null))->toBeNull();
});
