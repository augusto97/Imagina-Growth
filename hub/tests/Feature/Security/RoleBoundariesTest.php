<?php

use App\Domain\Bookings\Actions\BookAppointment;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadSeller;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Leads/LeadsHelpers.php';
require_once __DIR__.'/../Bookings/BookingFixtures.php';

/*
 * Lo que ve y toca una persona con el rol de agente (0.42.0, auditoría de seguridad): la revisión del agente con IA,
 * la revisión de leads de los chats, «Agregar al embudo» y las citas, solo de los chats y las personas que ve.
 * Prefijo de las ayudas: «rb».
 */

beforeEach(function () {
    leadsSetUp($this);
    $this->ai = FakeAiGateway::install();
    $this->ai->enabled = false;
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->account = rbAccount($this);
});

function rbAccount($test): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('channel_accounts')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WhatsApp', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function rbContact($test, string $email, array $attrs = []): Contact
{
    return leadsContact($test, $attrs + ['email' => $email, 'email_bidx' => BlindIndex::email($test->ws->id, $email)]);
}

/** Un chat de WhatsApp a cargo de `$assignee` (o sin dueño, en la cola de `$team`). */
function rbChat($test, Contact $contact, ?User $assignee, ?string $team = null, array $attrs = []): Conversation
{
    return leadsRun($test, fn () => Conversation::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id,
        'channel_account_id' => $test->account, 'status' => 'open', 'assignee_id' => $assignee?->id, 'team_id' => $team,
        'last_message_at' => now(), 'unread_count' => 1]));
}

function rbTurn($test, ?Conversation $chat, bool $isTest = false): AgentTurn
{
    return leadsRun($test, fn () => AgentTurn::query()->create(['workspace_id' => $test->ws->id, 'conversation_id' => $chat?->id,
        'mode' => 'auto', 'status' => 'replied', 'is_test' => $isTest]));
}

it('un agente solo ve en la revisión del agente con IA los turnos de sus chats y de la cola de su equipo', function () {
    $team = leadsRun($this, fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->agent->id], 'method' => 'round_robin']));
    $mine = rbTurn($this, rbChat($this, rbContact($this, 'mia@cliente.co'), $this->agent));
    $queue = rbTurn($this, rbChat($this, rbContact($this, 'cola@cliente.co'), null, $team->id));
    $other = rbTurn($this, rbChat($this, rbContact($this, 'otra@cliente.co'), $this->owner));
    $test = rbTurn($this, null, true);

    $res = $this->actingAs($this->agent)->getJson("{$this->api}/agent/review")->assertOk();
    expect(collect($res->json('data'))->pluck('id')->sort()->values()->all())->toBe(collect([$mine->publicId(), $queue->publicId()])->sort()->values()->all())
        ->and($res->json('summary.turns'))->toBe(2)
        ->and($res->json('summary.conversations'))->toBe(2);
    // Las pruebas del agente («Pruébalo en vivo») no tienen chat ni datos de clientes: las ve quien usa la bandeja.
    expect(collect($this->actingAs($this->agent)->getJson("{$this->api}/agent/review?filter=test")->assertOk()->json('data'))->pluck('id')->all())->toBe([$test->publicId()]);

    $this->actingAs($this->agent)->getJson("{$this->api}/agent/turns/{$mine->publicId()}")->assertOk();
    $this->actingAs($this->agent)->getJson("{$this->api}/agent/turns/{$other->publicId()}")->assertNotFound();
    $this->actingAs($this->agent)->getJson("{$this->api}/agent/turns/{$test->publicId()}")->assertOk();
    $this->actingAs($this->agent)->putJson("{$this->api}/agent/turns/{$other->publicId()}/review", ['review_status' => 'wrong'])->assertNotFound();
    expect(leadsRun($this, fn () => $other->fresh()->review_status))->toBeNull();
    $this->actingAs($this->agent)->putJson("{$this->api}/agent/turns/{$mine->publicId()}/review", ['review_status' => 'ok'])->assertOk();

    // El dueño ve todo, también las pruebas.
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/review")->json('summary.turns'))->toBe(3)
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/agent/review?filter=test")->json('data.0.id'))->toBe($test->publicId());
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/turns/{$other->publicId()}")->assertOk();
});

it('la revisión de leads de un agente solo trae sus chats y sus leads, y no confirma ni descarta los de otros', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/leads/settings", ['chat_leads' => 'suggest'])->assertOk();
    $mineContact = rbContact($this, 'mia@cliente.co');
    $otherContact = rbContact($this, 'otra@cliente.co');
    $mine = rbChat($this, $mineContact, $this->agent, null, ['lead_suggested_at' => now()]);
    $other = rbChat($this, $otherContact, $this->owner, null, ['lead_suggested_at' => now()]);
    // Leads de chats con señales débiles (sin intención de compra): uno del agente y otro del dueño.
    $weakMine = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => rbContact($this, 'debil1@cliente.co')->id,
        'stage' => 'new', 'origin' => 'whatsapp', 'origin_ref' => rbChat($this, rbContact($this, 'x1@cliente.co'), $this->agent, null, ['intent' => 'other'])->id,
        'owner_id' => $this->agent->id, 'score' => 10, 'temperature' => 'cold', 'score_reasons' => [], 'last_activity_at' => now()]));
    $weakOther = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => rbContact($this, 'debil2@cliente.co')->id,
        'stage' => 'new', 'origin' => 'whatsapp', 'origin_ref' => rbChat($this, rbContact($this, 'x2@cliente.co'), $this->owner, null, ['intent' => 'other'])->id,
        'owner_id' => $this->owner->id, 'score' => 10, 'temperature' => 'cold', 'score_reasons' => [], 'last_activity_at' => now()]));

    $review = $this->actingAs($this->agent)->getJson("{$this->api}/leads/review")->assertOk();
    expect(collect($review->json('suggested'))->pluck('conversation_id')->all())->toBe([$mine->publicId()])
        ->and(collect($review->json('weak'))->pluck('lead_id')->all())->toBe([$weakMine->publicId()]);
    $owner = $this->actingAs($this->owner)->getJson("{$this->api}/leads/review")->assertOk();
    expect(collect($owner->json('suggested'))->pluck('conversation_id')->sort()->values()->all())->toBe(collect([$mine->publicId(), $other->publicId()])->sort()->values()->all())
        ->and(collect($owner->json('weak'))->pluck('lead_id')->sort()->values()->all())->toBe(collect([$weakMine->publicId(), $weakOther->publicId()])->sort()->values()->all());

    // Un chat que no ve: 404 al confirmarlo y nada al descartarlo.
    $this->actingAs($this->agent)->postJson("{$this->api}/leads/review/confirm", ['conversation_id' => $other->publicId()])->assertNotFound();
    expect(leadsRun($this, fn () => Lead::query()->where('contact_id', $otherContact->id)->exists()))->toBeFalse()
        ->and($otherContact->fresh()->relationship)->toBeNull();
    $this->actingAs($this->agent)->postJson("{$this->api}/leads/review/dismiss", ['relationship' => 'personal', 'conversation_ids' => [$other->publicId()], 'lead_ids' => [$weakOther->publicId()]])
        ->assertOk()->assertJsonPath('contacts', 0);
    expect($otherContact->fresh()->relationship)->toBeNull()
        ->and(leadsRun($this, fn () => Lead::query()->whereKey($weakOther->id)->exists()))->toBeTrue();

    // Su propio chat sí.
    $this->actingAs($this->agent)->postJson("{$this->api}/leads/review/confirm", ['conversation_id' => $mine->publicId()])->assertCreated();
    expect(leadsRun($this, fn () => Lead::query()->where('contact_id', $mineContact->id)->exists()))->toBeTrue();
});

it('«Agregar al embudo» de un agente: solo personas que ve, sin tocar ni mostrar el lead de otra persona del equipo', function () {
    $hidden = rbContact($this, 'oculta@cliente.co');
    $added = rbContact($this, 'agregada@cliente.co', ['first_source' => ['channel' => 'manual', 'via' => 'team', 'by' => $this->agent->publicId()]]);
    $shared = rbContact($this, 'compartida@cliente.co');
    rbChat($this, $shared, $this->agent);
    $ownerLead = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $shared->id, 'stage' => 'new', 'origin' => 'form',
        'owner_id' => $this->owner->id, 'service' => 'Asesoría laboral', 'score' => 40, 'temperature' => 'warm', 'score_reasons' => [], 'last_activity_at' => now()->subDays(3)]));
    // El dueño es el único vendedor activo: el reparto por turnos le daría el lead nuevo.
    leadsRun($this, fn () => LeadSeller::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'active' => true, 'services' => []]));

    // Una persona que no ve: como si no existiera.
    $this->actingAs($this->agent)->postJson("{$this->api}/leads", ['contact_id' => $hidden->publicId()])
        ->assertUnprocessable()->assertJsonValidationErrors('contact_id');
    expect(leadsRun($this, fn () => Lead::query()->where('contact_id', $hidden->id)->exists()))->toBeFalse();

    // Una que ve, pero con un lead abierto de otra persona: no se actualiza ni se muestra su ficha.
    $res = $this->actingAs($this->agent)->postJson("{$this->api}/leads", ['contact_id' => $shared->publicId(), 'value' => 900000])
        ->assertUnprocessable()->assertJsonValidationErrors('contact_id');
    expect($res->json())->not->toHaveKey('id')
        ->and(leadsRun($this, fn () => LeadActivity::query()->where('lead_id', $ownerLead->id)->count()))->toBe(0)
        ->and(leadsRun($this, fn () => $ownerLead->fresh()))->value_ws->toBeNull()
        ->owner_id->toBe($this->owner->id);

    // La que agregó: el lead nuevo queda a su cargo aunque el reparto se lo diera a otra persona.
    $created = $this->actingAs($this->agent)->postJson("{$this->api}/leads", ['contact_id' => $added->publicId()])->assertCreated();
    $lead = leadsRun($this, fn () => Lead::query()->where('contact_id', $added->id)->firstOrFail());
    expect($created->json('id'))->toBe($lead->publicId())->and($lead->owner_id)->toBe($this->agent->id)
        ->and(leadsRun($this, fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'owner')->value('actor')))->toBe($this->agent->id);
    // Repetir devuelve el mismo lead (ya es suyo).
    expect($this->actingAs($this->agent)->postJson("{$this->api}/leads", ['contact_id' => $added->publicId()])->assertCreated()->json('id'))->toBe($lead->publicId());

    // El dueño ve a todos: recibe el lead abierto de esa persona.
    expect($this->actingAs($this->owner)->postJson("{$this->api}/leads", ['contact_id' => $shared->publicId()])->assertCreated()->json('id'))->toBe($ownerLead->publicId());
});

it('un agente solo cambia las citas de las personas que ve', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    FakeMessageDispatcher::install();
    bookingFakeLeads();
    $service = bookingService($this->ws);
    bookingHours($this->ws);
    $visible = rbContact($this, 'visible@cliente.co', ['first_source' => ['channel' => 'manual', 'via' => 'team', 'by' => $this->agent->publicId()]]);
    $hidden = rbContact($this, 'oculta@cliente.co');
    $book = fn (Contact $c, string $at): Appointment => bookingIn($this->ws, fn () => app(BookAppointment::class)->handle($this->ws, $service, CarbonImmutable::parse($at), null, $c->id));
    $mine = $book($visible, '2026-12-01T14:00:00Z');
    $theirs = $book($hidden, '2026-12-01T16:00:00Z');

    $this->actingAs($this->agent)->postJson("{$this->api}/bookings/appointments/{$theirs->publicId()}/cancel")->assertNotFound();
    $this->actingAs($this->agent)->postJson("{$this->api}/bookings/appointments/{$theirs->publicId()}/confirm")->assertNotFound();
    expect(bookingIn($this->ws, fn () => $theirs->fresh()->status))->toBe($theirs->status);
    $this->actingAs($this->agent)->postJson("{$this->api}/bookings/appointments/{$mine->publicId()}/confirm")->assertOk()->assertJsonPath('status', 'confirmed');
    $this->actingAs($this->owner)->postJson("{$this->api}/bookings/appointments/{$theirs->publicId()}/confirm")->assertOk()->assertJsonPath('status', 'confirmed');
});
