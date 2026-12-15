<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * «No leídos» en la lista de la bandeja (0.59.1): `unread=1` deja solo los chats con mensajes sin leer, se suma a la vista
 * y a los filtros, y `counts.unread_view` es el número del botón (lo que se ve sin ese filtro).
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->now = CarbonImmutable::parse('2026-12-15 10:00:00', 'UTC');
    $this->travelTo($this->now);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

/** Un chat abierto con lo que se le pase. */
function unreadChat($test, array $attrs = []): Conversation
{
    return ($test->in)(function () use ($test, $attrs): Conversation {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Cliente '.uniqid(), 'country' => 'CO']);

        return Conversation::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id,
            'status' => 'open', 'last_message_at' => $test->now->subMinutes(1)]);
    });
}

it('deja solo los chats con mensajes sin leer y se suma a la vista y a los filtros', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $mineUnread = unreadChat($this, ['unread_count' => 3, 'assignee_id' => $this->owner->id, 'labels' => ['vip']]);
    unreadChat($this, ['unread_count' => 0, 'assignee_id' => $this->owner->id, 'labels' => ['vip']]);
    $unassigned = unreadChat($this, ['unread_count' => 1, 'last_message_at' => $this->now->subMinutes(5)]);
    unreadChat($this, ['unread_count' => 2, 'status' => 'closed']);
    $agentChat = unreadChat($this, ['unread_count' => 4, 'assignee_id' => $agent->id, 'last_message_at' => $this->now->subMinutes(9)]);

    // Todas las abiertas: tres con mensajes sin leer. El número no cambia con el filtro puesto.
    $all = $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->assertJsonCount(4, 'data');
    expect($all->json('counts.unread_view'))->toBe(3)->and($all->json('counts.unread'))->toBe(3);
    $only = $this->actingAs($this->owner)->getJson("{$this->api}/conversations?unread=1")->assertOk();
    expect(array_column($only->json('data'), 'id'))->toBe([$mineUnread->publicId(), $unassigned->publicId(), $agentChat->publicId()])
        ->and($only->json('counts.unread_view'))->toBe(3);

    // Con la vista «Mías» y con una etiqueta: el número es el de esa lista.
    $mine = $this->actingAs($this->owner)->getJson("{$this->api}/conversations?view=mine")->assertOk()->assertJsonCount(2, 'data');
    expect($mine->json('counts.unread_view'))->toBe(1);
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?view=mine&unread=1")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mineUnread->publicId());
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?label=vip&unread=1")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('counts.unread_view', 1);
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?view=unassigned&unread=1")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $unassigned->publicId());

    // Todos los estados: también el cerrado con mensajes sin leer.
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?status=all&unread=1")->assertOk()
        ->assertJsonCount(4, 'data')->assertJsonPath('counts.unread_view', 4);
    // `unread=0` es la lista de siempre.
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?unread=0")->assertOk()->assertJsonCount(4, 'data');

    // Quien solo ve sus chats solo cuenta los suyos.
    $this->actingAs($agent)->getJson("{$this->api}/conversations?unread=1")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $agentChat->publicId())->assertJsonPath('counts.unread_view', 1);
});

it('sigue por páginas sin repetir chats y la página siguiente no trae los conteos', function () {
    $unread = [];
    for ($i = 0; $i < 35; $i++) {
        $unread[] = unreadChat($this, ['unread_count' => 1, 'last_message_at' => $this->now->subSeconds($i * 2)]);
        unreadChat($this, ['unread_count' => 0, 'last_message_at' => $this->now->subSeconds($i * 2 + 1)]);
    }

    $first = $this->actingAs($this->owner)->getJson("{$this->api}/conversations?unread=1")->assertOk()->assertJsonCount(30, 'data');
    expect($first->json('counts.unread_view'))->toBe(35)->and($first->json('next_before'))->not->toBeNull();
    $second = $this->actingAs($this->owner)->getJson("{$this->api}/conversations?unread=1&before=".urlencode((string) $first->json('next_before')))->assertOk();
    expect($second->json('counts'))->toBeNull()->and($second->json('next_before'))->toBeNull();

    $ids = array_merge(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id'));
    expect($ids)->toBe(array_map(fn (Conversation $c) => $c->publicId(), $unread));
});

it('rechaza un valor que no es sí o no', function () {
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?unread=talvez")->assertUnprocessable()->assertJsonValidationErrors('unread');
});
