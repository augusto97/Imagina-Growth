<?php

use App\Domain\Boards\Models\ContactBoard;
use App\Domain\Boards\Models\ContactBoardCard;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * Tableros con columnas propias (0.43.0, hub/CLAUDE.md §4): los tableros y sus personas de un espacio de trabajo no se
 * ven, no se cambian ni se usan desde otro, ni desde el tablero ni desde el chat.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-08 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$contact, $chat, $board, $card] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "400{$k}", 'config' => []]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Ana {$k}", 'country' => 'CO']);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'last_message_at' => now()]);
            $board = ContactBoard::query()->create(['workspace_id' => $ws->id, 'name' => "Postventa {$k}", 'shared' => true,
                'columns' => [['key' => "uno{$k}000", 'label' => 'Uno', 'color' => 'gray'], ['key' => "dos{$k}000", 'label' => 'Dos', 'color' => 'blue']]]);
            $card = ContactBoardCard::query()->create(['board_id' => $board->id, 'contact_id' => $contact->id, 'column_key' => "uno{$k}000", 'position' => 0]);

            return [$contact, $chat, $board, $card];
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'contact' => $contact, 'chat' => $chat, 'board' => $board, 'card' => $card,
            'api' => "/api/w/{$ws->publicId()}"];
    }
});

it('no deja ver, cambiar ni borrar los tableros de otro espacio de trabajo', function () {
    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/boards")->assertNotFound();
    expect(array_column($this->actingAs($this->b->owner)->getJson("{$this->b->api}/boards")->assertOk()->json('data'), 'name'))->toBe(['Postventa b']);

    $id = $this->a->board->publicId();
    $this->actingAs($this->b->owner)->getJson("{$this->b->api}/boards/{$id}")->assertNotFound();
    $this->actingAs($this->b->owner)->putJson("{$this->b->api}/boards/{$id}", ['name' => 'Robado', 'columns' => [['label' => 'X']]])->assertNotFound();
    $this->actingAs($this->b->owner)->deleteJson("{$this->b->api}/boards/{$id}")->assertNotFound();
    expect(ContactBoard::query()->withoutGlobalScopes()->whereKey($this->a->board->id)->value('name'))->toBe('Postventa a');
});

it('no deja mover, sacar ni poner personas de otro espacio de trabajo', function () {
    $a = $this->a;
    $b = $this->b;
    // Una tarjeta de A por el tablero de B, o por el de A desde B.
    $this->actingAs($b->owner)->putJson("{$b->api}/boards/{$b->board->publicId()}/cards/{$a->card->publicId()}", ['column' => 'dosb000'])->assertNotFound();
    $this->actingAs($b->owner)->deleteJson("{$b->api}/boards/{$a->board->publicId()}/cards/{$a->card->publicId()}")->assertNotFound();
    // Una persona de A en el tablero de B.
    $this->actingAs($b->owner)->postJson("{$b->api}/boards/{$b->board->publicId()}/cards", ['contact_id' => $a->contact->publicId(), 'column' => 'unob000'])->assertNotFound();
    expect(ContactBoardCard::query()->withoutGlobalScopes()->whereKey($a->card->id)->value('column_key'))->toBe('unoa000')
        ->and(ContactBoardCard::query()->withoutGlobalScopes()->where('workspace_id', $b->ws->id)->count())->toBe(1);
});

it('desde el chat solo se usan los tableros y los chats del mismo espacio de trabajo', function () {
    $a = $this->a;
    $b = $this->b;
    $this->actingAs($b->owner)->getJson("{$b->api}/inbox/conversations/{$a->chat->publicId()}/boards")->assertNotFound();
    $this->actingAs($b->owner)->postJson("{$b->api}/inbox/conversations/{$a->chat->publicId()}/boards/{$b->board->publicId()}", ['column' => 'dosb000'])->assertNotFound();
    $this->actingAs($b->owner)->postJson("{$b->api}/inbox/conversations/{$b->chat->publicId()}/boards/{$a->board->publicId()}", ['column' => 'dosa000'])->assertNotFound();

    $mine = $this->actingAs($b->owner)->getJson("{$b->api}/inbox/conversations/{$b->chat->publicId()}/boards")->assertOk()->json('data');
    expect(array_column($mine, 'name'))->toBe(['Postventa b'])->and($mine[0]['card']['column'])->toBe('unob000');
    expect(ContactBoardCard::query()->withoutGlobalScopes()->whereKey($a->card->id)->value('column_key'))->toBe('unoa000');
});
