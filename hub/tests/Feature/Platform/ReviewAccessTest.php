<?php

use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * Cuenta para el revisor de Meta o Google (0.44.1, docs/guia-apps-oauth.md §1.6, modulos.md M22): desde Plataforma →
 * Clientes una persona entra a su negocio sin la verificación en dos pasos durante unos días, para que el revisor pruebe
 * la app con usuario y contraseña. Vence sola, queda en el registro y nunca afloja lo de la plataforma.
 */

beforeEach(function () {
    Mail::fake();
    $this->admin = $this->userWith2fa(['name' => 'Ana Plataforma', 'is_platform_admin' => true]);
    $this->reviewer = User::factory()->create(['name' => 'Revisor Meta']);
    $this->ws = $this->workspaceFor($this->reviewer, 'Tienda de prueba');
    $this->wsUrl = "/api/w/{$this->ws->publicId()}";
    $this->accessUrl = "/api/platform/users/{$this->reviewer->publicId()}/review-access";
});

it('sin la cuenta de revisión, el dueño sin 2FA no entra a su negocio', function () {
    expect(config('igr.require_two_factor'))->toBeTrue();
    $this->actingAs($this->reviewer)->getJson($this->wsUrl)->assertForbidden()->assertJsonPath('error', 'two_factor_required');
    $this->actingAs($this->reviewer->fresh())->getJson('/api/me')->assertOk()->assertJsonPath('require_two_factor', true);
});

it('con la cuenta de revisión entra sin 2FA, la SPA no le pide activarla y queda en el registro', function () {
    $res = $this->actingAs($this->admin)->putJson($this->accessUrl, ['days' => 14])->assertOk();
    expect($res->json('user.id'))->toBe($this->reviewer->publicId())
        ->and($res->json('user.review_until'))->toStartWith(now()->addDays(14)->toDateString());

    $reviewer = $this->reviewer->fresh();
    expect(TwoFactorRequirement::exempt($reviewer))->toBeTrue()
        ->and(TwoFactorRequirement::missing($reviewer, WorkspaceRole::Owner))->toBeFalse();
    $this->actingAs($reviewer)->getJson($this->wsUrl)->assertOk();
    $this->actingAs($reviewer)->getJson('/api/me')->assertOk()->assertJsonPath('require_two_factor', false);

    $log = DB::table('audit_logs')->where('action', 'platform.review_access_granted')->sole();
    expect($log->user_id)->toBe($this->admin->id)
        ->and($log->subject_id)->toBe($this->reviewer->id)
        ->and($log->workspace_id)->toBeNull()
        ->and(json_decode((string) $log->changes, true)['days'])->toBe(14)
        ->and((string) $log->changes)->not->toContain($this->reviewer->email);
});

it('vence sola: pasada la fecha se le vuelve a pedir la 2FA', function () {
    $this->actingAs($this->admin)->putJson($this->accessUrl, ['days' => 7])->assertOk();

    $this->travel(7)->days();
    $this->travel(1)->minutes();

    $reviewer = $this->reviewer->fresh();
    expect(TwoFactorRequirement::exempt($reviewer))->toBeFalse();
    $this->actingAs($reviewer)->getJson($this->wsUrl)->assertForbidden()->assertJsonPath('error', 'two_factor_required');
    $this->actingAs($reviewer)->getJson('/api/me')->assertOk()->assertJsonPath('require_two_factor', true);
});

it('«Volver a pedir la 2FA» la quita enseguida y queda en el registro', function () {
    $this->actingAs($this->admin)->putJson($this->accessUrl, ['days' => 30])->assertOk();
    $this->actingAs($this->admin)->putJson($this->accessUrl, ['days' => null])->assertOk()->assertJsonPath('user.review_until', null);

    expect($this->reviewer->fresh()->getAttributes()['two_factor_exempt_until'])->toBeNull();
    $this->actingAs($this->reviewer->fresh())->getJson($this->wsUrl)->assertForbidden();
    expect(DB::table('audit_logs')->where('action', 'platform.review_access_removed')->count())->toBe(1);
});

it('acepta de 1 a 30 días y solo personas de algún negocio', function () {
    $this->actingAs($this->admin)->putJson($this->accessUrl, ['days' => 31])->assertUnprocessable()->assertJsonValidationErrors('days');
    $this->actingAs($this->admin)->putJson($this->accessUrl, ['days' => 0])->assertUnprocessable()->assertJsonValidationErrors('days');
    $this->actingAs($this->admin)->putJson($this->accessUrl, [])->assertUnprocessable()->assertJsonValidationErrors('days');

    $loner = User::factory()->create();
    $this->actingAs($this->admin)->putJson("/api/platform/users/{$loner->publicId()}/review-access", ['days' => 7])->assertNotFound();
    $this->actingAs($this->admin)->putJson('/api/platform/users/usr_nadie/review-access', ['days' => 7])->assertNotFound();
    expect(DB::table('audit_logs')->where('action', 'like', 'platform.review_access%')->count())->toBe(0);
});

it('nunca para quien administra la plataforma, ni aunque tenga la fecha guardada', function () {
    $other = $this->userWith2fa(['is_platform_admin' => true]);
    $this->workspaceFor($other, 'Negocio propio');
    $this->actingAs($this->admin)->putJson("/api/platform/users/{$other->publicId()}/review-access", ['days' => 7])
        ->assertUnprocessable()->assertJsonPath('error', 'platform_admin');
    expect($other->fresh()->getAttributes()['two_factor_exempt_until'])->toBeNull();

    // Un administrador sin 2FA con la fecha puesta a mano sigue sin entrar a la plataforma.
    $weak = User::factory()->create(['is_platform_admin' => true]);
    $weak->forceFill(['two_factor_exempt_until' => now()->addDays(5)])->save();
    expect(TwoFactorRequirement::exempt($weak->fresh()))->toBeFalse();
    $this->actingAs($weak->fresh())->getJson('/api/platform/overview')->assertForbidden();
    $this->actingAs($weak->fresh())->getJson('/api/me')->assertOk()->assertJsonPath('require_two_factor', true);
});

it('la cuenta de revisión no entra a la plataforma ni a Horizon', function () {
    $this->actingAs($this->admin)->putJson($this->accessUrl, ['days' => 7])->assertOk();

    $this->actingAs($this->reviewer->fresh())->getJson('/api/platform/overview')->assertForbidden();
    $this->actingAs($this->reviewer->fresh())->putJson($this->accessUrl, ['days' => 30])->assertForbidden();
});

it('solo la da quien administra la plataforma con su 2FA activa', function () {
    $this->actingAs($this->reviewer)->putJson($this->accessUrl, ['days' => 7])->assertForbidden();

    $noTwoFactor = User::factory()->create(['is_platform_admin' => true]);
    $this->actingAs($noTwoFactor)->putJson($this->accessUrl, ['days' => 7])->assertForbidden();
    expect($this->reviewer->fresh()->getAttributes()['two_factor_exempt_until'])->toBeNull();
});

it('el detalle del cliente dice quién es cuenta de revisión y a quién se le puede dar', function () {
    $this->actingAs($this->admin)->putJson($this->accessUrl, ['days' => 7])->assertOk();
    $account = Account::query()->findOrFail($this->ws->account_id);

    $res = $this->actingAs($this->admin)->getJson("/api/platform/accounts/{$account->publicId()}")->assertOk();
    $member = collect($res->json('account.workspaces.0.members'))->firstWhere('email', $this->reviewer->email);
    expect($member['id'])->toBe($this->reviewer->publicId())
        ->and($member['review_until'])->toStartWith(now()->addDays(7)->toDateString())
        ->and($member['can_review'])->toBeTrue();

    $this->travel(8)->days();
    $res = $this->actingAs($this->admin)->getJson("/api/platform/accounts/{$account->publicId()}")->assertOk();
    expect(collect($res->json('account.workspaces.0.members'))->firstWhere('email', $this->reviewer->email)['review_until'])->toBeNull();
});

it('solo afloja la 2FA: no abre negocios de otros', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Negocio ajeno');
    $this->actingAs($this->admin)->putJson($this->accessUrl, ['days' => 7])->assertOk();

    $this->actingAs($this->reviewer->fresh())->getJson("/api/w/{$other->publicId()}")->assertNotFound();
});
