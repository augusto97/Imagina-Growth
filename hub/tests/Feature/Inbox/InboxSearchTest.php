<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Buscar a una persona en la bandeja (0.78.0): todas las palabras del nombre (con o sin tildes), el teléfono completo o sus
 * últimos dígitos, y con `status=all` también los chats cerrados.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->chat = fn (string $first, string $last, string $phone, string $status = 'open'): Conversation => ($this->in)(function () use ($first, $last, $phone, $status): Conversation {
        $contact = PhoneContact::findOrCreate($this->ws, $phone);
        $contact->forceFill(['first_name' => $first, 'last_name' => $last, 'name_prefix_bidx' => IdentityResolver::namePrefixes($this->ws->id, "{$first} {$last}")])->save();

        return Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $this->wa->id,
            'status' => $status, 'last_message_at' => now()]);
    });
    $this->search = fn (string $q, string $status = 'all'): array => collect($this->actingAs($this->owner)
        ->getJson("{$this->api}/conversations?".http_build_query(['q' => $q, 'status' => $status]))->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
});

it('cruza todas las palabras del nombre y encuentra los chats cerrados', function () {
    $maria = ($this->chat)('María', 'Restrepo', '+573001112233', 'closed');
    $other = ($this->chat)('María', 'Gómez', '+573004445566');

    expect(($this->search)('María Restrepo'))->toBe([$maria->publicId()])
        ->and(($this->search)('restrepo'))->toBe([$maria->publicId()])
        ->and(($this->search)('maria'))->toBe(collect([$maria->publicId(), $other->publicId()])->sort()->values()->all())
        ->and(($this->search)('María Restrepo', 'open'))->toBe([]);
});

it('encuentra por el final del teléfono, con cuatro dígitos o más', function () {
    $ana = ($this->chat)('Ana', 'Ruiz', '+573001114567');
    $luis = ($this->chat)('Luis', 'Peña', '+573009994567');

    expect(($this->search)('4567'))->toBe(collect([$ana->publicId(), $luis->publicId()])->sort()->values()->all())
        ->and(($this->search)('999 4567'))->toBe([$luis->publicId()])
        ->and(($this->search)('300 111 4567'))->toBe([$ana->publicId()])
        ->and(($this->search)('4568'))->toBe([])
        ->and(($this->search)('567'))->toBe([]);
});

it('la cola del teléfono sigue al número y la migración llena la de quienes ya estaban', function () {
    $chat = ($this->chat)('Ana', 'Ruiz', '+573001114567');
    $contact = ($this->in)(fn () => Contact::query()->findOrFail($chat->contact_id));
    expect($contact->phone_tail_bidx)->toBe(BlindIndex::phoneTail($this->ws->id, '+573001114567'));
    ($this->in)(fn () => $contact->forceFill(['phone' => '+573001118888'])->save());
    expect(($this->search)('4567'))->toBe([])->and(($this->search)('8888'))->toBe([$chat->publicId()]);
    ($this->in)(fn () => $contact->forceFill(['phone' => null])->save());
    expect($contact->phone_tail_bidx)->toBeNull();

    ($this->in)(fn () => $contact->forceFill(['phone' => '+573001118888'])->save());
    $broken = ($this->chat)('Luis', 'Peña', '+573009991111');
    DB::table('contacts')->update(['phone_tail_bidx' => null]);
    DB::table('contacts')->where('id', $broken->contact_id)->update(['phone' => 'no-es-un-cifrado']);
    (require database_path('migrations/2027_09_28_780401_add_phone_tail_bidx_to_contacts.php'))->up();
    expect(($this->search)('8888'))->toBe([$chat->publicId()])
        ->and(DB::table('contacts')->where('id', $broken->contact_id)->value('phone_tail_bidx'))->toBeNull();
});
