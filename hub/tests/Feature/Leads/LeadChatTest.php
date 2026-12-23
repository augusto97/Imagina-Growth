<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Del lead y la cita al chat (K2, 0.27.0): el panel del lead, su tarjeta y la cita dicen los últimos mensajes y llevan
 * «Abrir chat» (`bandeja?contacto=`), con los permisos de la bandeja: quien solo ve sus chats no lee los de otros.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->agentUser = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (Closure $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

function leadWithChat($test, Contact $contact, ?string $owner = null): Lead
{
    return ($test->in)(fn () => Lead::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'stage' => 'new',
        'origin' => 'whatsapp', 'score' => 15, 'temperature' => 'cold', 'score_reasons' => [], 'last_activity_at' => now(), 'owner_id' => $owner]));
}

function chatWith($test, Contact $contact, ?string $assignee): Conversation
{
    return ($test->in)(fn () => Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id,
        'channel_account_id' => $test->wa->id, 'status' => 'open', 'assignee_id' => $assignee, 'last_message_at' => now()]));
}

function chatLine($test, Conversation $c, string $direction, string $text, int $minutesAgo, string $status = 'sent'): Message
{
    return ($test->in)(function () use ($test, $c, $direction, $text, $minutesAgo, $status): Message {
        $m = (new Message)->forceFill(['workspace_id' => $test->ws->id, 'contact_id' => $c->contact_id, 'conversation_id' => $c->id,
            'channel_account_id' => $c->channel_account_id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => $direction, 'kind' => 'service',
            'source_type' => 'inbox', 'status' => $direction === 'in' ? 'received' : $status, 'payload' => ['type' => 'text', 'text' => $text],
            'created_at' => now()->subMinutes($minutesAgo)]);
        $m->save();

        return $m;
    });
}

it('el panel del lead trae los últimos 3 mensajes del chat y la tarjeta el último', function () {
    $lead = leadWithChat($this, $this->contact);
    $c = chatWith($this, $this->contact, $this->owner->id);
    chatLine($this, $c, 'in', 'Hola, ¿tienen la talla M?', 40);
    chatLine($this, $c, 'out', 'Sí, en azul y negro.', 30);
    chatLine($this, $c, 'in', '¿Cuánto cuesta el envío?', 20);
    chatLine($this, $c, 'out', 'Esto nunca salió', 15, 'denied');
    chatLine($this, $c, 'out', 'A Bogotá llega gratis.', 10);

    $chat = $this->actingAs($this->owner)->getJson("{$this->api}/leads/{$lead->publicId()}")->assertOk()->json('chat');
    expect($chat['conversation_id'])->toBe($c->publicId())
        ->and($chat['channel'])->toBe('whatsapp')
        ->and($chat['taken'])->toBeFalse()
        ->and(array_column($chat['messages'], 'text'))->toBe(['Sí, en azul y negro.', '¿Cuánto cuesta el envío?', 'A Bogotá llega gratis.'])
        ->and(array_column($chat['messages'], 'direction'))->toBe(['out', 'in', 'out']);

    $row = collect($this->actingAs($this->owner)->getJson("{$this->api}/leads")->assertOk()->json('data'))->firstWhere('id', $lead->publicId());
    expect($row['chat']['conversation_id'])->toBe($c->publicId())
        ->and(array_column($row['chat']['messages'], 'text'))->toBe(['A Bogotá llega gratis.']);
});

it('sin chat dice si se puede empezar uno (hace falta su WhatsApp)', function () {
    $lead = leadWithChat($this, $this->contact);
    $chat = $this->actingAs($this->owner)->getJson("{$this->api}/leads/{$lead->publicId()}")->assertOk()->json('chat');
    expect($chat)->toMatchArray(['conversation_id' => null, 'taken' => false, 'can_start' => true, 'messages' => []]);

    $noPhone = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Sin número']));
    $lead2 = leadWithChat($this, $noPhone);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/leads/{$lead2->publicId()}")->assertOk()->json('chat.can_start'))->toBeFalse();
});

it('quien solo ve sus chats no lee el de otra persona del equipo: solo sabe que lo atiende alguien más', function () {
    $lead = leadWithChat($this, $this->contact, $this->agentUser->id);
    $c = chatWith($this, $this->contact, $this->owner->id);
    chatLine($this, $c, 'in', 'Un dato que el agente no debe ver', 5);

    $chat = $this->actingAs($this->agentUser)->getJson("{$this->api}/leads/{$lead->publicId()}")->assertOk()->json('chat');
    expect($chat)->toMatchArray(['conversation_id' => null, 'taken' => true, 'can_start' => false, 'messages' => []]);
    $row = collect($this->actingAs($this->agentUser)->getJson("{$this->api}/leads")->assertOk()->json('data'))->firstWhere('id', $lead->publicId());
    expect($row['chat']['messages'])->toBe([])
        ->and(json_encode($row))->not->toContain('no debe ver');

    // Con el chat asignado, ya lo lee.
    ($this->in)(fn () => $c->forceFill(['assignee_id' => $this->agentUser->id])->save());
    expect($this->actingAs($this->agentUser)->getJson("{$this->api}/leads/{$lead->publicId()}")->json('chat.messages.0.text'))->toBe('Un dato que el agente no debe ver');
});

it('la cita pide el chat de la persona con los mismos permisos', function () {
    $c = chatWith($this, $this->contact, $this->owner->id);
    chatLine($this, $c, 'in', '¿Puedo mover mi cita?', 5);
    $url = "{$this->api}/inbox/contacts/{$this->contact->publicId()}/chat";

    $this->actingAs($this->owner)->getJson($url)->assertOk()
        ->assertJson(['conversation_id' => $c->publicId(), 'messages' => [['direction' => 'in', 'text' => '¿Puedo mover mi cita?']]]);
    // El agente no ve a una persona que no atiende, y quien no usa la bandeja no llega.
    $this->actingAs($this->agentUser)->getJson($url)->assertNotFound();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson($url)->assertForbidden();
});
