<?php

use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * «Entrar como esta persona» (0.68.0, hub/CLAUDE.md §4): adentro se ve exactamente lo que ve esa persona. Nada de los
 * otros negocios (aunque quien entró los vea desde la plataforma), y la entrada y la salida quedan solo en los registros
 * de sus negocios.
 */

const IMPT_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

function imptSpa(object $test): object
{
    return $test->withHeaders(['Referer' => 'http://localhost/', 'User-Agent' => IMPT_UA]);
}

beforeEach(function () {
    Notification::fake();
    $this->admin = $this->userWith2fa(['name' => 'Ana Plataforma', 'is_platform_admin' => true]);
    $this->ownerA = $this->userWith2fa(['name' => 'Laura A']);
    $this->a = $this->workspaceFor($this->ownerA, 'Negocio A');
    $this->ownerB = $this->userWith2fa(['name' => 'Bruno B']);
    $this->b = $this->workspaceFor($this->ownerB, 'Negocio B');
    // Quien administra la plataforma también es parte del negocio B: adentro como Laura no debe verlo.
    $this->b->users()->attach($this->admin->id, ['role' => 'admin']);

    $this->actingAs($this->admin);
    imptSpa($this)->postJson("/api/platform/users/{$this->ownerA->publicId()}/impersonate", [
        'reason' => 'Revisar lo que ve en su bandeja',
        'workspace_id' => $this->a->publicId(),
    ])->assertCreated();
});

it('adentro solo están los negocios de la persona', function () {
    $ids = collect(imptSpa($this)->getJson('/api/me')->assertOk()->json('workspaces'))->pluck('id')->all();
    expect($ids)->toBe([$this->a->publicId()]);

    imptSpa($this)->getJson("/api/w/{$this->a->publicId()}")->assertOk();
    imptSpa($this)->getJson("/api/w/{$this->b->publicId()}")->assertNotFound();
    imptSpa($this)->getJson("/api/w/{$this->b->publicId()}/contacts")->assertNotFound();
    imptSpa($this)->getJson('/api/platform/summary')->assertForbidden();
});

it('la entrada y la salida quedan solo en el registro de los negocios de la persona', function () {
    imptSpa($this)->postJson('/api/impersonation/leave')->assertOk();

    $inA = DB::table('audit_logs')->where('workspace_id', $this->a->id)->where('action', 'like', 'support.impersonation_%')->pluck('action')->all();
    $inB = DB::table('audit_logs')->where('workspace_id', $this->b->id)->where('action', 'like', 'support.impersonation_%')->count();
    expect($inA)->toBe(['support.impersonation_started', 'support.impersonation_ended'])
        ->and($inB)->toBe(0);

    // De vuelta en su cuenta, quien administra vuelve a ver su negocio.
    $me = imptSpa($this)->getJson('/api/me')->assertOk();
    expect($me->json('user.id'))->toBe($this->admin->publicId())
        ->and($me->json('impersonation'))->toBeNull();
    imptSpa($this)->getJson("/api/w/{$this->b->publicId()}")->assertOk();
});

it('no se entra como alguien que no es parte de ningún negocio', function () {
    $loose = User::factory()->create(['name' => 'Sin negocio']);
    imptSpa($this)->postJson('/api/impersonation/leave')->assertOk();

    imptSpa($this)->postJson("/api/platform/users/{$loose->publicId()}/impersonate", [
        'reason' => 'Mirar su cuenta',
    ])->assertUnprocessable();
});
