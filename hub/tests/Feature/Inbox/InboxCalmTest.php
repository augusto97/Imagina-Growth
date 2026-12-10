<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Menos ruido en la bandeja (C8, 0.27.0): «Atender el siguiente» con la regla de `WaitingChats`, el filtro por etiqueta
 * con las etiquetas que la persona ve y el orden «Quién lleva más esperando» por páginas.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->now = CarbonImmutable::parse('2026-12-10 10:00:00', 'UTC');
    $this->travelTo($this->now);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

/** Un chat con lo que se le pase (abierto por defecto). */
function calmChat($test, array $attrs = []): Conversation
{
    return ($test->in)(function () use ($test, $attrs): Conversation {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Cliente '.uniqid(), 'country' => 'CO']);

        return Conversation::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id,
            'status' => 'open', 'last_message_at' => $test->now->subMinutes(1)]);
    });
}

it('dice cuál es el siguiente chat que espera a una persona: el que lleva más esperando', function () {
    calmChat($this, ['awaiting_since' => $this->now->subMinutes(90)]); // espera, pero la IA lo atiende: no cuenta
    calmChat($this, ['ai_hold' => 'handoff', 'awaiting_since' => $this->now->subMinutes(5)]);
    $oldest = calmChat($this, ['ai_hold' => 'review', 'awaiting_since' => $this->now->subMinutes(40)]);
    calmChat($this, ['ai_hold' => 'handoff']); // sin hora de espera: al final
    calmChat($this, ['ai_hold' => 'handoff', 'awaiting_since' => $this->now->subMinutes(120), 'status' => 'pending']); // en espera: no

    $res = $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk();
    expect($res->json('counts.needs_person'))->toBe(3)->and($res->json('next_waiting'))->toBe($oldest->publicId());

    // El agente solo ve los suyos: sin ninguno que espere, no hay siguiente.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("{$this->api}/conversations")->assertOk()
        ->assertJsonPath('counts.needs_person', 0)->assertJsonPath('next_waiting', null);
});

it('da las etiquetas de los chats que la persona ve, las más usadas primero, y filtra la lista por una', function () {
    calmChat($this, ['labels' => ['mayorista', 'vip']]);
    calmChat($this, ['labels' => ['vip']]);
    calmChat($this, ['labels' => ['garantia'], 'status' => 'closed']);
    calmChat($this, ['labels' => []]);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    calmChat($this, ['labels' => ['solo-del-agente'], 'assignee_id' => $agent->id]);

    $this->actingAs($this->owner)->getJson("{$this->api}/labels")->assertOk()
        ->assertExactJson(['data' => ['vip', 'garantia', 'mayorista', 'solo-del-agente']]);
    // Quien solo ve sus chats, solo ve sus etiquetas.
    $this->actingAs($agent)->getJson("{$this->api}/labels")->assertOk()->assertExactJson(['data' => ['solo-del-agente']]);

    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?label=vip")->assertOk()->assertJsonCount(2, 'data');
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?label=garantia&status=all")->assertOk()->assertJsonCount(1, 'data');
});
