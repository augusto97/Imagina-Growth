<?php

use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\TeamMembership;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Agency\AgencyWorld;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Salir de un negocio por cuenta propia desde Mi cuenta (0.81.0, modulos.md M01): cualquier rol, menos la única persona
 * dueña, y con lo mismo que pasa cuando lo quita otra persona (MemberLeavesTest).
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    Mail::fake();
    FakeMessageDispatcher::install();
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->url = '/api/me/workspaces/'.$this->ws->publicId();
    $this->member = fn (User $user): bool => TeamMembership::has($this->ws->id, $user->id);
});

it('un agente sale: ya no entra, pierde los avisos y sus chats quedan sin asignar, solo en ese negocio', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $other->users()->attach($this->agent->id, ['role' => WorkspaceRole::Agent->value]);
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $ws = ['workspace_id' => $this->ws->id];
        PushSubscription::query()->create($ws + ['user_id' => $this->agent->id, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/a', 'endpoint_hash' => str_repeat('a', 64), 'keys' => ['p256dh' => 'x', 'auth' => 'y']]);
        $this->chat = Conversation::query()->create($ws + ['contact_id' => $this->contact->id, 'channel_account_id' => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail()->id, 'status' => 'open', 'assignee_id' => $this->agent->id]);
    });

    $this->actingAs($this->agent)->deleteJson($this->url)->assertOk();
    expect(($this->member)($this->agent))->toBeFalse()->and($this->chat->fresh()->assignee_id)->toBeNull()
        ->and(DB::table('push_subscriptions')->where('user_id', $this->agent->id)->count())->toBe(0)
        ->and(TeamMembership::has($other->id, $this->agent->id))->toBeTrue();
    $this->getJson('/api/w/'.$this->ws->publicId())->assertNotFound();

    // El registro dice que se fue por su cuenta, y para los avisos escritos a mano cuenta como quien ya no está.
    $log = DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'member.left')->sole();
    expect($log->user_id)->toBe($this->agent->id)
        ->and(TeamMembership::withoutFormer($this->ws->id, [$this->agent->email, 'contadora@afuera.co']))->toBe(['contadora@afuera.co']);
});

it('la única persona dueña no puede salir; con otra dueña sí', function () {
    $this->actingAs($this->owner)->deleteJson($this->url)->assertUnprocessable()->assertJsonPath('error', 'last_owner');
    expect(($this->member)($this->owner))->toBeTrue();

    $second = $this->addMember($this->ws, WorkspaceRole::Owner, true);
    $this->deleteJson($this->url)->assertOk();
    expect(($this->member)($this->owner))->toBeFalse()->and(($this->member)($second))->toBeTrue();
});

it('quien no ha activado la verificación en dos pasos que le pide el negocio también puede salir', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin);
    $this->actingAs($admin)->getJson('/api/w/'.$this->ws->publicId())->assertForbidden();
    $this->deleteJson($this->url)->assertOk();
    expect(($this->member)($admin))->toBeFalse();
});

it('nadie sale de un negocio donde no está, y quien entra por la agencia lo hace allá', function () {
    $this->actingAs(User::factory()->create())->deleteJson($this->url)->assertNotFound();
    $this->flushSession();
    $this->actingAs($this->agent)->deleteJson('/api/me/workspaces/ws_01J00000000000000000000000')->assertNotFound();
    $this->flushSession();
    $w = AgencyWorld::make($this);
    $this->actingAs($w->member)->deleteJson('/api/me/workspaces/'.$w->a->publicId())->assertNotFound();
    // De la agencia y además del equipo del negocio: seguiría entrando, así que no se le dice que salió.
    $w->a->users()->attach($w->member->id, ['role' => WorkspaceRole::Agent->value]);
    $this->deleteJson('/api/me/workspaces/'.$w->a->publicId())->assertUnprocessable()->assertJsonPath('error', 'via_agency');
    expect(TeamMembership::has($w->a->id, $w->member->id))->toBeTrue();
});
