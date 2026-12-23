<?php

use App\Domain\Contacts\Models\ContactRelationshipType;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Los números de la bandeja con miles de chats abiertos (0.84.0, C9): quién es personal se compara con una lista corta en vez de
 * buscarlo por cada chat (con 15.000 abiertos, de 400 a 60 ms), y los números son los mismos.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    // Chats abiertos: el tipo de cada contacto, si es de quien mira y cuántos sin leer.
    $this->chats = function (array $rows): void {
        foreach ($rows as [$relationship, $mine, $unread]) {
            $contact = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'country' => 'CO', 'relationship' => $relationship, 'created_at' => now(), 'updated_at' => now()];
            DB::table('contacts')->insert($contact);
            DB::table('conversations')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $contact['id'], 'channel_account_id' => $this->wa->id, 'status' => 'open',
                'ai_mode' => 'off', 'assignee_id' => $mine ? $this->owner->id : null, 'unread_count' => $unread, 'ai_hold' => $unread > 1 ? 'handoff' : null, 'last_message_at' => now(),
                'created_at' => now(), 'updated_at' => now()]);
        }
    };
    $this->counts = function (): array {
        DB::enableQueryLog();
        $counts = ($this->in)(fn () => app(InboxQuery::class)->list($this->ws, $this->owner->id, true, []))['counts'];
        $this->sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::flushQueryLog();

        return array_intersect_key($counts, array_flip(['mine', 'unassigned', 'unread', 'needs_person', 'personal']));
    };
    // La subconsulta que se repite por cada chat abierto.
    $this->perChat = '`contacts`.`id` = `conversations`.`contact_id`';
});

it('sin contactos personales, o con unos pocos, los números son los de siempre y no se busca chat por chat', function () {
    expect(($this->counts)())->toBe(['mine' => 0, 'unassigned' => 0, 'unread' => 0, 'needs_person' => 0, 'personal' => 0]);

    ($this->chats)([[null, true, 0], ['customer', false, 1], [null, false, 2]]);
    expect(($this->counts)())->toBe(['mine' => 1, 'unassigned' => 2, 'unread' => 2, 'needs_person' => 1, 'personal' => 0])
        ->and($this->sql)->not->toContain($this->perChat);

    ($this->in)(fn () => ContactRelationshipType::query()->create(['workspace_id' => $this->ws->id, 'key' => 'c_vecinos', 'name' => 'Vecinos', 'is_business' => false, 'marketing' => false, 'ai_replies' => false, 'alerts' => false]));
    ContactRelationship::forget($this->ws->id);
    ($this->chats)([['personal', true, 3], ['supplier', false, 1], ['c_vecinos', false, 1], ['team', false, 0]]);
    expect(($this->counts)())->toBe(['mine' => 1, 'unassigned' => 2, 'unread' => 2, 'needs_person' => 1, 'personal' => 3])
        ->and($this->sql)->not->toContain($this->perChat);
});

it('con cientos de contactos personales también cuadran', function () {
    ($this->chats)([[null, true, 1], ['personal', false, 1], ['team', false, 0]]);
    DB::table('contacts')->insert(array_map(fn (): array => ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'country' => 'CO', 'relationship' => 'supplier',
        'created_at' => now(), 'updated_at' => now()], range(1, 505)));

    expect(($this->counts)())->toBe(['mine' => 1, 'unassigned' => 0, 'unread' => 1, 'needs_person' => 0, 'personal' => 1])
        ->and($this->sql)->toContain($this->perChat);
});
