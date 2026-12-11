<?php

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * «Cerrar este negocio» (0.34.0, revisión de módulos A14, modulos.md M01; cumplimiento.md §10): el dueño lo cierra
 * escribiendo el nombre, todo lo automático se detiene, solo él descarga sus datos o lo vuelve a abrir durante 30 días
 * y a los 60 se borra todo.
 */

beforeEach(function () {
    $this->travelTo(now()->setDate(2027, 1, 12)->setTime(10, 0));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Panadería La Espiga');
    [$this->site] = $this->connectedSite($this->ws);
    $this->contact = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura']));
});

function closeWs(object $test): void
{
    $test->actingAs($test->owner)->postJson('/api/w/'.$test->ws->publicId().'/close', ['confirm_name' => 'panadería la espiga'])->assertOk();
}

it('el dueño cierra el negocio escribiendo su nombre: quedan los plazos, los sitios se desconectan y queda en el registro', function () {
    $res = $this->actingAs($this->owner)->postJson('/api/w/'.$this->ws->publicId().'/close', ['confirm_name' => ' Panadería La Espiga '])->assertOk();

    expect($res->json('status'))->toBe('closed')
        ->and($res->json('closure.closed_at'))->toStartWith('2027-01-12')
        ->and($res->json('closure.export_until'))->toStartWith('2027-02-11')
        ->and($res->json('closure.purge_at'))->toStartWith('2027-03-13')
        ->and($res->json('closure.can_reopen'))->toBeTrue()
        ->and($this->site->fresh()?->status)->toBe(Site::STATUS_DISCONNECTED)
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'workspace.closed')->exists())->toBeTrue()
        // Nada se borró al cerrar.
        ->and(DB::table('contacts')->where('workspace_id', $this->ws->id)->count())->toBe(1);
});

it('no lo cierra si el nombre no coincide', function () {
    $this->actingAs($this->owner)->postJson('/api/w/'.$this->ws->publicId().'/close', ['confirm_name' => 'Otra cosa'])
        ->assertStatus(422)->assertJsonValidationErrors('confirm_name');

    expect($this->ws->fresh()?->status)->toBe('active');
});

it('solo el dueño lo puede cerrar o volver a abrir', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);

    $this->actingAs($admin)->postJson('/api/w/'.$this->ws->publicId().'/close', ['confirm_name' => 'Panadería La Espiga'])->assertForbidden();
    expect($this->ws->fresh()?->status)->toBe('active');

    closeWs($this);
    $this->actingAs($admin)->postJson('/api/w/'.$this->ws->publicId().'/reopen')->assertForbidden()->assertJsonPath('error', 'workspace_closed');
    expect($this->ws->fresh()?->status)->toBe('closed');
});

it('cerrado, el dueño solo ve el negocio y descarga sus datos; el equipo ya no entra', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    closeWs($this);
    $base = '/api/w/'.$this->ws->publicId();

    $this->actingAs($this->owner)->getJson($base)->assertOk()->assertJsonPath('status', 'closed');
    $this->actingAs($this->owner)->get($base.'/contacts/export?all=1')->assertOk();
    $this->actingAs($this->owner)->getJson($base.'/contacts')->assertForbidden()->assertJsonPath('error', 'workspace_closed');
    $this->actingAs($this->owner)->patchJson($base, ['name' => 'Otro'])->assertForbidden();
    $this->actingAs($admin)->getJson($base)->assertForbidden()->assertJsonPath('error', 'workspace_closed');
});

it('en /api/me lo ve el dueño con sus plazos y ya no los demás', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    closeWs($this);

    // fresh(): /api/me lee el idioma de la persona (la fábrica no lo trae).
    $mine = collect($this->actingAs($this->owner->fresh())->getJson('/api/me')->assertOk()->json('workspaces'))->firstWhere('id', $this->ws->publicId());
    expect($mine['status'])->toBe('closed')->and($mine['closure']['can_reopen'])->toBeTrue();

    $theirs = collect($this->actingAs($admin->fresh())->getJson('/api/me')->assertOk()->json('workspaces'))->firstWhere('id', $this->ws->publicId());
    expect($theirs)->toBeNull();
});

it('el dueño lo vuelve a abrir dentro de los 30 días y los sitios vuelven como estaban', function () {
    closeWs($this);
    $this->travel(20)->days();

    $this->actingAs($this->owner)->postJson('/api/w/'.$this->ws->publicId().'/reopen')->assertOk()
        ->assertJsonPath('status', 'active')->assertJsonPath('closure', null);

    $ws = $this->ws->fresh();
    expect($ws?->closed_at)->toBeNull()->and($ws?->purge_at)->toBeNull()
        ->and($this->site->fresh()?->status)->toBe(Site::STATUS_CONNECTED)
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'workspace.reopened')->exists())->toBeTrue();
});

it('pasados los 30 días ni el dueño lo ve ni lo puede reabrir', function () {
    closeWs($this);
    $this->travel(31)->days();
    $base = '/api/w/'.$this->ws->publicId();

    $this->actingAs($this->owner)->getJson($base)->assertNotFound();
    $this->actingAs($this->owner)->postJson($base.'/reopen')->assertNotFound();
    expect(collect($this->actingAs($this->owner->fresh())->getJson('/api/me')->json('workspaces'))->firstWhere('id', $this->ws->publicId()))->toBeNull();
});

it('un negocio cerrado no envía nada y sus trabajos en cola no corren', function () {
    closeWs($this);
    $ws = $this->ws->fresh();

    $decision = app(CurrentWorkspace::class)->run($ws, fn () => app(SendPolicy::class)->check(new PolicyRequest($ws, $this->contact, Channel::WhatsApp, MessageKind::Service, 'inbox')));
    expect($decision->denied())->toBeTrue()->and($decision->reason)->toBe(PolicyDecision::WORKSPACE_CLOSED);

    $job = new class($ws->id) implements WorkspaceAware
    {
        public function __construct(private readonly string $id) {}

        public function workspaceId(): string
        {
            return $this->id;
        }
    };
    $ran = false;
    (new SetWorkspaceContext)->handle($job, function () use (&$ran) {
        $ran = true;
    });
    expect($ran)->toBeFalse();
});

it('a los 60 días borra todo el negocio y deja el registro en la cuenta', function () {
    Storage::fake('local');
    Storage::disk('local')->put('inbox/'.$this->ws->id.'/in/2027/01/foto.jpg', 'x');
    $other = $this->workspaceFor($this->owner, 'Otro negocio');
    $kept = app(CurrentWorkspace::class)->run($other, fn () => Contact::query()->create(['workspace_id' => $other->id, 'first_name' => 'Pedro']));
    closeWs($this);

    $this->travel(59)->days();
    $this->artisan('igr:workspaces:purge-closed')->assertSuccessful();
    expect(Workspace::query()->whereKey($this->ws->id)->exists())->toBeTrue();

    $this->travel(2)->days();
    $this->artisan('igr:workspaces:purge-closed')->assertSuccessful();

    expect(Workspace::query()->whereKey($this->ws->id)->exists())->toBeFalse()
        ->and(DB::table('contacts')->where('workspace_id', $this->ws->id)->count())->toBe(0)
        ->and(DB::table('sites')->where('workspace_id', $this->ws->id)->count())->toBe(0)
        ->and(DB::table('workspace_user')->where('workspace_id', $this->ws->id)->count())->toBe(0)
        ->and(Storage::disk('local')->exists('inbox/'.$this->ws->id.'/in/2027/01/foto.jpg'))->toBeFalse()
        ->and(DB::table('contacts')->where('id', $kept->id)->exists())->toBeTrue()
        ->and(DB::table('audit_logs')->whereNull('workspace_id')->where('account_id', $this->ws->account_id)->where('action', 'workspace.purged')->exists())->toBeTrue();
});
