<?php

use App\Domain\Workspaces\Actions\InviteToWorkspace;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Mail\InvitationMail;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Notifications\ResetPasswordNotification;
use App\Support\Registration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

it('registra a una persona y le crea su primer espacio de trabajo como dueña', function () {
    config(['igr.registration_open' => true]);
    $this->postJson('/auth/register', [
        'name' => 'Augusto', 'email' => 'Dueno@Tienda.co', 'password' => 'Clave-segura-2026', 'password_confirmation' => 'Clave-segura-2026',
    ])->assertCreated();
    $user = User::query()->where('email', 'dueno@tienda.co')->firstOrFail();

    $res = $this->actingAs($user)->postJson('/api/workspaces', ['name' => 'Pinturas La 14', 'country' => 'CO', 'currency' => 'COP', 'timezone' => 'America/Bogota'])
        ->assertCreated()
        ->assertJsonPath('role', 'owner')
        ->assertJsonPath('requires_two_factor', true);
    expect($res->json('id'))->toStartWith('ws_');

    $this->getJson('/api/me')->assertOk()->assertJsonCount(1, 'workspaces')->assertJsonPath('user.two_factor_enabled', false);
    expect(DB::table('audit_logs')->where('action', 'workspace.created')->count())->toBe(1);
});

it('exige 2FA a owner y admin pero no a marketing (M01)', function () {
    $owner = User::factory()->create();
    $ws = $this->workspaceFor($owner);
    $marketing = $this->addMember($ws, WorkspaceRole::Marketing);
    $admin = $this->addMember($ws, WorkspaceRole::Admin);

    $this->actingAs($owner)->getJson("/api/w/{$ws->publicId()}")->assertForbidden()->assertJsonPath('error', 'two_factor_required');
    $this->actingAs($admin)->getJson("/api/w/{$ws->publicId()}")->assertForbidden();
    $this->actingAs($marketing)->getJson("/api/w/{$ws->publicId()}")->assertOk()->assertJsonPath('role', 'marketing');

    $owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
    $this->actingAs($owner->fresh())->getJson("/api/w/{$ws->publicId()}")->assertOk();
});

it('responde 404 a quien no es miembro, sin confirmar que el espacio existe', function () {
    $ws = $this->workspaceFor($this->userWith2fa());
    $this->actingAs($this->userWith2fa())->getJson("/api/w/{$ws->publicId()}")->assertNotFound();
    $this->actingAs($this->userWith2fa())->getJson('/api/w/ws_01JD3QF0A1B2C3D4E5F6G7H8J9')->assertNotFound();
});

it('da acceso a la agencia a todos los espacios de su cuenta', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $agency = $this->userWith2fa();
    $ws->account->users()->attach($agency->id, ['role' => 'agency_member']);

    $this->actingAs($agency)->getJson("/api/w/{$ws->publicId()}")->assertOk()->assertJsonPath('role', 'admin');
    $this->actingAs($agency)->postJson('/api/workspaces', ['name' => 'Cliente 2', 'account_id' => 'acc_'.$ws->account_id])->assertCreated();
    $this->actingAs($this->userWith2fa())->postJson('/api/workspaces', ['name' => 'Intruso', 'account_id' => 'acc_'.$ws->account_id])->assertForbidden();
});

it('solo owner y admin cambian los ajustes del espacio de trabajo', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $viewer = $this->addMember($ws, WorkspaceRole::Viewer);

    $this->actingAs($viewer)->patchJson("/api/w/{$ws->publicId()}", ['name' => 'Otro'])->assertForbidden();
    $this->actingAs($owner)->patchJson("/api/w/{$ws->publicId()}", ['name' => 'Pinturas La 15', 'timezone' => 'America/Mexico_City'])
        ->assertOk()->assertJsonPath('name', 'Pinturas La 15');
    expect(DB::table('audit_logs')->where('action', 'workspace.updated')->exists())->toBeTrue();
});

it('invita, acepta, cambia de rol y protege al último dueño', function () {
    Mail::fake();
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $wsId = $ws->publicId();

    $this->actingAs($owner)->postJson("/api/w/{$wsId}/invitations", ['email' => 'ana@agencia.co', 'role' => 'marketing'])->assertCreated();
    $token = null;
    Mail::assertQueued(InvitationMail::class, function (InvitationMail $mail) use (&$token) {
        $token = $mail->token;

        return $mail->hasTo('ana@agencia.co');
    });

    $this->getJson("/api/invitations/{$token}")->assertOk()->assertJsonPath('role', 'marketing')->assertJsonPath('agency', false)->assertJsonPath('workspace', 'Pinturas La 14');

    $ana = User::factory()->create(['email' => 'ana@agencia.co']);
    $other = User::factory()->create();
    $this->actingAs($other)->postJson("/api/invitations/{$token}/accept")->assertUnprocessable();
    $this->actingAs($ana)->postJson("/api/invitations/{$token}/accept")->assertOk();
    $this->actingAs($ana)->postJson("/api/invitations/{$token}/accept")->assertUnprocessable();

    $this->actingAs($ana)->getJson("/api/w/{$wsId}/members")->assertOk()->assertJsonCount(2, 'members');
    $this->actingAs($ana)->postJson("/api/w/{$wsId}/invitations", ['email' => 'x@y.co', 'role' => 'viewer'])->assertForbidden();

    $this->actingAs($owner)->patchJson("/api/w/{$wsId}/members/{$ana->publicId()}", ['role' => 'admin'])->assertOk();
    $this->actingAs($owner)->deleteJson("/api/w/{$wsId}/members/{$owner->publicId()}")->assertUnprocessable();

    $ana->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
    $this->actingAs($ana->fresh())->patchJson("/api/w/{$wsId}/members/{$owner->publicId()}", ['role' => 'viewer'])->assertUnprocessable();
    $this->actingAs($ana->fresh())->postJson("/api/w/{$wsId}/invitations", ['email' => 'jefe@y.co', 'role' => 'owner'])->assertUnprocessable();

    expect(DB::table('audit_logs')->whereIn('action', ['member.invited', 'member.joined', 'member.role_changed'])->count())->toBe(3);
});

it('dos dueños que se bajan el rol a la vez no dejan al negocio sin dueño', function () {
    $ana = $this->userWith2fa();
    $ws = $this->workspaceFor($ana);
    $beto = $this->addMember($ws, WorkspaceRole::Owner, true);
    // La otra petición termina justo antes de que esta consiga el bloqueo del negocio.
    $first = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$first, $ws, $beto): void {
        if ($first && str_contains($sql, '`workspaces`') && str_contains($sql, 'for update')) {
            $first = false;
            DB::table('workspace_user')->where('workspace_id', $ws->id)->where('user_id', $beto->id)->update(['role' => 'admin']);
        }
    });
    $this->actingAs($beto)->patchJson("/api/w/{$ws->publicId()}/members/{$ana->publicId()}", ['role' => 'admin'])
        ->assertUnprocessable()->assertJsonPath('errors.role.0', 'El espacio de trabajo debe tener al menos un dueño.');
    expect($first)->toBeFalse()->and(DB::table('workspace_user')->where('workspace_id', $ws->id)->where('user_id', $ana->id)->value('role'))->toBe('owner');
});

it('responde los errores de validación en español', function () {
    config(['igr.registration_open' => true]);
    $this->postJson('/auth/register', ['name' => '', 'email' => 'no-es-correo', 'password' => 'x'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Escribe un correo válido.')
        ->assertJsonPath('errors.name.0', 'El nombre es obligatorio.');
});

it('el registro es solo por invitación y pide el token de esa invitación (S3; 0.67.0, A1 y A18)', function () {
    $register = fn (string $email, array $extra = []) => $this->postJson('/auth/register', [
        'name' => 'Persona', 'email' => $email, 'password' => 'Clave-segura-2026', 'password_confirmation' => 'Clave-segura-2026',
    ] + $extra);

    // Una instalación nueva ya no queda abierta: la primera cuenta la crea igr:admin:create.
    $register('primera@tienda.co')->assertUnprocessable()->assertJsonValidationErrors('invitation_token');
    expect(User::query()->count())->toBe(0);

    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $issued = app(InviteToWorkspace::class)->handle($ws, $owner, 'Invitada@Tienda.co', WorkspaceRole::Marketing);
    $token = basename((string) parse_url($issued->url, PHP_URL_PATH));
    app(InviteToWorkspace::class)->handle($ws, $owner, 'otra@tienda.co', WorkspaceRole::Marketing);

    // Que exista una invitación para el correo ya no basta: hace falta su token, y el token es de ese correo.
    $register('invitada@tienda.co')->assertUnprocessable()->assertJsonValidationErrors('invitation_token');
    $register('otra@tienda.co', ['invitation_token' => $token])->assertUnprocessable()->assertJsonValidationErrors('invitation_token');
    $register('curioso@otro.co', ['invitation_token' => $token])->assertUnprocessable()->assertJsonValidationErrors('invitation_token');
    // El mismo error exista o no la cuenta (no se puede averiguar quién está registrado).
    $register($owner->email)->assertUnprocessable()->assertJsonValidationErrors('invitation_token')->assertJsonMissingValidationErrors('email');

    $this->travel(2)->minutes(); // el tope de registros por red (10 por minuto)

    // Con el enlace copiado en «Equipo» la cuenta se crea, pero el correo queda sin verificar…
    $register('invitada@tienda.co', ['invitation_token' => $token])->assertCreated();
    expect(User::query()->where('email', 'invitada@tienda.co')->value('email_verified_at'))->toBeNull();
    auth()->logout();

    // …y con el enlace del correo (lleva la prueba del buzón), verificado.
    $issued = app(InviteToWorkspace::class)->handle($ws, $owner, 'tercera@tienda.co', WorkspaceRole::Agent);
    $token = basename((string) parse_url($issued->url, PHP_URL_PATH));
    $register('tercera@tienda.co', ['invitation_token' => $token, 'invitation_proof' => 'falsa'])->assertCreated();
    expect(User::query()->where('email', 'tercera@tienda.co')->value('email_verified_at'))->toBeNull();
    auth()->logout();
    $issued = app(InviteToWorkspace::class)->handle($ws, $owner, 'cuarta@tienda.co', WorkspaceRole::Agent);
    $token = basename((string) parse_url($issued->url, PHP_URL_PATH));
    $register('cuarta@tienda.co', ['invitation_token' => $token, 'invitation_proof' => Registration::mailboxProof($token)])->assertCreated();
    expect(User::query()->where('email', 'cuarta@tienda.co')->value('email_verified_at'))->not->toBeNull();
    auth()->logout();

    config(['igr.registration_open' => true]);
    $register('abierto@otro.co')->assertCreated();
});

it('el enlace de restablecer usa el dominio del panel y no el Host de la petición (S4)', function () {
    Notification::fake();
    config(['app.url' => 'https://growth.ejemplo.co']);
    $user = User::factory()->create(['email' => 'ana@tienda.co']);

    $this->withHeader('Host', 'atacante.example')->postJson('/auth/forgot-password', ['email' => 'ana@tienda.co'])->assertOk();

    Notification::assertSentTo($user, ResetPasswordNotification::class, function ($n) use ($user) {
        $url = $n->toMail($user)->actionUrl;

        return str_starts_with($url, 'https://growth.ejemplo.co/restablecer/') && ! str_contains($url, 'atacante');
    });
});

it('el panel no se deja incrustar en otro sitio (S12)', function () {
    $this->withoutVite(); // en la CI no hay public/build
    $this->get('/login')->assertOk()
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        // Desde 0.67.0 sigue un `script-src` con nonce (tests/Feature/Security/InjectCspTest.php).
        ->assertHeaderContains('Content-Security-Policy', "object-src 'none'; base-uri 'self'; frame-ancestors 'self'; script-src 'self' ");
});

it('pide contraseñas de al menos 10 caracteres', function () {
    config(['igr.registration_open' => true]);
    $this->postJson('/auth/register', ['name' => 'Ana', 'email' => 'ana@tienda.co', 'password' => 'Lirio-7-mar', 'password_confirmation' => 'Lirio-7-ma'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');
    $this->postJson('/auth/register', ['name' => 'Ana', 'email' => 'ana@tienda.co', 'password' => 'Lirio-7-m', 'password_confirmation' => 'Lirio-7-m'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');
    $this->postJson('/auth/register', ['name' => 'Ana', 'email' => 'ana@tienda.co', 'password' => 'Lirio-7-mar', 'password_confirmation' => 'Lirio-7-mar'])
        ->assertCreated();
});
