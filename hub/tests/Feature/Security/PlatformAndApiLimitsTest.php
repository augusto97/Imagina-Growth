<?php

use App\Domain\Workspaces\Actions\AcceptInvitation;
use App\Domain\Workspaces\Actions\InviteToWorkspace;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Mail\InvitationMail;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Providers\SecurityAuthServiceProvider;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/../Api/ApiHelpers.php';
require_once __DIR__.'/../Mcp/McpOAuthHelpers.php';

/*
 * Auditoría de seguridad 0.67.0, frente A: la plataforma siempre con 2FA y sin membresías permanentes en clientes (A12),
 * los canales de tiempo real con las reglas de la API (A13), topes antes de autenticar en la API pública, el MCP y su
 * OAuth (A14, B23), invitaciones con tope y sin texto del atacante en el asunto (A16) y dos detalles de permisos (D7.1,
 * D7.4).
 */

beforeEach(function () {
    Mail::fake();
    Notification::fake();
    $this->owner = $this->userWith2fa(['name' => 'Laura Dueña']);
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
});

describe('la plataforma (A12)', function () {
    it('pide la 2FA aunque la instalación no la exija', function () {
        config(['igr.require_two_factor' => false]);
        $admin = User::factory()->create(['is_platform_admin' => true])->refresh();

        foreach (['/api/platform/overview', '/api/platform/updates', '/api/platform/backups'] as $path) {
            $this->actingAs($admin)->getJson($path)->assertForbidden()->assertJsonPath('error', 'two_factor_required');
        }
        // Tampoco entra sin 2FA a sus propios negocios como dueño.
        $ws = $this->workspaceFor($admin, 'Imagina La Web');
        $this->actingAs($admin)->getJson("/api/w/{$ws->publicId()}")->assertForbidden()->assertJsonPath('error', 'two_factor_required');
        $this->actingAs($admin)->getJson('/api/me')->assertOk()->assertJsonPath('require_two_factor', true);
        // Las demás personas siguen sin la exigencia.
        $this->actingAs($this->owner->refresh())->getJson('/api/me')->assertOk()->assertJsonPath('require_two_factor', false);
    });

    it('no se invita a sí misma (ni a otra persona del equipo) a un cliente, y el dueño se entera de cada invitación', function () {
        $admin = $this->userWith2fa(['is_platform_admin' => true, 'email' => 'equipo@imagina.co']);
        $account = Account::query()->findOrFail($this->ws->account_id);
        $invite = fn (string $email, string $role = 'owner') => $this->actingAs($admin)->postJson("/api/platform/accounts/{$account->publicId()}/invitations", [
            'workspace_id' => $this->ws->publicId(), 'email' => $email, 'role' => $role,
        ]);

        $invite('equipo@imagina.co')->assertUnprocessable()->assertJsonValidationErrors('email');
        $invite('EQUIPO@imagina.co ')->assertUnprocessable()->assertJsonValidationErrors('email');
        $invite('nuevo.dueno@tienda.co', 'admin')->assertCreated();
        Notification::assertSentTo($this->owner, SecurityNotice::class, function (SecurityNotice $n) {
            return $n->kind === 'platform_invitation' && $n->context['role'] === 'Administrador' && ! str_contains($n->context['email'], 'nuevo.dueno@');
        });

        // En una cuenta propia de la plataforma sí se puede invitar al equipo.
        $own = $this->workspaceFor($admin, 'Imagina La Web');
        $otherAdmin = $this->userWith2fa(['is_platform_admin' => true, 'email' => 'otra@imagina.co']);
        $this->actingAs($admin)->postJson('/api/platform/accounts/'.Account::query()->findOrFail($own->account_id)->publicId().'/invitations', [
            'workspace_id' => $own->publicId(), 'email' => $otherAdmin->email, 'role' => 'admin',
        ])->assertCreated();
    });
});

it('los canales de tiempo real aplican la 2FA y el negocio cerrado (A13)', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'igr-test-key',
        'broadcasting.connections.reverb.secret' => 'igr-test-secret',
        'broadcasting.connections.reverb.app_id' => 'igr-test',
        'igr.require_two_factor' => true,
    ]);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
    $auth = fn ($user, string $channel) => $this->actingAs($user)->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);
    $inbox = 'private-workspace.'.$this->ws->publicId().'.inbox';
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin);

    $auth($this->owner, $inbox)->assertOk();
    $auth($admin, $inbox)->assertForbidden();
    $auth($this->addMember($this->ws, WorkspaceRole::Agent), $inbox)->assertOk();

    DB::table('workspaces')->where('id', $this->ws->id)->update(['status' => WorkspaceClosure::STATUS]);
    $auth($this->owner, $inbox)->assertForbidden();
});

describe('antes de autenticar (A14, B23)', function () {
    beforeEach(function () {
        apiEntitlements(perMinute: 1000);
    });

    it('frena los tokens malos de una red y deja pasar un token que sirve', function () {
        [$good] = apiToken($this->ws, ['contacts:read']);
        $this->withServerVariables(['REMOTE_ADDR' => '200.1.2.3'])->getJson('/api/v1/me', apiHeaders($good))->assertOk();

        $limit = SecurityAuthServiceProvider::API_UNAUTHENTICATED_PER_MINUTE;
        for ($i = 1; $i <= $limit; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '200.1.2.3'])->getJson('/api/v1/me', apiHeaders('igr_malo'.$i))->assertUnauthorized();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '200.1.2.3'])->getJson('/api/v1/me', apiHeaders('igr_otro'))
            ->assertStatus(429)->assertJsonPath('error.code', 'rate_limited')->assertHeader('Retry-After');
        $this->withServerVariables(['REMOTE_ADDR' => '200.1.2.3'])->postJson('/api/mcp', mcpInit(), apiHeaders('malo'))->assertStatus(429);

        // El token que ya sirvió sigue entrando desde esa red, y otra red no se ve afectada.
        $this->withServerVariables(['REMOTE_ADDR' => '200.1.2.3'])->getJson('/api/v1/me', apiHeaders($good))->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '200.9.9.9'])->getJson('/api/v1/me', apiHeaders('igr_malo'))->assertUnauthorized();
    });

    it('el registro de clientes de OAuth tiene tope por red', function () {
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '200.1.2.3'])->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [MCP_REDIRECT]])->assertSuccessful();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '200.1.2.3'])->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [MCP_REDIRECT]])->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '200.1.2.4'])->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [MCP_REDIRECT]])->assertSuccessful();
        // Los metadatos van con su propio contador.
        $this->withServerVariables(['REMOTE_ADDR' => '200.1.2.3'])->getJson('/.well-known/oauth-authorization-server')->assertOk();
    });

    it('borra los clientes de OAuth que nunca se usaron', function () {
        mcpOAuthKeys();
        $unused = mcpRegister($this);
        $used = mcpRegister($this);
        $recent = mcpRegister($this);
        $this->actingAs($this->owner);
        mcpExchange($this, $used, mcpCode(mcpApprove($this, $used, $this->ws->publicId())))->assertOk();
        DB::table('oauth_clients')->whereIn('id', [$unused, $used])->update(['created_at' => now()->subDays(8)]);

        $this->artisan('igr:mcp:prune-clients')->assertSuccessful();

        expect(DB::table('oauth_clients')->pluck('id')->all())->toEqualCanonicalizing([$used, $recent]);
    });

    it('un token de Claude deja de servir si la persona ya no tiene la 2FA que exige su rol (D7.4)', function () {
        mcpOAuthKeys();
        config(['igr.require_two_factor' => true]);
        $clientId = mcpRegister($this);
        $this->actingAs($this->owner);
        $access = (string) mcpExchange($this, $clientId, mcpCode(mcpApprove($this, $clientId, $this->ws->publicId())))->assertOk()->json('access_token');
        $this->postJson('/api/mcp', mcpInit(), apiHeaders($access))->assertOk();

        $this->owner->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        $this->postJson('/api/mcp', mcpInit(), apiHeaders($access))->assertForbidden();
    });
});

describe('invitaciones (A16, D7.1)', function () {
    it('el asunto y el cuerpo no llevan enlaces ni correos que escribió quien invita', function () {
        $this->owner->forceFill(['name' => 'Gana dinero en https://malo.co/x [aquí](http://x.co) o escribe a pago@malo.co'])->save();
        $this->ws->forceFill(['name' => 'Soporte www.banco-falso.com'])->save();
        $mail = new InvitationMail($this->ws, $this->owner, str_repeat('a', 48), WorkspaceRole::Agent);
        $subject = $mail->envelope()->subject;
        expect($subject)->not->toContain('malo.co')->not->toContain('http')->not->toContain('banco-falso')->not->toContain('@')
            ->and(mb_strlen((string) $subject))->toBeLessThan(140);
        $html = $mail->render();
        expect($html)->not->toContain('malo.co')->not->toContain('banco-falso.com')
            ->and($html)->toContain('/invitacion/'.str_repeat('a', 48).'?v=');
    });

    it('tienen tope por hora y por día en cada negocio', function () {
        config(['igr.invitations_per_day' => 100]);
        $invite = fn (int $i) => $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/invitations", ['email' => "persona{$i}@tienda.co", 'role' => 'agent']);
        for ($i = 1; $i <= 30; $i++) {
            $invite($i)->assertCreated();
        }
        $invite(31)->assertStatus(429);

        $this->travel(61)->minutes();
        config(['igr.invitations_per_day' => 31]);
        $invite(32)->assertCreated();
        $invite(33)->assertUnprocessable()->assertJsonValidationErrors('email');
    });

    it('aceptar una invitación vieja no le cambia el rol a quien ya es miembro (D7.1)', function () {
        $issued = app(InviteToWorkspace::class)->handle($this->ws, $this->owner, 'socia@tienda.co', WorkspaceRole::Viewer);
        $token = basename((string) parse_url($issued->url, PHP_URL_PATH));
        $socia = $this->userWith2fa(['email' => 'socia@tienda.co']);
        $this->ws->users()->attach($socia->id, ['role' => WorkspaceRole::Owner->value]);
        // El dueño original se va: la socia queda como única dueña.
        $this->ws->users()->detach($this->owner->id);

        app(AcceptInvitation::class)->handle($token, $socia);

        expect(DB::table('workspace_user')->where('workspace_id', $this->ws->id)->where('user_id', $socia->id)->value('role'))->toBe('owner')
            ->and(DB::table('workspace_user')->where('workspace_id', $this->ws->id)->where('role', 'owner')->count())->toBe(1);
    });
});
