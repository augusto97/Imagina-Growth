<?php

use App\Domain\Bookings\Actions\BookAppointment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Feature/Leads/LeadsHelpers.php';
require_once __DIR__.'/../Feature/Bookings/BookingFixtures.php';

/*
 * Auditoría de seguridad (0.42.0, hub/CLAUDE.md §4): la revisión del agente con IA, la revisión de leads, «Agregar
 * al embudo» y las citas nunca tocan lo de otro espacio de trabajo, ni siquiera con un ID público válido de allá.
 * (Los avisos de Meta entre negocios están en tests/Feature/Security/WebhookScopeTest.php.) Prefijo: «sft».
 */

function sftIn(Workspace $ws, Closure $fn): mixed
{
    return app(CurrentWorkspace::class)->run($ws, $fn);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    leadsSetUp($this);
    FakeMessageDispatcher::install();
    bookingFakeLeads();
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($this->owner)->putJson("{$this->api}/leads/settings", ['chat_leads' => 'suggest'])->assertOk();

    // Lo del otro negocio: una persona con su chat, su turno del agente, su lead y su cita.
    $this->b = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $this->b->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $b = $this->b;
    [$this->bContact, $this->bChat, $this->bTurn, $this->bLead] = sftIn($b, function () use ($b) {
        $contact = Contact::query()->create(['workspace_id' => $b->id, 'first_name' => 'Rosa', 'email' => 'rosa@otro.co', 'email_bidx' => BlindIndex::email($b->id, 'rosa@otro.co')]);
        $account = strtoupper((string) Str::ulid());
        DB::table('channel_accounts')->insert(['id' => $account, 'workspace_id' => $b->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'display_name' => 'WhatsApp', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);
        $chat = Conversation::query()->create(['workspace_id' => $b->id, 'contact_id' => $contact->id, 'channel_account_id' => $account, 'status' => 'open',
            'last_message_at' => now(), 'unread_count' => 1, 'lead_suggested_at' => now()]);
        $turn = AgentTurn::query()->create(['workspace_id' => $b->id, 'conversation_id' => $chat->id, 'mode' => 'auto', 'status' => 'replied', 'is_test' => false]);
        $lead = Lead::query()->create(['workspace_id' => $b->id, 'contact_id' => $contact->id, 'stage' => 'new', 'origin' => 'whatsapp', 'origin_ref' => $chat->id,
            'score' => 10, 'temperature' => 'cold', 'score_reasons' => [], 'last_activity_at' => now()]);

        return [$contact, $chat, $turn, $lead];
    });
    $service = bookingService($b);
    bookingHours($b);
    $this->bAppointment = bookingIn($b, fn () => app(BookAppointment::class)->handle($b, $service, CarbonImmutable::parse('2026-12-01T15:00:00Z'), null, $this->bContact->id));
});

it('la revisión del agente con IA no abre ni califica un turno de otro negocio', function () {
    foreach ([$this->owner, $this->agent] as $user) {
        $this->actingAs($user)->getJson("{$this->api}/agent/turns/{$this->bTurn->publicId()}")->assertNotFound();
        $this->actingAs($user)->putJson("{$this->api}/agent/turns/{$this->bTurn->publicId()}/review", ['review_status' => 'wrong'])->assertNotFound();
        expect(collect($this->actingAs($user)->getJson("{$this->api}/agent/review")->assertOk()->json('data'))->pluck('id')->all())->not->toContain($this->bTurn->publicId());
    }
    expect(sftIn($this->b, fn () => $this->bTurn->fresh()->review_status))->toBeNull();
});

it('la revisión de leads no confirma ni descarta chats ni leads de otro negocio', function () {
    foreach ([$this->owner, $this->agent] as $user) {
        $review = $this->actingAs($user)->getJson("{$this->api}/leads/review")->assertOk();
        expect(collect($review->json('suggested'))->pluck('conversation_id')->all())->not->toContain($this->bChat->publicId())
            ->and(collect($review->json('weak'))->pluck('lead_id')->all())->not->toContain($this->bLead->publicId());
        $this->actingAs($user)->postJson("{$this->api}/leads/review/confirm", ['conversation_id' => $this->bChat->publicId()])->assertNotFound();
        $this->actingAs($user)->postJson("{$this->api}/leads/review/dismiss", ['relationship' => 'personal', 'conversation_ids' => [$this->bChat->publicId()], 'lead_ids' => [$this->bLead->publicId()]])
            ->assertOk()->assertJsonPath('contacts', 0);
    }
    expect(sftIn($this->b, fn () => Lead::query()->count()))->toBe(1)
        ->and(sftIn($this->b, fn () => $this->bContact->fresh()->relationship))->toBeNull()
        ->and(Lead::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(0);
});

it('«Agregar al embudo» no acepta una persona de otro negocio', function () {
    foreach ([$this->owner, $this->agent] as $user) {
        $this->actingAs($user)->postJson("{$this->api}/leads", ['contact_id' => $this->bContact->publicId(), 'value' => 500000])
            ->assertUnprocessable()->assertJsonValidationErrors('contact_id');
    }
    expect(Lead::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(0)
        ->and(sftIn($this->b, fn () => $this->bLead->fresh()->value_ws))->toBeNull();
});

it('nadie cambia una cita de otro negocio', function () {
    $before = $this->bAppointment->status;
    foreach ([$this->owner, $this->agent] as $user) {
        $this->actingAs($user)->postJson("{$this->api}/bookings/appointments/{$this->bAppointment->publicId()}/confirm")->assertNotFound();
        $this->actingAs($user)->postJson("{$this->api}/bookings/appointments/{$this->bAppointment->publicId()}/cancel")->assertNotFound();
    }
    expect(bookingIn($this->b, fn () => $this->bAppointment->fresh()->status))->toBe($before);
});
