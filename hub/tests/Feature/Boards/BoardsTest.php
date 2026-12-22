<?php

use App\Domain\Boards\Models\ContactBoard;
use App\Domain\Boards\Models\ContactBoardCard;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * Tableros con columnas propias (0.43.0, modulos.md M11): un asesor arma su tablero con los nombres y el orden que
 * quiera y mueve a las personas de columna desde el tablero o desde el chat con un desplegable.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-08 10:00:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->other = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->in = fn (Closure $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    [$this->ana, $this->luis, $this->eva, $this->chat] = ($this->in)(function () {
        $account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => '1111', 'config' => []]);
        $ana = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'last_name' => 'Gómez', 'country' => 'CO']);
        $luis = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Luis', 'country' => 'CO']);
        $eva = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Eva', 'country' => 'CO']);
        // El chat de Ana es del asesor; Luis y Eva no tienen chat suyo.
        $chat = Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $ana->id, 'channel_account_id' => $account->id,
            'status' => 'open', 'assignee_id' => $this->agent->id, 'last_message_at' => now(), 'awaiting_since' => now()]);

        return [$ana, $luis, $eva, $chat];
    });
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->columns = [['label' => 'Por llamar', 'color' => 'blue'], ['label' => 'Enviado catálogo'], ['label' => 'Esperando pago', 'color' => 'yellow']];
});

function boardOf($test, $user = null, array $body = []): array
{
    return $test->actingAs($user ?? $test->owner)->postJson("{$test->api}/boards", $body + ['name' => 'Postventa', 'columns' => $test->columns])
        ->assertCreated()->json();
}

it('crea un tablero con las columnas en el orden y con los nombres que pone el asesor', function () {
    $board = boardOf($this, $this->agent);

    expect($board['name'])->toBe('Postventa')
        ->and(array_column($board['columns'], 'label'))->toBe(['Por llamar', 'Enviado catálogo', 'Esperando pago'])
        ->and(array_column($board['columns'], 'color'))->toBe(['blue', 'gray', 'yellow'])
        ->and($board['mine'])->toBeTrue()->and($board['can_edit'])->toBeTrue()->and($board['shared'])->toBeTrue();
    foreach ($board['columns'] as $column) {
        expect($column['key'])->toMatch('/^[a-z0-9]{6,16}$/');
    }
    expect(DB::table('audit_logs')->where('action', 'board.saved')->count())->toBe(1);

    $list = $this->actingAs($this->other)->getJson("{$this->api}/boards")->assertOk();
    expect($list->json('data.0.name'))->toBe('Postventa')->and($list->json('data.0.can_edit'))->toBeFalse()
        ->and($list->json('colors'))->toContain('gray');
});

it('no acepta columnas repetidas, vacías ni de más', function () {
    $post = fn (array $columns) => $this->actingAs($this->owner)->postJson("{$this->api}/boards", ['name' => 'X', 'columns' => $columns]);

    $post([['label' => 'Nuevo'], ['label' => ' nuevo ']])->assertUnprocessable()->assertJsonValidationErrors('columns.1.label');
    $post([])->assertUnprocessable()->assertJsonValidationErrors('columns');
    $post([['label' => '   ']])->assertUnprocessable()->assertJsonValidationErrors('columns.0.label');
    $post(array_fill(0, 21, ['label' => 'a']))->assertUnprocessable()->assertJsonValidationErrors('columns');
    $this->actingAs($this->owner)->postJson("{$this->api}/boards", ['name' => '  ', 'columns' => [['label' => 'Uno']]])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('agrega y mueve personas entre columnas, en el lugar donde se sueltan', function () {
    $board = boardOf($this);
    [$a, $b] = array_column($board['columns'], 'key');
    $cards = "{$this->api}/boards/{$board['id']}/cards";
    $place = fn ($contact, $column, $index = null) => $this->actingAs($this->owner)
        ->postJson($cards, ['contact_id' => $contact->publicId(), 'column' => $column] + ($index !== null ? ['index' => $index] : []))->assertCreated()->json('id');

    $anaCard = $place($this->ana, $a);
    $place($this->luis, $a);
    $place($this->eva, $a, 1);
    $show = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/boards/{$board['id']}")->assertOk();
    // Lo último arriba; Eva quedó en el segundo lugar, donde se soltó.
    expect(array_column(array_column($show()->json('columns.0.cards'), 'contact'), 'name'))->toBe(['Luis', 'Eva', 'Ana Gómez'])
        ->and($show()->json('columns.0.count'))->toBe(3)->and($show()->json('total'))->toBe(3);

    // Volver a poner a una persona que ya estaba la mueve: nunca dos veces en el mismo tablero.
    $place($this->ana, $b);
    expect(ContactBoardCard::query()->withoutGlobalScopes()->count())->toBe(3);
    $this->actingAs($this->owner)->putJson("{$cards}/{$anaCard}", ['column' => $a, 'index' => 0])->assertOk();
    expect(array_column(array_column($show()->json('columns.0.cards'), 'contact'), 'name'))->toBe(['Ana Gómez', 'Luis', 'Eva']);

    // La tarjeta dice el chat que puede abrir quien mira.
    $first = $show()->json('columns.0.cards.0');
    expect($first['chat']['id'])->toBe($this->chat->publicId())->and($first['chat']['channel'])->toBe('whatsapp')
        ->and($first['chat']['awaiting'])->toBeTrue()->and($first['moved_by'])->toBe($this->owner->name);

    $this->actingAs($this->owner)->putJson("{$cards}/{$anaCard}", ['column' => 'noexiste'])->assertUnprocessable()->assertJsonValidationErrors('column');
    $this->actingAs($this->owner)->deleteJson("{$cards}/{$anaCard}")->assertOk();
    expect($show()->json('total'))->toBe(2);
});

it('renumera la columna cuando no queda lugar entre dos tarjetas', function () {
    $board = boardOf($this);
    $key = $board['columns'][0]['key'];
    $model = ($this->in)(fn () => ContactBoard::query()->first());
    ($this->in)(function () use ($model, $key) {
        foreach ([[$this->ana, 1], [$this->luis, 2]] as [$c, $pos]) {
            ContactBoardCard::query()->create(['board_id' => $model->id, 'contact_id' => $c->id, 'column_key' => $key, 'position' => $pos]);
        }
    });
    $this->actingAs($this->owner)->postJson("{$this->api}/boards/{$board['id']}/cards", ['contact_id' => $this->eva->publicId(), 'column' => $key, 'index' => 1])->assertCreated();

    $names = array_column(array_column($this->actingAs($this->owner)->getJson("{$this->api}/boards/{$board['id']}")->json('columns.0.cards'), 'contact'), 'name');
    expect($names)->toBe(['Ana Gómez', 'Eva', 'Luis']);
});

it('renombra y reordena columnas sin mover a nadie y pide a dónde pasan las personas de una columna que se quita', function () {
    $board = boardOf($this);
    [$a, $b, $c] = array_column($board['columns'], 'key');
    $this->actingAs($this->owner)->postJson("{$this->api}/boards/{$board['id']}/cards", ['contact_id' => $this->ana->publicId(), 'column' => $c])->assertCreated();
    $put = fn (array $body) => $this->actingAs($this->owner)->putJson("{$this->api}/boards/{$board['id']}", $body + ['name' => 'Postventa']);

    $renamed = $put(['columns' => [['key' => $c, 'label' => 'Pagó', 'color' => 'green'], ['key' => $a, 'label' => 'Por llamar'], ['key' => $b, 'label' => 'Catálogo'], ['label' => 'Despachado']]])
        ->assertOk()->json();
    expect(array_column($renamed['columns'], 'label'))->toBe(['Pagó', 'Por llamar', 'Catálogo', 'Despachado'])
        ->and($renamed['columns'][0]['key'])->toBe($c)->and($renamed['columns'][0]['count'])->toBe(1);
    $despachado = $renamed['columns'][3]['key'];

    // Quitar «Pagó» con Ana adentro: hay que decir a dónde pasa.
    $without = ['columns' => [['key' => $a, 'label' => 'Por llamar'], ['key' => $b, 'label' => 'Catálogo'], ['key' => $despachado, 'label' => 'Despachado']]];
    $put($without)->assertUnprocessable()->assertJsonValidationErrors('move_to');
    $put($without + ['move_to' => [$c => 'otra']])->assertUnprocessable()->assertJsonValidationErrors('move_to');
    $moved = $put($without + ['move_to' => [$c => $despachado]])->assertOk()->json();
    expect($moved['columns'][2]['count'])->toBe(1)->and(count($moved['columns']))->toBe(3);
    // Una clave inventada en el cuerpo no se respeta: la columna recibe una nueva.
    $odd = $put(['columns' => [['key' => 'inventada1', 'label' => 'Uno'], ['key' => $despachado, 'label' => 'Despachado']], 'move_to' => [$a => $despachado, $b => $despachado]])->assertOk()->json();
    expect($odd['columns'][0]['key'])->not->toBe('inventada1');
});

it('un tablero propio solo lo ve quien lo creó y solo lo cambia quien lo creó o quien administra la bandeja', function () {
    $private = boardOf($this, $this->agent, ['name' => 'Mis pendientes', 'shared' => false]);
    $shared = boardOf($this, $this->owner);

    $this->actingAs($this->other)->getJson("{$this->api}/boards/{$private['id']}")->assertNotFound();
    expect(array_column($this->actingAs($this->other)->getJson("{$this->api}/boards")->json('data'), 'name'))->toBe(['Postventa']);
    expect(array_column($this->actingAs($this->agent)->getJson("{$this->api}/boards")->json('data'), 'name'))->toBe(['Mis pendientes', 'Postventa']);

    // El asesor mueve personas en el tablero compartido, pero no le cambia las columnas ni lo borra.
    $body = ['name' => 'Otro', 'columns' => [['label' => 'Uno']]];
    $this->actingAs($this->agent)->putJson("{$this->api}/boards/{$shared['id']}", $body)->assertForbidden();
    $this->actingAs($this->agent)->deleteJson("{$this->api}/boards/{$shared['id']}")->assertForbidden();
    $this->actingAs($this->agent)->postJson("{$this->api}/boards/{$shared['id']}/cards", ['contact_id' => $this->ana->publicId(), 'column' => $shared['columns'][0]['key']])->assertCreated();
    // El suyo sí, y quien administra la bandeja también.
    $this->actingAs($this->agent)->putJson("{$this->api}/boards/{$private['id']}", $body + ['shared' => false])->assertOk();
    $this->actingAs($this->owner)->putJson("{$this->api}/boards/{$shared['id']}", ['name' => 'Postventa 2', 'columns' => $shared['columns']])->assertOk()
        ->assertJsonPath('columns.0.count', 1);

    $this->actingAs($this->owner)->deleteJson("{$this->api}/boards/{$shared['id']}")->assertOk();
    expect(ContactBoardCard::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'board.deleted')->count())->toBe(1);
});

it('un asesor solo ve y mueve a las personas de sus chats', function () {
    $board = boardOf($this);
    $key = $board['columns'][0]['key'];
    $cards = "{$this->api}/boards/{$board['id']}/cards";
    $this->actingAs($this->owner)->postJson($cards, ['contact_id' => $this->ana->publicId(), 'column' => $key])->assertCreated();
    $luis = $this->actingAs($this->owner)->postJson($cards, ['contact_id' => $this->luis->publicId(), 'column' => $key])->assertCreated()->json('id');

    $mine = $this->actingAs($this->agent)->getJson("{$this->api}/boards/{$board['id']}")->assertOk();
    expect(array_column(array_column($mine->json('columns.0.cards'), 'contact'), 'name'))->toBe(['Ana Gómez'])
        ->and($mine->json('columns.0.count'))->toBe(1);
    expect($this->actingAs($this->agent)->getJson("{$this->api}/boards")->json('data.0.total'))->toBe(1);

    $this->actingAs($this->agent)->putJson("{$cards}/{$luis}", ['column' => $board['columns'][1]['key']])->assertNotFound();
    $this->actingAs($this->agent)->deleteJson("{$cards}/{$luis}")->assertNotFound();
    $this->actingAs($this->agent)->postJson($cards, ['contact_id' => $this->eva->publicId(), 'column' => $key])->assertNotFound();
    $this->actingAs($this->other)->getJson("{$this->api}/boards/{$board['id']}")->assertOk()->assertJsonPath('total', 0);
});

it('quien solo ve algunas tarjetas la suelta donde la vio, aunque haya otras en medio (0.81.0)', function () {
    $board = boardOf($this);
    $key = $board['columns'][0]['key'];
    $cards = "{$this->api}/boards/{$board['id']}/cards";
    $new = ($this->in)(fn () => array_map(fn (string $n) => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => $n, 'country' => 'CO', 'first_source' => ['by' => $this->agent->publicId()]]), ['Rosa', 'Iván']));
    // En la columna: Luis, Eva, Ana y Rosa; el asesor solo ve a Ana, Rosa e Iván.
    $order = [$this->luis, $this->eva, $this->ana, $new[0]];
    foreach ($order as $i => $contact) {
        $this->actingAs($this->owner)->postJson($cards, ['contact_id' => $contact->publicId(), 'column' => $key, 'index' => $i])->assertCreated();
    }
    $names = fn ($who) => array_column(array_column($this->actingAs($who)->getJson("{$this->api}/boards/{$board['id']}")->json('columns.0.cards'), 'contact'), 'name');
    expect($names($this->agent))->toBe(['Ana Gómez', 'Rosa']);

    // La suelta entre Ana y Rosa (lugar 1 de lo que ve), no entre Luis y Eva.
    $ivan = $this->actingAs($this->agent)->postJson($cards, ['contact_id' => $new[1]->publicId(), 'column' => $key, 'index' => 1])->assertCreated()->json('id');
    expect($names($this->agent))->toBe(['Ana Gómez', 'Iván', 'Rosa'])
        ->and($names($this->owner))->toBe(['Luis', 'Eva', 'Ana Gómez', 'Iván', 'Rosa']);
    // Al final y arriba, también entre las que ve.
    $this->actingAs($this->agent)->putJson("{$cards}/{$ivan}", ['column' => $key, 'index' => 2])->assertOk();
    expect($names($this->agent))->toBe(['Ana Gómez', 'Rosa', 'Iván']);
    $this->actingAs($this->agent)->putJson("{$cards}/{$ivan}", ['column' => $key, 'index' => 0])->assertOk();
    expect($names($this->agent))->toBe(['Iván', 'Ana Gómez', 'Rosa'])
        ->and($names($this->owner))->toBe(['Luis', 'Eva', 'Iván', 'Ana Gómez', 'Rosa']);
});

it('desde el chat se ve en qué columna está la persona y se cambia con el desplegable', function () {
    $board = boardOf($this);
    [$a, $b] = array_column($board['columns'], 'key');
    $url = "{$this->api}/inbox/conversations/{$this->chat->publicId()}/boards";

    $list = $this->actingAs($this->agent)->getJson($url)->assertOk();
    expect($list->json('data.0.card'))->toBeNull()->and(array_column($list->json('data.0.columns'), 'label'))->toBe(['Por llamar', 'Enviado catálogo', 'Esperando pago']);

    $this->actingAs($this->agent)->postJson("{$url}/{$board['id']}", ['column' => $a])->assertOk()->assertJsonPath('data.0.card.column', $a);
    $this->actingAs($this->agent)->postJson("{$url}/{$board['id']}", ['column' => $b])->assertOk()->assertJsonPath('data.0.card.column', $b);
    // Elegir la misma columna no deja otra línea en la historia.
    $this->actingAs($this->agent)->postJson("{$url}/{$board['id']}", ['column' => $b])->assertOk();
    $this->actingAs($this->agent)->postJson("{$url}/{$board['id']}", ['column' => 'noexiste'])->assertUnprocessable();

    $events = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'board')->orderBy('id')->get());
    expect($events)->toHaveCount(2)->and($events[1]->data)->toBe(['board' => 'Postventa', 'column' => 'Enviado catálogo'])
        ->and($events[1]->actor)->toBe($this->agent->id);
    $timeline = collect($this->actingAs($this->agent)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}")->assertOk()->json('events'))
        ->where('kind', 'board')->values();
    expect($timeline->last()['data'])->toBe(['board' => 'Postventa', 'column' => 'Enviado catálogo'])->and($timeline->last()['actor']['name'])->toBe($this->agent->name);

    $this->actingAs($this->agent)->postJson("{$url}/{$board['id']}", ['column' => null])->assertOk()->assertJsonPath('data.0.card', null);
    expect(($this->in)(fn () => ConversationEvent::query()->where('kind', 'board')->orderByDesc('id')->value('data')))->toBe(['board' => 'Postventa', 'removed' => true]);
    // Un chat que no es suyo: 404.
    $this->actingAs($this->other)->getJson($url)->assertNotFound();
    $this->actingAs($this->other)->postJson("{$url}/{$board['id']}", ['column' => $a])->assertNotFound();
});

it('borrar, exportar y fusionar a la persona incluye sus tarjetas', function () {
    $board = boardOf($this);
    $second = boardOf($this, null, ['name' => 'Cobranza']);
    $cards = fn ($b) => "{$this->api}/boards/{$b['id']}/cards";
    $this->actingAs($this->owner)->postJson($cards($board), ['contact_id' => $this->ana->publicId(), 'column' => $board['columns'][2]['key']])->assertCreated();
    $this->actingAs($this->owner)->postJson($cards($board), ['contact_id' => $this->luis->publicId(), 'column' => $board['columns'][0]['key']])->assertCreated();
    $this->actingAs($this->owner)->postJson($cards($second), ['contact_id' => $this->luis->publicId(), 'column' => $second['columns'][1]['key']])->assertCreated();

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->ana));
    expect($export['boards'] ?? null)->toHaveCount(1)->and($export['boards'][0]['board'])->toBe('Postventa')->and($export['boards'][0]['column'])->toBe('Esperando pago');

    // Luis se fusiona en Ana: en «Postventa» queda la tarjeta de Ana; en «Cobranza» la de Luis pasa a Ana.
    ($this->in)(fn () => app(MergeContacts::class)->handle($this->ana, $this->luis, 'manual'));
    $rows = ContactBoardCard::query()->withoutGlobalScopes()->orderBy('created_at')->get();
    expect($rows)->toHaveCount(2)->and($rows->pluck('contact_id')->unique()->all())->toBe([$this->ana->id]);

    $counts = ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->ana->fresh()));
    expect(ContactBoardCard::query()->withoutGlobalScopes()->count())->toBe(0)->and($counts['board_cards'] ?? null)->toBe(2)
        ->and(ContactBoard::query()->withoutGlobalScopes()->count())->toBe(2);
});

it('quien no atiende la bandeja no usa los tableros', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("{$this->api}/boards")->assertForbidden();
    $this->actingAs($viewer)->postJson("{$this->api}/boards", ['name' => 'X', 'columns' => [['label' => 'Uno']]])->assertForbidden();
});
