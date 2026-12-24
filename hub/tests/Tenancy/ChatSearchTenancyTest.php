<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;

/*
 * «Buscar en este chat» (0.88.0, `ChatSearch` y `ChatStretch`, hub/CLAUDE.md §4): nadie busca ni llega a un mensaje de otro negocio, ni
 * mezclando un chat suyo con un mensaje, una nota o un cursor ajenos.
 */
beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$chat, $message, $note] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}", 'config' => ['phone_number_id' => "300{$k}", 'access_token' => 'EAAB-prueba']]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567')]);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'last_inbound_at' => now()]);
            $m = new Message;
            $m->forceFill(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'conversation_id' => $chat->id, 'channel_account_id' => $account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'provider_message_id' => 'wamid.'.Str::random(8), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'queued_at' => now(),
                'payload' => ['type' => 'text', 'text' => 'Quiero la pintura celeste']])->save();
            $note = ConversationNote::query()->create(['workspace_id' => $ws->id, 'conversation_id' => $chat->id, 'user_id' => null, 'body' => 'Prefiere celeste']);

            return [$chat, $m, $note];
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'message' => $message, 'note' => $note, 'chat' => $chat,
            'url' => "/api/w/{$ws->publicId()}/inbox/conversations/{$chat->publicId()}"];
    }
});

it('no deja buscar ni llegar a un mensaje en el chat de otro espacio de trabajo', function () {
    [$a, $b] = [$this->a, $this->b];
    $crossed = "/api/w/{$b->ws->publicId()}/inbox/conversations/{$a->chat->publicId()}";
    $this->actingAs($b->owner);
    foreach ([$a->url, $crossed] as $url) {
        $this->postJson("{$url}/search", ['q' => 'celeste'])->assertNotFound();
        $this->getJson("{$url}/stretch?item={$a->message->publicId()}")->assertNotFound();
    }
    // Desde un chat propio, con lo del otro.
    $this->getJson("{$b->url}/stretch?item={$a->message->publicId()}")->assertNotFound();
    $this->getJson("{$b->url}/stretch?item={$a->note->publicId()}")->assertNotFound();
});

it('cada uno encuentra lo suyo, también con un cursor del otro', function () {
    [$a, $b] = [$this->a, $this->b];
    $this->actingAs($b->owner)->postJson("{$b->url}/search", ['q' => 'celeste'])->assertOk()->assertJsonCount(2, 'data.hits')
        ->assertJsonPath('data.hits', fn (array $hits): bool => collect($hits)->sort()->values()->all() === collect([$b->message->publicId(), $b->note->publicId()])->sort()->values()->all());
    $foreign = InboxCursor::encode(now()->addDay(), $a->message->publicId());
    $page = $this->getJson("{$b->url}/stretch?after=".urlencode(InboxCursor::encode(now()->subDay(), $a->message->publicId())).'&before='.urlencode($foreign))->assertOk()->json();
    expect(array_column($page['messages'], 'id'))->toBe([$b->message->publicId()])->and(array_column($page['notes'], 'id'))->toBe([$b->note->publicId()]);
});

it('quien no atiende ese chat no busca en él, y quien solo mira tampoco', function () {
    $a = $this->a;
    $agent = $this->addMember($a->ws, WorkspaceRole::Agent, true);
    $viewer = $this->addMember($a->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($agent)->postJson("{$a->url}/search", ['q' => 'celeste'])->assertNotFound();
    $this->actingAs($agent)->getJson("{$a->url}/stretch?item={$a->message->publicId()}")->assertNotFound();
    $this->actingAs($viewer)->postJson("{$a->url}/search", ['q' => 'celeste'])->assertForbidden();
    $this->actingAs($viewer)->getJson("{$a->url}/stretch?item={$a->message->publicId()}")->assertForbidden();
});
