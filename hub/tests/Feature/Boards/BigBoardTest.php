<?php

use App\Domain\Boards\Models\ContactBoard;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Un tablero con muchas personas (0.84.0, C29): el panel lo vuelve a pedir cada 20 segundos, y con 2.000 eran 731 KB cada vez.
 * Ahora llegan las primeras de cada columna, con cuántas hay de verdad, y si nada cambió no se manda nada.
 */
beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (Closure $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->board = $this->actingAs($this->owner)->postJson("{$this->api}/boards", ['name' => 'Ventas', 'columns' => [['label' => 'Nuevos'], ['label' => 'Cotizados'], ['label' => 'Ganados']]])->assertCreated()->json();
    $this->keys = array_column($this->board['columns'], 'key');
    // Personas en una columna, en orden: «Persona 1» va arriba.
    $this->people = function (int $column, int $from, int $to, ?string $assignee = null): void {
        ($this->in)(function () use ($column, $from, $to, $assignee) {
            $account = ChannelAccount::query()->firstOrCreate(['workspace_id' => $this->ws->id, 'external_id' => '1111'],
                ['channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'config' => []]);
            $board = ContactBoard::findByPublicId($this->board['id']);
            $stamp = ['created_at' => now(), 'updated_at' => now()];
            $contacts = $chats = $cards = [];
            foreach (range($from, $to) as $i) {
                $contact = new Contact(['workspace_id' => $this->ws->id, 'first_name' => "Persona $i", 'country' => 'CO']);
                $contacts[] = ['id' => $id = (string) Str::ulid()] + $contact->getAttributes() + $stamp;
                $chats[] = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $id, 'channel_account_id' => $account->id, 'status' => 'open',
                    'assignee_id' => $assignee, 'last_message_at' => now(), 'awaiting_since' => now()] + $stamp;
                $cards[] = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'board_id' => $board->id, 'contact_id' => $id, 'column_key' => $this->keys[$column],
                    'position' => $i * 1024, 'moved_at' => now()] + $stamp;
            }
            foreach (['contacts' => $contacts, 'conversations' => $chats, 'contact_board_cards' => $cards] as $table => $rows) {
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }
        });
    };
    $this->show = fn (string $query = '', array $headers = [], $user = null) => $this->actingAs($user ?? $this->owner)->getJson("{$this->api}/boards/{$this->board['id']}$query", $headers);
    $this->names = fn ($response, int $column): array => array_map(fn (array $c) => $c['contact']['name'], $response->json("columns.$column.cards"));
});

it('trae las primeras de cada columna y dice cuántas hay; «Ver más» pide más solo de una', function () {
    ($this->people)(0, 1, 7);
    ($this->people)(1, 1, 3);

    $first = ($this->show)('?top=5')->assertOk();
    expect(($this->names)($first, 0))->toBe(['Persona 1', 'Persona 2', 'Persona 3', 'Persona 4', 'Persona 5'])
        ->and(($this->names)($first, 1))->toHaveCount(3)->and(($this->names)($first, 2))->toBe([])
        ->and(array_column($first->json('columns'), 'count'))->toBe([7, 3, 0])->and($first->json('total'))->toBe(10);

    $more = ($this->show)("?top=2&more[{$this->keys[0]}]=6")->assertOk();
    expect(($this->names)($more, 0))->toHaveCount(6)->and(($this->names)($more, 1))->toBe(['Persona 1', 'Persona 2'])
        ->and(array_column($more->json('columns'), 'count'))->toBe([7, 3, 0]);

    // Un panel de antes de la 0.84.0 no pide topes: le llegan todas.
    expect(($this->names)(($this->show)()->assertOk(), 0))->toHaveCount(7);
    ($this->show)('?top=0')->assertUnprocessable();
    ($this->show)('?top=5&more[x]=nada')->assertUnprocessable();
});

it('si nada cambió responde sin volver a mandar el tablero, y si algo cambió lo manda', function () {
    ($this->people)(0, 1, 3);
    $tag = (string) ($this->show)('?top=5')->assertOk()->headers->get('ETag');
    expect($tag)->not->toBe('');

    $same = ($this->show)('?top=5', ['If-None-Match' => $tag]);
    expect($same->getStatusCode())->toBe(304)->and($same->getContent())->toBe('');

    $card = ($this->show)('?top=5')->json('columns.0.cards.0.id');
    $this->actingAs($this->owner)->putJson("{$this->api}/boards/{$this->board['id']}/cards/$card", ['column' => $this->keys[2], 'index' => 0])->assertOk();
    $moved = ($this->show)('?top=5', ['If-None-Match' => $tag])->assertOk();
    expect(($this->names)($moved, 2))->toBe(['Persona 1'])->and($moved->headers->get('ETag'))->not->toBe($tag);
});

it('un asesor cuenta y ve solo a las personas de sus chats, también por partes', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    ($this->people)(0, 1, 4);
    ($this->people)(0, 5, 9, $agent->id);

    $mine = ($this->show)('?top=3', [], $agent)->assertOk();
    expect(($this->names)($mine, 0))->toBe(['Persona 5', 'Persona 6', 'Persona 7'])->and($mine->json('columns.0.count'))->toBe(5)->and($mine->json('total'))->toBe(5);
});

it('con 2.000 personas la respuesta es corta y con las mismas consultas', function () {
    ($this->people)(0, 1, 60);
    DB::enableQueryLog();
    ($this->show)('?top=50')->assertOk();
    $few = count(DB::getQueryLog());

    ($this->people)(0, 61, 1000);
    ($this->people)(1, 1, 1000);
    DB::flushQueryLog();
    $big = ($this->show)('?top=50')->assertOk();
    expect($big->json('total'))->toBe(2000)->and(($this->names)($big, 0))->toHaveCount(50)->and(($this->names)($big, 1))->toHaveCount(50)
        ->and(strlen((string) $big->getContent()))->toBeLessThan(60_000)
        ->and(count(DB::getQueryLog()))->toBeLessThanOrEqual($few + 1);
});
