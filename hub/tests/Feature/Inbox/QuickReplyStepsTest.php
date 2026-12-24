<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Jobs\SendChatRating;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\Notice;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Y además» (0.88.0, docs/diseno/equipo-en-orden.md §2.3): lo que una respuesta rápida hace con el chat. Con texto, corre después de que el
 * mensaje sale y en la misma petición; sin texto, de una vez. Un paso que ya no se puede no impide los demás y se dice por qué.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')); // martes
    Storage::fake(InboxMedia::DISK);
    URL::forceScheme('https');
    $this->owner->forceFill(['name' => 'Marta'])->save();
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->laura->forceFill(['name' => 'Laura'])->save();
    $this->mateo->forceFill(['name' => 'Mateo'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    $this->team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Logística', 'member_ids' => [$this->mateo->id], 'method' => 'round_robin']));
    $this->funnel = ($this->in)(fn () => Pipelines::default($this->ws->id));
    $this->sent = 0;
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $this->sent++;

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
    }]);
    $this->chat = qrsChat($this, $this->laura);
});

function qrsChat($test, ?User $owner = null, array $with = [], ?Contact $contact = null): Conversation
{
    return ($test->in)(fn () => Conversation::query()->create($with + ['workspace_id' => $test->ws->id, 'contact_id' => ($contact ?? $test->contact)->id, 'channel_account_id' => $test->wa->id,
        'status' => 'open', 'ai_mode' => 'off', 'assignee_id' => $owner?->id, 'awaiting_since' => now()->subMinutes(20), 'last_inbound_at' => now()->subMinutes(20),
        'last_message_at' => now()->subMinutes(20), 'window_expires_at' => now()->addHours(20), 'opened_at' => now()->subHours(2), 'unread_count' => 1]));
}

function qrsReply($test, ?array $steps, string $body = 'Tu pedido sale mañana, {{ contacto.nombre }}.', array $with = [])
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/quick-replies", $with + ['shortcut' => 'demora', 'title' => 'Demora', 'body' => $body, 'steps' => $steps]);
}

function qrsSend($test, User $as, Conversation $chat, ?string $reply, array $with = [])
{
    return $test->actingAs($as)->postJson("{$test->api}/conversations/{$chat->publicId()}/messages", $with + ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => 'Tu pedido sale mañana, Ana.', 'quick_reply_id' => $reply]);
}

function qrsLead($test, Contact $contact, string $stage = 'new'): Lead
{
    return ($test->in)(fn () => Lead::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'pipeline_id' => $test->funnel->id, 'stage' => $stage, 'stage_changed_at' => now(), 'origin' => 'manual', 'score' => 10]));
}

function qrsStory($test, Conversation $c): array
{
    return ($test->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->orderBy('id')->pluck('kind')->all());
}

it('guarda lo que hace después de enviar y lo dice en palabras', function () {
    $steps = [
        ['type' => 'close'], ['type' => 'assign', 'team' => $this->team->publicId()], ['type' => 'stage', 'pipeline' => $this->funnel->publicId(), 'stage' => 'proposal'],
        ['type' => 'labels', 'add' => ['Demorado', ' VIP ', 'Demorado'], 'remove' => ['Nuevo']],
    ];
    $made = qrsReply($this, $steps)->assertCreated();
    // En el orden en que corren: primero lo que se anota, al final lo que lo saca de la lista.
    expect($made->json('steps'))->toBe([
        ['type' => 'labels', 'add' => ['Demorado', 'VIP'], 'remove' => ['Nuevo']],
        ['type' => 'stage', 'pipeline' => $this->funnel->publicId(), 'stage' => 'proposal'],
        ['type' => 'assign', 'team' => $this->team->publicId()],
        ['type' => 'close'],
    ])->and(array_column($made->json('does'), 'text'))->toBe(['etiquetas Demorado y VIP, quita Nuevo', 'etapa Propuesta', 'pasa a Logística', 'se cierra'])
        ->and(array_filter(array_column($made->json('does'), 'problem')))->toBe([]);

    // Solo la acción, sin texto; y las otras formas de decirlo.
    $only = qrsReply($this, [['type' => 'assign', 'user' => $this->laura->publicId()], ['type' => 'snooze', 'preset' => 'tomorrow_9']], '', ['shortcut' => 'manana'])->assertCreated();
    expect(array_column($only->json('does'), 'text'))->toBe(['pasa a Laura', 'se pospone hasta mañana'])->and($only->json('body'))->toBe('');
    // Una vacía de verdad no se guarda, y quitar todos los pasos la deja sin nada que hacer.
    qrsReply($this, [], '', ['shortcut' => 'nada'])->assertUnprocessable()->assertJsonValidationErrors('body');
    $this->putJson("{$this->api}/quick-replies/{$only->json('id')}", ['shortcut' => 'manana', 'title' => 'Mañana', 'body' => '', 'steps' => []])->assertUnprocessable();
    // Una pestaña de antes, que no sabe de los pasos, no los borra.
    $this->putJson("{$this->api}/quick-replies/{$only->json('id')}", ['shortcut' => 'manana', 'title' => 'Otro título', 'body' => ''])->assertOk()->assertJsonCount(2, 'steps');
    // Con pasos, el archivo se puede quitar aunque no haya texto.
    $this->post("{$this->api}/quick-replies/{$only->json('id')}/file", ['file' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF\n")])->assertOk();
    $this->deleteJson("{$this->api}/quick-replies/{$only->json('id')}/file")->assertOk()->assertJsonPath('attachment', null);
});

it('no guarda pasos que no se pueden y dice cuál', function (Closure $steps, string $message) {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    qrsReply($this, $steps($this, $viewer))->assertUnprocessable()->assertJsonPath('errors.steps.0', $message);
})->with([
    'posponer y cerrar a la vez' => [fn ($t) => [['type' => 'snooze', 'preset' => 'in_1h'], ['type' => 'close']], 'Elige una de las dos: posponer el chat o cerrarlo.'],
    'alguien que no atiende' => [fn ($t, $viewer) => [['type' => 'assign', 'user' => $viewer->publicId()]], 'Esa persona no atiende la bandeja: elige a otra.'],
    'un equipo que no existe' => [fn ($t) => [['type' => 'assign', 'team' => 'itm_01HZZZZZZZZZZZZZZZZZZZZZZZ']], 'Ese equipo ya no existe: elige otro.'],
    'una etapa ganada' => [fn ($t) => [['type' => 'stage', 'pipeline' => $t->funnel->publicId(), 'stage' => 'won']], 'Elige una etapa abierta: las de ganado y perdido se marcan en el chat, porque piden el valor o el motivo.'],
    'una etapa que no existe' => [fn ($t) => [['type' => 'stage', 'pipeline' => $t->funnel->publicId(), 'stage' => 'nada']], 'Esa etapa ya no existe: elige otra.'],
    'algo desconocido' => [fn ($t) => [['type' => 'borrar']], 'Hay algo en «Y además» que no reconocemos. Quítalo y vuelve a ponerlo.'],
]);

it('lo dice cuando algo de la respuesta ya no existe', function () {
    qrsReply($this, [['type' => 'assign', 'user' => $this->laura->publicId()], ['type' => 'stage', 'pipeline' => $this->funnel->publicId(), 'stage' => 'proposal']])->assertCreated();
    qrsReply($this, [['type' => 'assign', 'team' => $this->team->publicId()]], 'Hola', ['shortcut' => 'dos'])->assertCreated();
    $problems = fn () => collect($this->actingAs($this->mateo)->getJson("{$this->api}/quick-replies")->assertOk()->json('data'))->pluck('does.*.problem')->flatten()->filter()->values()->all();
    expect($problems())->toBe([]);

    $this->ws->users()->detach($this->laura->id);
    ($this->in)(fn () => $this->team->delete());
    ($this->in)(fn () => $this->funnel->forceFill(['stages' => array_values(array_filter($this->funnel->stages, fn ($s) => $s['key'] !== 'proposal'))])->save());
    expect($problems())->toBe(['La etapa Propuesta ya no existe', 'Laura ya no está en el equipo', 'El equipo Logística ya no existe']);
});

it('con texto, los pasos corren después de que el mensaje sale y se ve qué se hizo', function () {
    $lead = qrsLead($this, $this->contact);
    $id = qrsReply($this, [['type' => 'labels', 'add' => ['Demorado'], 'remove' => []], ['type' => 'stage', 'pipeline' => $this->funnel->publicId(), 'stage' => 'proposal'], ['type' => 'assign', 'team' => $this->team->publicId()]])->json('id');
    // Lo que llega al editor dice qué va a pasar.
    $this->actingAs($this->laura)->postJson("{$this->api}/conversations/{$this->chat->publicId()}/quick-replies/{$id}/use")->assertOk()
        ->assertJsonPath('data.text', 'Tu pedido sale mañana, Ana.')->assertJsonPath('data.does.2.text', 'pasa a Logística');

    // Laura no ve todos los chats, y aun así puede pasarlo: así la hizo quien administra.
    $res = qrsSend($this, $this->laura, $this->chat, $id)->assertCreated();
    expect($res->json('steps'))->toMatchArray(['done' => ['etiqueta Demorado', 'etapa Propuesta', 'pasa a Logística'], 'missing' => [], 'gone' => true])->and($res->json('steps.undo'))->toBeString();
    $chat = ($this->in)(fn () => $this->chat->refresh());
    expect($chat->labels)->toBe(['Demorado'])->and($chat->team_id)->toBe($this->team->id)->and($chat->assignee_id)->toBeNull()
        ->and(($this->in)(fn () => $lead->refresh()->stage))->toBe('proposal')->and($this->sent)->toBe(1)
        ->and(qrsStory($this, $this->chat))->toBe(['message', 'first_response', 'label', 'team', 'unassigned'])
        // El equipo se entera como siempre.
        ->and(($this->in)(fn () => Notice::query()->where('user_id', $this->mateo->id)->pluck('kind')->all()))->toBe(['conversation.team_queue']);

    // «Deshacer» devuelve lo que hicieron los pasos; el mensaje ya salió.
    $this->postJson("{$this->api}/bulk/undo", ['token' => $res->json('steps.undo')])->assertOk()->assertJson(['undone' => 1, 'kept' => 0]);
    $chat = ($this->in)(fn () => $this->chat->refresh());
    expect($chat->labels)->toBe([])->and($chat->team_id)->toBeNull()->and($chat->assignee_id)->toBe($this->laura->id)->and($chat->awaiting_since)->toBeNull()
        ->and(($this->in)(fn () => $lead->refresh()->stage))->toBe('new');
});

it('si el mensaje no sale, no se hace nada más', function () {
    $id = qrsReply($this, [['type' => 'labels', 'add' => ['Demorado'], 'remove' => []], ['type' => 'close']])->json('id');
    $late = ($this->in)(fn () => tap($this->chat)->forceFill(['window_expires_at' => now()->subHour(), 'last_inbound_at' => now()->subHours(25)])->save());
    $res = qrsSend($this, $this->laura, $this->chat, $id);
    expect($res->status())->toBe(422)->and($res->json('steps'))->toBeNull()->and($this->sent)->toBe(0);
    $chat = ($this->in)(fn () => $this->chat->refresh());
    expect($chat->status)->toBe('open')->and($chat->labels)->toBeNull()->and($late)->not->toBeNull();
});

it('el mismo envío repetido no repite los pasos, y sin la respuesta no corre ninguno', function () {
    $id = qrsReply($this, [['type' => 'assign', 'user' => $this->mateo->publicId()]])->json('id');
    $key = (string) Str::uuid();
    $first = qrsSend($this, $this->owner, $this->chat, $id, ['client_id' => $key])->assertCreated()->json('steps');
    ($this->in)(fn () => $this->chat->refresh()->forceFill(['assignee_id' => $this->laura->id])->save()); // alguien lo cambió después
    $again = qrsSend($this, $this->owner, $this->chat, $id, ['client_id' => $key])->assertOk()->json('steps');
    expect($again)->toBe($first)->and($first['gone'])->toBeFalse()->and(($this->in)(fn () => $this->chat->refresh()->assignee_id))->toBe($this->laura->id)->and($this->sent)->toBe(1);
    // La ✕ del editor: el mensaje va sin ella.
    expect(qrsSend($this, $this->owner, $this->chat, null)->assertCreated()->json('steps'))->toBeNull();
});

it('un paso que ya no se puede no impide los demás y dice por qué', function () {
    $id = qrsReply($this, [['type' => 'labels', 'add' => ['Demorado'], 'remove' => []], ['type' => 'stage', 'pipeline' => $this->funnel->publicId(), 'stage' => 'proposal'],
        ['type' => 'assign', 'user' => $this->mateo->publicId()], ['type' => 'snooze', 'preset' => 'tomorrow_9']])->json('id');
    $this->ws->users()->detach($this->mateo->id);
    $res = qrsSend($this, $this->laura, $this->chat, $id)->assertCreated();
    expect($res->json('steps.done'))->toBe(['etiqueta Demorado', 'se pospone hasta mañana'])
        ->and($res->json('steps.missing'))->toBe(['Ana no está en el embudo Ventas', 'Mateo ya no está en el equipo']);
    $chat = ($this->in)(fn () => $this->chat->refresh());
    expect($chat->status)->toBe('pending')->and($chat->assignee_id)->toBe($this->laura->id)
        ->and(($this->in)(fn () => InboxReminder::query()->sole()->user_id))->toBe($this->laura->id);
});

it('sin texto corre de una vez en el chat, una sola vez, y se deshace', function () {
    $lead = qrsLead($this, $this->contact);
    $id = qrsReply($this, [['type' => 'labels', 'add' => ['Cotizado'], 'remove' => []], ['type' => 'stage', 'pipeline' => $this->funnel->publicId(), 'stage' => 'proposal'], ['type' => 'snooze', 'preset' => 'tomorrow_9']], '')->json('id');
    $run = fn (string $key) => $this->actingAs($this->laura)->postJson("{$this->api}/conversations/{$this->chat->publicId()}/quick-replies/{$id}/run", ['client_id' => $key]);
    $key = (string) Str::uuid();
    $res = $run($key)->assertOk()->assertJsonPath('steps.done', ['etiqueta Cotizado', 'etapa Propuesta', 'se pospone hasta mañana'])->assertJsonPath('steps.missing', [])->assertJsonPath('steps.gone', false);
    expect($run($key)->json())->toBe($res->json()) // dos toques
        ->and($this->sent)->toBe(0)->and(($this->in)(fn () => $this->chat->refresh()->status))->toBe('pending')->and(($this->in)(fn () => $lead->refresh()->stage))->toBe('proposal')
        ->and(qrsStory($this, $this->chat))->toBe(['label', 'status']);
    $this->postJson("{$this->api}/bulk/undo", ['token' => $res->json('steps.undo')])->assertOk()->assertJson(['undone' => 1, 'kept' => 0]);
    $chat = ($this->in)(fn () => $this->chat->refresh());
    expect($chat->status)->toBe('open')->and($chat->labels)->toBe([])->and($chat->unread_count)->toBe(1)->and(($this->in)(fn () => $lead->refresh()->stage))->toBe('new');
    // Si alguien le puso un mensaje mientras tanto, no se envía sin mirarlo.
    ($this->in)(fn () => QuickReply::query()->update(['body' => 'Hola']));
    $run((string) Str::uuid())->assertUnprocessable()->assertJsonPath('message', 'Esa respuesta ahora lleva un mensaje: vuelve a elegirla.');
});

it('sin texto, en varios chats a la vez, con un solo aviso y «Deshacer»', function () {
    Queue::fake([SendChatRating::class]);
    $beto = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Beto', 'country' => 'CO']));
    $lead = qrsLead($this, $this->contact);
    $caro = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Caro', 'country' => 'CO']));
    $other = qrsChat($this, null, ['labels' => ['VIP']], $beto);
    $closed = qrsChat($this, null, ['status' => 'closed'], $caro);
    $id = qrsReply($this, [['type' => 'labels', 'add' => ['Cotizado'], 'remove' => []], ['type' => 'stage', 'pipeline' => $this->funnel->publicId(), 'stage' => 'proposal'], ['type' => 'assign', 'user' => $this->mateo->publicId()]], '')->json('id');
    $rows = fn () => array_map(fn (Conversation $c) => array_diff_key((array) DB::table('conversations')->where('id', $c->id)->first(), ['updated_at' => 0]), [$this->chat, $other, $closed]);
    $before = $rows();
    $res = $this->postJson("{$this->api}/bulk", ['action' => 'quick_reply', 'quick_reply_id' => $id, 'conversations' => [$this->chat->publicId(), $other->publicId(), $closed->publicId()]])->assertOk();
    $res->assertJsonPath('done', 2)->assertJsonPath('skipped', [['reason' => 'closed', 'count' => 1]])
        ->assertJsonPath('missing', [['text' => 'No está en el embudo Ventas', 'count' => 1]]);
    expect(($this->in)(fn () => $lead->refresh()->stage))->toBe('proposal')
        ->and(($this->in)(fn () => Notice::query()->where('user_id', $this->mateo->id)->pluck('title')->all()))->toBe(['Te asignaron 2 chats']);
    $this->postJson("{$this->api}/bulk/undo", ['token' => $res->json('undo')])->assertOk()->assertJson(['undone' => 2, 'kept' => 0]);
    $after = $rows();
    $after[0]['labels'] = $before[0]['labels']; // de «sin etiquetas» a una lista vacía
    expect($after)->toBe($before)->and(($this->in)(fn () => $lead->refresh()->stage))->toBe('new');
});

it('cerrar uno con una respuesta pregunta cómo te atendimos, igual que cerrarlo a mano; varios, no', function () {
    Queue::fake([SendChatRating::class]);
    ($this->in)(function () {
        $settings = (array) $this->ws->settings;
        data_set($settings, 'inbox.service', ['rating' => ['enabled' => true]]);
        $this->ws->forceFill(['settings' => $settings])->save();
    });
    $id = qrsReply($this, [['type' => 'close']])->json('id');
    qrsSend($this, $this->laura, $this->chat, $id)->assertCreated()->assertJsonPath('steps.done', ['se cierra'])->assertJsonPath('steps.gone', false);
    expect(($this->in)(fn () => $this->chat->refresh()->status))->toBe('closed');
    Queue::assertPushed(SendChatRating::class, 1);

    $only = qrsReply($this, [['type' => 'close']], '', ['shortcut' => 'cerrar'])->json('id');
    $chats = array_map(function (string $name): Conversation {
        $c = qrsChat($this, $this->laura, [], ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => $name, 'country' => 'CO'])));
        ($this->in)(fn () => ConversationEvent::record($this->ws->id, $c->id, 'message', $this->laura->id));

        return $c;
    }, ['Beto', 'Caro']);
    $this->postJson("{$this->api}/bulk", ['action' => 'quick_reply', 'quick_reply_id' => $only, 'conversations' => array_map(fn ($c) => $c->publicId(), $chats)])->assertOk()->assertJsonPath('done', 2);
    Queue::assertPushed(SendChatRating::class, 1);
});

it('una respuesta con texto no se usa como acción, ni una borrada', function () {
    $id = qrsReply($this, [['type' => 'close']])->json('id');
    $this->postJson("{$this->api}/bulk", ['action' => 'quick_reply', 'quick_reply_id' => $id, 'conversations' => [$this->chat->publicId()]])->assertUnprocessable()
        ->assertJsonPath('message', 'Esa respuesta lleva un mensaje: elige a quién enviárselo.');
    ($this->in)(fn () => QuickReply::query()->delete());
    $this->postJson("{$this->api}/bulk", ['action' => 'quick_reply', 'quick_reply_id' => $id, 'conversations' => [$this->chat->publicId()]])->assertUnprocessable()
        ->assertJsonPath('message', 'Esa respuesta rápida ya no existe. Actualiza la página y elige otra.');
    expect(($this->in)(fn () => $this->chat->refresh()->status))->toBe('open');
});

it('programado para más tarde, los pasos corren cuando sale', function () {
    $id = qrsReply($this, [['type' => 'labels', 'add' => ['Demorado'], 'remove' => []], ['type' => 'close']])->json('id');
    $this->actingAs($this->laura)->postJson("{$this->api}/conversations/{$this->chat->publicId()}/scheduled", ['type' => 'text', 'text' => 'Mañana te cuento', 'preset' => 'in_1h', 'quick_reply_id' => $id])->assertCreated();
    expect($this->getJson("{$this->api}/conversations/{$this->chat->publicId()}/later")->json('data.scheduled.0.does'))->toBe(['etiqueta Demorado', 'se cierra'])
        ->and(($this->in)(fn () => $this->chat->refresh()->status))->toBe('open');
    $this->travel(61)->minutes();
    $this->artisan('igr:inbox:later')->assertSuccessful();
    $chat = ($this->in)(fn () => $this->chat->refresh());
    expect($this->sent)->toBe(1)->and($chat->status)->toBe('closed')->and($chat->labels)->toBe(['Demorado']);
});

function qrsAsks($test, array $body): void
{
    $test->actingAs($test->owner)->putJson("{$test->api}/outcomes", $body)->assertOk();
}

it('cierra diciendo cómo terminó, y lo dice si ese resultado ya no está en la lista', function () {
    $made = qrsReply($this, [['type' => 'close', 'outcome' => 'sold']])->assertCreated();
    expect($made->json('steps'))->toBe([['type' => 'close', 'outcome' => 'sold']])->and(array_column($made->json('does'), 'text'))->toBe(['se cierra como Vendido']);
    qrsReply($this, [['type' => 'close', 'outcome' => 'regalado']], 'Hola', ['shortcut' => 'dos'])->assertUnprocessable()->assertJsonPath('errors.steps.0', 'Ese resultado ya no está en tu lista: elige otro.');
    qrsSend($this, $this->laura, $this->chat, $made->json('id'))->assertCreated()->assertJsonPath('steps.done', ['se cierra como Vendido']);
    $chat = ($this->in)(fn () => $this->chat->refresh());
    expect($chat->status)->toBe('closed')->and($chat->outcome)->toBe('sold')->and($chat->outcome_by)->toBe($this->laura->id);

    // Lo archivan: la respuesta sigue diciendo cuál era, no se corre y el chat no se cierra a medias.
    qrsAsks($this, ['mode' => 'ask', 'outcomes' => [['key' => 'sold', 'archived' => true], ['key' => 'resolved']]]);
    $does = $this->getJson("{$this->api}/quick-replies")->assertOk()->json('data.0.does.0');
    expect($does)->toMatchArray(['text' => 'se cierra como Vendido', 'problem' => 'El resultado Vendido ya no está en la lista']);
    ($this->in)(fn () => $this->chat->refresh()->forceFill(['status' => 'open', 'outcome' => null, 'outcome_at' => null, 'outcome_by' => null])->save());
    qrsSend($this, $this->laura, $this->chat, $made->json('id'))->assertCreated()->assertJsonPath('steps.done', [])->assertJsonPath('steps.missing', ['El resultado Vendido ya no está en la lista']);
    expect(($this->in)(fn () => $this->chat->refresh()->only(['status', 'outcome'])))->toBe(['status' => 'open', 'outcome' => null]);
});

it('si el negocio pide decirlo, no se guarda una que cierra sin resultado y la de antes avisa que le falta', function () {
    $old = qrsReply($this, [['type' => 'close']])->assertCreated();
    expect($old->json('does.0.problem'))->toBeNull();
    qrsAsks($this, ['mode' => 'required']);
    qrsReply($this, [['type' => 'close']], 'Hola', ['shortcut' => 'dos'])->assertUnprocessable()->assertJsonPath('errors.steps.0', 'Elige cómo termina el chat: tu negocio lo pide al cerrar.');
    expect($this->getJson("{$this->api}/quick-replies")->json('data.0.does.0.problem'))->toBe('Falta decir cómo termina el chat al cerrarlo');
    // El mensaje sale igual; el chat sigue abierto hasta que alguien lo diga.
    qrsSend($this, $this->laura, $this->chat, $old->json('id'))->assertCreated()->assertJsonPath('steps.missing', ['Falta decir cómo termina el chat al cerrarlo']);
    expect($this->sent)->toBe(1)->and(($this->in)(fn () => $this->chat->refresh()->status))->toBe('open');
    // Con el resultado puesto ya sirve, también en varios a la vez.
    $only = qrsReply($this, [['type' => 'close', 'outcome' => 'no_reply']], '', ['shortcut' => 'cerrar'])->assertCreated()->json('id');
    $beto = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Beto', 'country' => 'CO']));
    $other = qrsChat($this, null, [], $beto);
    $this->postJson("{$this->api}/bulk", ['action' => 'quick_reply', 'quick_reply_id' => $only, 'conversations' => [$this->chat->publicId(), $other->publicId()]])->assertOk()->assertJsonPath('done', 2)->assertJsonPath('missing', []);
    expect(($this->in)(fn () => Conversation::query()->whereIn('id', [$this->chat->id, $other->id])->pluck('outcome')->all()))->toBe(['no_reply', 'no_reply']);
});
