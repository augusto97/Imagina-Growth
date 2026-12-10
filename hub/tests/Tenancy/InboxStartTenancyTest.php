<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * «Nuevo chat» (C1, 0.27.0, hub/CLAUDE.md §4): empezar un chat nunca toca a la persona, la cuenta ni la conversación de
 * otro espacio de trabajo, ni por su ID ni por su número; tampoco ver su chat desde la cita o el lead (K2).
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO'])->save();
        [$account, $contact, $chat] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567',
                'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567')]);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'assignee_id' => null]);

            return [$account, $contact, $chat];
        });
        $this->{$k} = (object) compact('owner', 'ws', 'account', 'contact', 'chat');
    }
});

it('no abre ni crea chats con la persona o la cuenta de otro espacio de trabajo', function () {
    $api = "/api/w/{$this->b->ws->publicId()}/inbox/conversations";

    $this->actingAs($this->b->owner)->postJson($api, ['contact_id' => $this->a->contact->publicId()])->assertNotFound();
    $this->actingAs($this->b->owner)->postJson($api, ['contact_id' => $this->b->contact->publicId(), 'channel_account_id' => $this->a->account->publicId()])
        ->assertNotFound();
    // Quien no es miembro de B no llega a la bandeja de B.
    $this->actingAs($this->a->owner)->postJson($api, ['phone' => '+573001234567'])->assertNotFound();

    // El mismo número en B abre el chat de B, nunca el de A.
    $this->actingAs($this->b->owner)->postJson($api, ['phone' => '+573001234567'])
        ->assertOk()->assertJson(['conversation_id' => $this->b->chat->publicId(), 'created' => false, 'contact_created' => false]);

    // Un número nuevo en B crea la persona y el chat en B.
    $res = $this->actingAs($this->b->owner)->postJson($api, ['phone' => '+573155550000'])->assertCreated();
    $chat = Conversation::withoutGlobalScopes()->findOrFail(substr((string) $res->json('conversation_id'), 4));
    expect($chat->workspace_id)->toBe($this->b->ws->id)
        ->and($chat->channel_account_id)->toBe($this->b->account->id)
        ->and(Contact::withoutGlobalScopes()->findOrFail($chat->contact_id)->workspace_id)->toBe($this->b->ws->id)
        ->and(Conversation::withoutGlobalScopes()->where('workspace_id', $this->a->ws->id)->count())->toBe(1);
});

it('el chat de una persona desde la cita o el lead no muestra nada de otro espacio de trabajo (K2)', function () {
    app(CurrentWorkspace::class)->run($this->a->ws, fn () => Message::query()->create(['workspace_id' => $this->a->ws->id, 'contact_id' => $this->a->contact->id,
        'conversation_id' => $this->a->chat->id, 'channel_account_id' => $this->a->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => 'Mensaje de A']]));
    $b = "/api/w/{$this->b->ws->publicId()}/inbox/contacts";

    $this->actingAs($this->b->owner)->getJson("{$b}/{$this->a->contact->publicId()}/chat")->assertNotFound();
    $this->actingAs($this->a->owner)->getJson("{$b}/{$this->b->contact->publicId()}/chat")->assertNotFound();
    // La misma persona (mismo número) en B solo ve su propio chat, vacío.
    $this->actingAs($this->b->owner)->getJson("{$b}/{$this->b->contact->publicId()}/chat")
        ->assertOk()->assertJson(['conversation_id' => $this->b->chat->publicId(), 'messages' => []]);
});
