<?php

use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Workspaces\Actions\InviteToWorkspace;
use App\Domain\Workspaces\Actions\ResendInvitation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Mail\InvitationMail;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * Invitar con enlace y reenviar (0.31.0, A9): al invitar se devuelve el enlace (`invite_url`, la misma forma de la
 * agencia y la plataforma); «Copiar enlace» y «Reenviar» emiten un token nuevo (el anterior deja de servir), con
 * tope por invitación y auditoría. Las vencidas de los últimos 30 días se siguen viendo para reenviarlas.
 */

beforeEach(function () {
    Mail::fake();
    config(['igr.urls.app' => 'https://growth.test']);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->url = "/api/w/{$this->ws->publicId()}";
});

/** El token del enlace (`…/invitacion/{token}`). */
function agnInviteToken(string $url): string
{
    return (string) substr($url, strrpos($url, '/') + 1);
}

it('devuelve el enlace al invitar y es el mismo del correo', function () {
    $res = $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'ana@cafe.co', 'role' => 'agent'])
        ->assertCreated()->assertJsonPath('expired', false);
    $url = (string) $res->json('invite_url');
    expect($url)->toStartWith('https://growth.test/invitacion/');

    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $m) => $m->token === agnInviteToken($url));
    $this->getJson('/api/invitations/'.agnInviteToken($url))->assertOk()->assertJsonPath('role', 'agent');
});

it('el correo dice los días que de verdad sirve: 7 desde «Equipo» y 14 desde la plataforma', function () {
    $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'ana@cafe.co', 'role' => 'agent'])->assertCreated();
    app(InviteToWorkspace::class)->handle($this->ws, $this->owner, 'luis@cafe.co', WorkspaceRole::Admin);
    foreach (['ana@cafe.co' => 7, 'luis@cafe.co' => 14] as $email => $days) {
        $invitation = Invitation::withoutWorkspaceScope()->where('email', $email)->sole();
        expect((int) round(now()->diffInDays($invitation->expires_at)))->toBe($days);
        Mail::assertQueued(InvitationMail::class, fn (InvitationMail $m) => $m->hasTo($email) && str_contains($m->render(), "La invitación vence en {$days} días."));
    }
});

it('«Copiar enlace» da un enlace nuevo sin correo y el anterior deja de servir', function () {
    $first = $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'ana@cafe.co', 'role' => 'agent'])->json();
    Invitation::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->update(['expires_at' => now()->addDay()]);

    $copy = $this->actingAs($this->owner)->postJson($this->url."/invitations/{$first['id']}/resend", ['send_email' => false])
        ->assertOk()->assertJsonPath('id', $first['id'])->json();
    expect($copy['invite_url'])->not->toBe($first['invite_url']);
    // Vuelve a tener los 7 días completos.
    expect(now()->diffInDays($copy['expires_at']))->toBeGreaterThan(6);

    Mail::assertQueuedCount(1);
    $this->getJson('/api/invitations/'.agnInviteToken($first['invite_url']))->assertNotFound();
    $this->getJson('/api/invitations/'.agnInviteToken($copy['invite_url']))->assertOk();

    $log = DB::table('audit_logs')->where('action', 'member.invitation_link_created')->first();
    expect($log)->not->toBeNull()->and((string) $log->changes)->not->toContain('ana@cafe.co');
});

it('«Reenviar» manda otro correo con el enlace nuevo y queda en la auditoría', function () {
    $first = $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'ana@cafe.co', 'role' => 'agent'])->json();
    $again = $this->actingAs($this->owner)->postJson($this->url."/invitations/{$first['id']}/resend", ['send_email' => true])->assertOk()->json();

    Mail::assertQueuedCount(2);
    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $m) => $m->token === agnInviteToken($again['invite_url']));
    expect(DB::table('audit_logs')->where('action', 'member.invitation_resent')->count())->toBe(1);
});

it('lista las vencidas de los últimos 30 días y las deja reenviar', function () {
    $id = $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'ana@cafe.co', 'role' => 'agent'])->json('id');
    $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'luis@cafe.co', 'role' => 'agent'])->assertCreated();
    Invitation::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->where('email', 'ana@cafe.co')->update(['expires_at' => now()->subDays(3)]);
    Invitation::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->where('email', 'luis@cafe.co')->update(['expires_at' => now()->subDays(40)]);

    $list = $this->actingAs($this->owner)->getJson($this->url.'/members')->assertOk()->json('invitations');
    expect(collect($list)->pluck('id')->all())->toBe([$id])->and($list[0]['expired'])->toBeTrue();

    $this->actingAs($this->owner)->postJson($this->url."/invitations/{$id}/resend")->assertOk()->assertJsonPath('expired', false);
});

it('una vencida no se reenvía si el plan ya no tiene lugar', function () {
    $this->artisan('igr:plans:sync')->assertSuccessful();
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'tienda_inicio']);
    app(PlanResolver::class)->refresh($this->ws);
    $id = $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'ana@cafe.co', 'role' => 'agent'])->json('id');
    Invitation::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->update(['expires_at' => now()->subDay()]);
    $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->addMember($this->ws, WorkspaceRole::Viewer);

    $this->actingAs($this->owner)->postJson($this->url."/invitations/{$id}/resend")->assertUnprocessable()->assertJsonValidationErrors('invitation');
});

it('tiene un tope de enlaces por invitación', function () {
    $id = $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'ana@cafe.co', 'role' => 'agent'])->json('id');
    foreach (range(1, ResendInvitation::LIMIT) as $_) {
        $this->actingAs($this->owner)->postJson($this->url."/invitations/{$id}/resend", ['send_email' => false])->assertOk();
    }
    $res = $this->actingAs($this->owner)->postJson($this->url."/invitations/{$id}/resend", ['send_email' => false])->assertUnprocessable();
    expect($res->json('errors.invitation.0'))->toContain('muchos enlaces');
});

it('solo quien administra el equipo copia, reenvía o cancela, y cancelar queda en la auditoría', function () {
    $id = $this->actingAs($this->owner)->postJson($this->url.'/invitations', ['email' => 'ana@cafe.co', 'role' => 'agent'])->json('id');
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);

    $this->actingAs($marketing)->postJson($this->url."/invitations/{$id}/resend")->assertForbidden();
    $this->actingAs($marketing)->deleteJson($this->url."/invitations/{$id}")->assertForbidden();
    $this->actingAs($marketing)->getJson($this->url.'/members')->assertOk()->assertJsonCount(0, 'invitations');

    $this->actingAs($this->owner)->deleteJson($this->url."/invitations/{$id}")->assertOk();
    expect(DB::table('audit_logs')->where('action', 'member.invitation_revoked')->count())->toBe(1);
    $this->actingAs($this->owner)->postJson($this->url."/invitations/{$id}/resend")->assertNotFound();
});

it('no deja reenviar la invitación de otro espacio de trabajo', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra tienda');
    $foreign = Invitation::withoutWorkspaceScope()->create([
        'workspace_id' => $other->id, 'email' => 'x@otra.co', 'role' => WorkspaceRole::Agent,
        'token_hash' => hash('sha256', 'abc'), 'invited_by' => User::query()->value('id'), 'expires_at' => now()->addDays(3),
    ]);

    $this->actingAs($this->owner)->postJson($this->url."/invitations/{$foreign->publicId()}/resend")->assertNotFound();
    $this->actingAs($this->owner)->deleteJson($this->url."/invitations/{$foreign->publicId()}")->assertOk();
    expect(Invitation::withoutWorkspaceScope()->whereKey($foreign->id)->exists())->toBeTrue();
    Mail::assertNothingQueued();
});
