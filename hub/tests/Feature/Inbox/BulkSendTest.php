<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Jobs\SendToNextChat;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\BulkSend;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Pii\BlindIndex;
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
 * Una respuesta rápida a varios chats (0.88.0, docs/diseno/equipo-en-orden.md §2.3): se ve antes a quién le llega y cómo le queda al
 * primero; sale a un mensaje por segundo por número, nunca dos veces, solo a quien está esperando y escribió en las últimas 24 horas; se
 * puede parar y dice a quién no le llegó y por qué. Si el proceso se cae, sigue donde iba o lo dice.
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
    $this->out = [];
    $this->fails = null;
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        if ($this->fails !== null) {
            return Http::response(['error' => ['message' => 'x', 'code' => $this->fails]], 400);
        }
        $this->out[] = $r['type'] === 'text' ? $r['text']['body'] : $r['type'];

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
    }]);
    $this->n = 0;
});

/** Un chat de otra persona que escribió hace 20 minutos y espera. */
function bksChat($test, ?string $name = null, array $with = [], ?ChannelAccount $account = null): Conversation
{
    $phone = '+5730012340'.str_pad((string) ++$test->n, 2, '0', STR_PAD_LEFT);

    return ($test->in)(function () use ($test, $name, $with, $account, $phone) {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'country' => 'CO', 'phone' => $phone, 'phone_bidx' => BlindIndex::phone($test->ws->id, $phone)]);

        return Conversation::query()->forceCreate($with + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => ($account ?? $test->wa)->id,
            'status' => 'open', 'ai_mode' => 'off', 'awaiting_since' => now()->subMinutes(20), 'last_inbound_at' => now()->subMinutes(20),
            'last_message_at' => now()->subMinutes(20), 'window_expires_at' => now()->addHours(23), 'opened_at' => now()->subHours(2), 'unread_count' => 1]);
    });
}

function bksReply($test, array $with = []): string
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/quick-replies", $with + ['shortcut' => 'demora', 'title' => 'Demora', 'body' => 'Hola {{ contacto.nombre }}: hoy salimos más tarde.'])->assertCreated()->json('id');
}

/** @param  list<Conversation>  $chats */
function bksBody(string $reply, array $chats, array $with = []): array
{
    return $with + ['quick_reply_id' => $reply, 'conversations' => array_map(fn ($c) => $c->publicId(), $chats)];
}

function bksPreview($test, User $as, string $reply, array $chats, array $with = [])
{
    return $test->actingAs($as)->postJson("{$test->api}/bulk-sends/preview", bksBody($reply, $chats, $with));
}

function bksSend($test, User $as, string $reply, array $chats, array $with = [])
{
    return $test->actingAs($as)->postJson("{$test->api}/bulk-sends", bksBody($reply, $chats, $with + ['key' => (string) Str::uuid()]));
}

/** El siguiente paso que quedó en la cola, como lo correría el proceso. */
function bksStep($test, int $n = 1): void
{
    for ($i = 0; $i < $n; $i++) {
        $job = $test->queue->shift();
        expect($job)->not->toBeNull();
        ($test->in)(fn () => app()->call([$job, 'handle']));
        $test->queue = $test->queue->merge(Queue::pushed(SendToNextChat::class)->slice($test->seen))->values();
        $test->seen = Queue::pushed(SendToNextChat::class)->count();
    }
}

function bksHold($test): void
{
    Queue::fake([SendToNextChat::class]);
    [$test->queue, $test->seen] = [collect(), 0];
}

function bksQueued($test): void
{
    $test->queue = Queue::pushed(SendToNextChat::class)->values();
    $test->seen = $test->queue->count();
}

function bksStory($test, Conversation $c): array
{
    return ($test->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->orderBy('id')->get()
        ->map(fn ($e) => [$e->kind, $e->actor, array_diff_key((array) $e->data, ['message' => 1, 'waiting' => 1])])->all());
}

function bksRow(Conversation $c): array
{
    return (array) DB::table('conversations')->where('id', $c->id)->first();
}

function bksNotices($test, User $user): array
{
    return ($test->in)(fn () => Notice::query()->where('user_id', $user->id)->orderBy('id')->get()->map(fn ($n) => [$n->kind, $n->title, $n->body])->all());
}

it('antes de enviar se ve a quién le llega, a quién no y por qué, y cómo le queda al primero', function () {
    $team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Logística', 'member_ids' => [$this->mateo->id], 'method' => 'round_robin']));
    $reply = bksReply($this, ['steps' => [['type' => 'labels', 'add' => ['Demorado'], 'remove' => []], ['type' => 'assign', 'team' => $team->publicId()]]]);
    $ana = bksChat($this, 'Ana');
    $noName = bksChat($this);
    $old = bksChat($this, 'Pedro', ['last_inbound_at' => now()->subHours(30), 'awaiting_since' => now()->subHours(30), 'window_expires_at' => now()->subHours(6)]);
    $old2 = bksChat($this, 'Rosa', ['last_inbound_at' => now()->subHours(50), 'awaiting_since' => now()->subHours(50), 'window_expires_at' => now()->subHours(26)]);
    $answered = bksChat($this, 'Luis', ['awaiting_since' => null, 'last_outbound_at' => now()->subMinutes(5)]);
    $closed = bksChat($this, 'Carlos', ['status' => 'closed', 'resolved_at' => now()]);
    $taken = bksChat($this, 'Eva', ['assignee_id' => $this->mateo->id]);
    $blocked = bksChat($this, 'Omar', ['blocked_at' => now(), 'blocked_scope' => 'here']);
    $res = bksPreview($this, $this->owner, $reply, [$old, $ana, $noName, $old2, $answered, $closed, $taken, $blocked], ['seen' => [$taken->publicId() => null, $ana->publicId() => null]])->assertOk();
    expect($res->json('to'))->toBe(2)->and($res->json('total'))->toBe(8)->and($res->json('seconds'))->toBe(2)
        ->and($res->json('first'))->toBe(['conversation_id' => $ana->publicId(), 'name' => 'Ana', 'text' => 'Hola Ana: hoy salimos más tarde.', 'file' => null, 'location' => null, 'messages' => 1])
        ->and($res->json('gaps'))->toBe([['field' => 'contacto.nombre', 'count' => 1]])
        ->and(array_column($res->json('does'), 'text'))->toBe(['etiqueta Demorado', 'pasa a Logística']);
    $no = collect($res->json('skipped'))->keyBy('reason');
    expect($no->map(fn ($r) => $r['count'])->all())->toBe(['window' => 2, 'answered' => 1, 'closed' => 1, 'taken' => 1, 'blocked' => 1])
        ->and($no['window']['text'])->toBe('pasaron más de 24 horas desde que escribieron')
        ->and($no['window']['people'])->toBe([['id' => $old->publicId(), 'name' => 'Pedro'], ['id' => $old2->publicId(), 'name' => 'Rosa']])
        ->and($no['answered']['text'])->toBe('ya le escribieron y no ha contestado');
    // Mirar no manda ni guarda nada.
    expect($this->out)->toBe([])->and(DB::table('inbox_bulk_sends')->count())->toBe(0)->and(DB::table('messages')->count())->toBe(0);
});

it('también les llega a los que esperan a una persona aunque la IA haya escrito de último, y no a los que ya tienen respuesta', function () {
    $reply = bksReply($this);
    $ai = ['awaiting_since' => null, 'last_outbound_at' => now()->subMinutes(5), 'ai_mode' => 'auto']; // la IA le contestó después
    $passed = bksChat($this, 'Ana', ['ai_hold' => 'handoff'] + $ai); // lo pasó a una persona y le sigue haciendo compañía
    $asked = bksChat($this, 'Beto', $ai); // le preguntó algo al equipo y nadie ha contestado
    $question = ($this->in)(fn () => TeamQuestion::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $asked->id, 'contact_id' => $asked->contact_id,
        'question' => '¿A qué hora salen los pedidos hoy?', 'reusable' => false, 'status' => 'pending', 'due_at' => now()->addMinutes(10)]));
    $talking = bksChat($this, 'Carla', $ai); // con la IA, sin nada pendiente
    $answered = bksChat($this, 'Dora', ['ai_hold' => 'team', 'ai_mode' => 'off'] + $ai);
    $chats = [$passed, $asked, $talking, $answered];

    $res = bksPreview($this, $this->owner, $reply, $chats)->assertOk();
    expect($res->json('to'))->toBe(2)->and(array_map(fn ($g) => [$g['reason'], array_column($g['people'], 'name')], $res->json('skipped')))->toBe([['answered', ['Carla', 'Dora']]]);
    bksSend($this, $this->owner, $reply, $chats)->assertCreated();
    expect($this->out)->toBe(['Hola Ana: hoy salimos más tarde.', 'Hola Beto: hoy salimos más tarde.'])
        // Como si se escribiera en cada chat: ya no esperan a nadie y la pregunta queda contestada.
        ->and(($this->in)(fn () => $question->refresh()->status))->toBe('taken')
        ->and(bksPreview($this, $this->owner, $reply, [$passed, $asked])->assertOk()->json('to'))->toBe(0);
});

it('manda a cada uno su mensaje como si lo hubieran escrito a mano, y dos toques son un solo envío', function () {
    $reply = bksReply($this);
    $alone = bksChat($this, 'Sola');
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$alone->publicId()}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => 'Hola Sola: hoy salimos más tarde.'])->assertCreated();
    $chats = [bksChat($this, 'Ana', ['ai_mode' => 'auto']), bksChat($this, 'Beto')];
    $key = (string) Str::uuid();
    $res = bksSend($this, $this->owner, $reply, $chats, ['key' => $key])->assertCreated();
    expect($this->out)->toBe(['Hola Sola: hoy salimos más tarde.', 'Hola Ana: hoy salimos más tarde.', 'Hola Beto: hoy salimos más tarde.']);
    $done = $this->getJson("{$this->api}/bulk-sends")->assertOk()->json('send');
    expect($done)->toMatchArray(['id' => $res->json('send.id'), 'status' => 'done', 'title' => 'Demora', 'total' => 2, 'to' => 2, 'sent' => 2, 'waiting' => 0, 'not' => [], 'missing' => []]);

    // La misma fila y la misma historia que el que se respondió solo; la IA de Ana queda en pausa como siempre.
    $same = fn (Conversation $c) => array_intersect_key(bksRow($c), array_flip(['status', 'unread_count', 'awaiting_since', 'last_outbound_at', 'last_message_at', 'assignee_id', 'first_response_seconds']));
    expect($same($chats[1]))->toBe($same($alone))->and(bksStory($this, $chats[1]))->toBe(bksStory($this, $alone))
        ->and(bksRow($chats[0]))->toMatchArray(['ai_mode' => 'off', 'ai_hold' => 'team']);
    $keys = DB::table('messages')->whereIn('conversation_id', [$chats[0]->id, $chats[1]->id])->orderBy('id')->pluck('idempotency_key')->all();
    $id = substr($res->json('send.id'), 4);
    expect($keys)->toBe(["inbox:{$chats[0]->id}:bulk-{$id}", "inbox:{$chats[1]->id}:bulk-{$id}"]);

    // La misma petición otra vez: el mismo envío, sin mandar nada.
    expect(bksSend($this, $this->owner, $reply, $chats, ['key' => $key])->assertOk()->json('send.id'))->toBe($res->json('send.id'))
        ->and($this->out)->toHaveCount(3)->and(DB::table('inbox_bulk_sends')->count())->toBe(1);
    $audit = AuditLog::query()->where('action', 'inbox.chats_message')->sole();
    expect($audit->user_id)->toBe($this->owner->id)->and($audit->changes)->toMatchArray(['reply' => 'Demora', 'count' => 2]);
});

it('después de cada mensaje hace lo que dice la respuesta, con un solo aviso a quien recibe los chats', function () {
    $reply = bksReply($this, ['steps' => [['type' => 'labels', 'add' => ['Demorado'], 'remove' => []], ['type' => 'assign', 'user' => $this->mateo->publicId()]]]);
    $chats = [bksChat($this, 'Ana', ['assignee_id' => $this->laura->id]), bksChat($this, 'Beto', ['assignee_id' => $this->laura->id]), bksChat($this, 'Cata', ['assignee_id' => $this->laura->id])];
    $full = bksChat($this, 'Dora', ['assignee_id' => $this->laura->id, 'labels' => array_map(fn ($n) => 'E'.$n, range(1, 10))]);
    // La usa una asesora aunque pase los chats a otra persona: la hizo quien administra la bandeja.
    bksSend($this, $this->laura, $reply, [...$chats, $full])->assertCreated();
    foreach ($chats as $c) {
        expect(json_decode(bksRow($c)['labels'], true))->toBe(['Demorado'])->and(bksRow($c)['assignee_id'])->toBe($this->mateo->id);
    }
    expect(array_column(bksStory($this, $chats[0]), 0))->toBe(['message', 'first_response', 'label', 'assigned'])
        ->and(bksNotices($this, $this->mateo))->toBe([['conversation.assigned_many', 'Te asignaron 4 chats', null]]);
    $done = $this->actingAs($this->laura)->getJson("{$this->api}/bulk-sends")->json('send');
    expect($done['sent'])->toBe(4)->and($done['missing'])->toBe([['text' => 'El chat ya tiene 10 etiquetas, el máximo', 'count' => 1]]);
});

it('va a un mensaje por segundo por número, y dos números van a la vez', function () {
    $other = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Bodega', 'status' => 'active',
        'external_id' => '9999', 'config' => ['waba_id' => '2222', 'phone_number_id' => '9999', 'access_token' => 'EAAB-otro']]));
    $reply = bksReply($this);
    bksHold($this);
    $chats = [bksChat($this, 'Ana'), bksChat($this, 'Beto'), bksChat($this, 'Cata', [], $other), bksChat($this, 'Dora')];
    bksSend($this, $this->owner, $reply, $chats)->assertCreated()->assertJsonPath('send.status', 'running')->assertJsonPath('send.waiting', 4);
    bksQueued($this);
    // Uno por número, y solo a la fila del chat: nada sale todavía.
    expect($this->queue)->toHaveCount(2)->and($this->queue->every(fn ($j) => $j->queue === 'messages:live'))->toBeTrue()->and($this->out)->toBe([]);
    bksStep($this);
    expect($this->out)->toBe(['Hola Ana: hoy salimos más tarde.'])->and($this->queue)->toHaveCount(2)->and($this->queue->last()->delay)->toBe(1);
    expect($this->getJson("{$this->api}/bulk-sends")->json('send'))->toMatchArray(['status' => 'running', 'sent' => 1, 'waiting' => 3]);
    bksStep($this); // el otro número
    expect($this->out[1])->toBe('Hola Cata: hoy salimos más tarde.');

    // Otra persona manda por el mismo número al mismo tiempo: se reparten el segundo.
    $more = [bksChat($this, 'Eva', ['assignee_id' => $this->laura->id])];
    bksSend($this, $this->laura, $reply, $more)->assertCreated();
    expect(Queue::pushed(SendToNextChat::class)->last()->delay)->toBeGreaterThanOrEqual(1);
});

it('mira otra vez cada chat justo antes de escribirle', function () {
    $reply = bksReply($this);
    bksHold($this);
    $chats = [bksChat($this, 'Ana'), bksChat($this, 'Beto'), bksChat($this, 'Cata'), bksChat($this, 'Dora'), bksChat($this, 'Eva')];
    bksSend($this, $this->owner, $reply, $chats, ['seen' => array_fill_keys(array_map(fn ($c) => $c->publicId(), $chats), null)])->assertCreated();
    bksQueued($this);
    ($this->in)(function () use ($chats) {
        $chats[0]->forceFill(['awaiting_since' => null, 'last_outbound_at' => now()])->save(); // le respondieron
        $chats[1]->forceFill(['status' => 'closed'])->save();
        $chats[2]->forceFill(['assignee_id' => $this->mateo->id])->save();
        $chats[3]->forceFill(['window_expires_at' => now()->subMinute(), 'last_inbound_at' => now()->subDay()->subMinute()])->save();
    });
    bksStep($this, 5);
    expect($this->out)->toBe(['Hola Eva: hoy salimos más tarde.']);
    $done = $this->getJson("{$this->api}/bulk-sends")->json('send');
    expect($done)->toMatchArray(['status' => 'done', 'sent' => 1, 'waiting' => 0])
        ->and(array_column($done['not'], 'reason'))->toBe(['answered', 'closed', 'taken', 'window'])
        ->and($done['not'][2])->toBe(['reason' => 'taken', 'text' => 'lo tomó otra persona', 'count' => 1, 'people' => [['id' => $chats[2]->publicId(), 'name' => 'Cata']]]);
});

it('se puede parar: lo que ya salió queda, y lo demás no sale', function () {
    $reply = bksReply($this, ['steps' => [['type' => 'assign', 'user' => $this->mateo->publicId()]]]);
    bksHold($this);
    $chats = [bksChat($this, 'Ana'), bksChat($this, 'Beto'), bksChat($this, 'Cata')];
    $id = bksSend($this, $this->owner, $reply, $chats)->assertCreated()->json('send.id');
    bksQueued($this);
    bksStep($this);
    // Otra persona ni lo ve ni lo para.
    $this->actingAs($this->laura)->postJson("{$this->api}/bulk-sends/{$id}/stop")->assertNotFound();
    expect($this->getJson("{$this->api}/bulk-sends")->json('send'))->toBeNull();
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/bulk-sends/{$id}/stop")->assertOk();
    expect($res->json('send'))->toMatchArray(['status' => 'stopped', 'to' => 3, 'sent' => 1, 'waiting' => 0])
        ->and($res->json('send.not.0'))->toMatchArray(['reason' => 'stopped', 'count' => 2, 'text' => 'lo paraste antes']);
    bksStep($this); // el que ya estaba en la fila no hace nada
    expect($this->out)->toHaveCount(1)->and($this->queue)->toHaveCount(0)
        ->and(array_column(bksNotices($this, $this->mateo), 1))->toBe(['Te asignaron el chat de Ana']);
    // Pararlo otra vez dice lo mismo.
    $this->postJson("{$this->api}/bulk-sends/{$id}/stop")->assertOk()->assertJsonPath('send.status', 'stopped');
});

it('si el proceso se cae a la mitad, sigue donde iba sin repetir a nadie', function () {
    $reply = bksReply($this, ['steps' => [['type' => 'labels', 'add' => ['Demorado'], 'remove' => []]]]);
    bksHold($this);
    $chats = [bksChat($this, 'Ana'), bksChat($this, 'Beto')];
    $id = substr(bksSend($this, $this->owner, $reply, $chats)->assertCreated()->json('send.id'), 4);
    // El mensaje de Ana salió y el proceso murió antes de anotarlo: ni la etiqueta ni el siguiente paso.
    ($this->in)(function () use ($id, $chats) {
        $send = BulkSend::query()->findOrFail($id);
        $send->mark($chats[0]->id, ['state' => BulkSend::SENDING, 'attempts' => 1]);
        $send->save();
    });
    ($this->in)(fn () => app(SendInboxMessage::class)->handle($chats[0]->fresh(), ['type' => 'text', 'client_id' => 'bulk-'.$id, 'text' => 'Hola Ana: hoy salimos más tarde.', 'many' => true], $this->owner->id));
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(Queue::pushed(SendToNextChat::class))->toHaveCount(1); // todavía no hace falta

    $this->travel(3)->minutes();
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(Queue::pushed(SendToNextChat::class))->toHaveCount(2);
    bksQueued($this);
    $lost = $this->queue->shift(); // el de antes del corte, que ya no manda
    ($this->in)(fn () => app()->call([$lost, 'handle']));
    expect($this->out)->toHaveCount(1);
    bksStep($this, 2);
    expect($this->out)->toBe(['Hola Ana: hoy salimos más tarde.', 'Hola Beto: hoy salimos más tarde.'])
        ->and(json_decode(bksRow($chats[0])['labels'], true))->toBe(['Demorado'])
        ->and($this->getJson("{$this->api}/bulk-sends")->json('send'))->toMatchArray(['status' => 'done', 'sent' => 2, 'not' => []]);
});

it('si no pudo seguir, lo dice: nunca queda «enviando»', function () {
    $reply = bksReply($this);
    bksHold($this);
    $chats = [bksChat($this, 'Ana'), bksChat($this, 'Beto'), bksChat($this, 'Cata')];
    bksSend($this, $this->owner, $reply, $chats)->assertCreated();
    bksQueued($this);
    bksStep($this);
    $this->travel(20)->minutes();
    $this->artisan('igr:inbox:later')->assertSuccessful();
    $send = $this->getJson("{$this->api}/bulk-sends")->json('send');
    expect($send)->toMatchArray(['status' => 'done', 'sent' => 1, 'waiting' => 0])->and($send['not'][0])->toMatchArray(['reason' => 'late', 'count' => 2, 'text' => 'el envío se interrumpió antes'])
        ->and(bksNotices($this, $this->owner))->toBe([['conversation.bulk_interrupted', 'Se interrumpió «Demora»: salió a 1 de 3 chats', 'Mira a quién le falta y vuelve a enviárselo.']]);
    bksStep($this);
    expect($this->out)->toHaveCount(1);
});

it('un chat que falla no detiene a los demás, y si falla siempre lo dice', function () {
    $reply = bksReply($this);
    bksHold($this);
    $chats = [bksChat($this, 'Ana'), bksChat($this, 'Beto')];
    bksSend($this, $this->owner, $reply, $chats)->assertCreated();
    bksQueued($this);
    $boom = true;
    Message::creating(function (Message $m) use (&$boom, $chats) {
        if ($boom && $m->contact_id === $chats[0]->contact_id) {
            throw new RuntimeException('boom');
        }
    });
    try {
        bksStep($this, 4);
    } finally {
        $boom = false;
    }
    expect($this->out)->toBe(['Hola Beto: hoy salimos más tarde.']);
    $send = $this->getJson("{$this->api}/bulk-sends")->json('send');
    expect($send)->toMatchArray(['status' => 'done', 'sent' => 1])->and($send['not'][0])->toMatchArray(['reason' => 'failed', 'count' => 1, 'people' => [['id' => $chats[0]->publicId(), 'name' => 'Ana']]]);
});

it('dice a quién no le llegó aunque el canal lo avise después, con un solo aviso', function () {
    $this->fails = 131026;
    $reply = bksReply($this);
    $chats = [bksChat($this, 'Ana'), bksChat($this, 'Beto')];
    $id = bksSend($this, $this->owner, $reply, $chats)->assertCreated()->json('send.id');
    $send = $this->getJson("{$this->api}/bulk-sends")->json('send');
    expect($send)->toMatchArray(['status' => 'done', 'sent' => 0])->and($send['not'])->toHaveCount(1)
        ->and($send['not'][0])->toMatchArray(['reason' => 'undelivered', 'count' => 2])->and($send['not'][0]['text'])->toContain('WhatsApp no pudo entregarlo')
        ->and(bksRow($chats[0])['awaiting_since'])->not->toBeNull();
    $notices = ($this->in)(fn () => Notice::query()->where('user_id', $this->owner->id)->get());
    expect($notices)->toHaveCount(1)->and($notices[0]->title)->toBe('No salió «Demora» en todos los chats')->and((string) $notices[0]->url)->toContain('bandeja?envio='.$id);
});

it('la IA no aprende de lo que se manda a varios: no responde lo que preguntó cada uno', function () {
    Queue::fake([LearnFromTeam::class]);
    $reply = bksReply($this);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'assist', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'attention' => AgentSettings::defaultAttention(), 'discount_rules' => ['enabled' => false]]));
    $asked = function (string $name) {
        $c = bksChat($this, $name);

        return ($this->in)(function () use ($c) {
            $in = Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $c->contact_id, 'conversation_id' => $c->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'queued_at' => now(), 'payload' => ['type' => 'text', 'text' => '¿Hacen envíos?']]);
            AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $c->id, 'inbound_message_id' => $in->id, 'mode' => 'assist', 'status' => 'suggested', 'is_test' => false]);

            return $c;
        });
    };
    $chats = [$asked('Ana'), $asked('Beto')];
    $alone = $asked('Cata');
    bksSend($this, $this->owner, $reply, $chats)->assertCreated();
    Queue::assertNotPushed(LearnFromTeam::class);
    $this->postJson("{$this->api}/conversations/{$alone->publicId()}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => 'Sí, a todo el país.'])->assertCreated();
    Queue::assertPushed(LearnFromTeam::class, 1);
});

it('con archivo y ubicación sale todo, y donde el canal no lo recibe se dice', function () {
    $reply = $this->actingAs($this->owner)->post("{$this->api}/quick-replies", ['shortcut' => 'llegar', 'title' => 'Cómo llegar', 'body' => 'Estamos aquí, {{ contacto.nombre }}.', 'file' => UploadedFile::fake()->image('fachada.png'),
        'location' => ['lat' => 4.65, 'lng' => -74.05, 'name' => 'Local 14']], ['Accept' => 'application/json'])->assertCreated()->json('id');
    $web = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'zender', 'display_name' => 'Viejo', 'status' => 'active', 'external_id' => 'z1',
        'config' => ['base_url' => 'https://z.test', 'secret' => 's', 'account' => 'z1']]));
    $chats = [bksChat($this, 'Ana'), bksChat($this, 'Beto', [], $web)];
    $res = bksPreview($this, $this->owner, $reply, $chats)->assertOk();
    expect($res->json('first'))->toMatchArray(['text' => 'Estamos aquí, Ana.', 'file' => ['name' => 'fachada.png', 'kind' => 'image'], 'messages' => 2])->and($res->json('first.location.name'))->toBe('Local 14')
        ->and($res->json('seconds'))->toBe(2)->and($res->json('skipped.0'))->toMatchArray(['reason' => 'file', 'count' => 1, 'text' => 'ese canal no recibe el archivo de la respuesta']);
    bksSend($this, $this->owner, $reply, $chats)->assertCreated();
    expect($this->out)->toBe(['image', 'location']);
    // `to` no cuenta al que desde el comienzo no le podía llegar: así se sabe si algo salió mal.
    expect($this->getJson("{$this->api}/bulk-sends")->json('send'))->toMatchArray(['sent' => 1, 'to' => 1, 'total' => 2]);
});

it('en un WhatsApp sin ventana también son solo quienes escribieron en las últimas 24 horas', function () {
    $free = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'zender', 'display_name' => 'Viejo', 'status' => 'active', 'external_id' => 'z1',
        'config' => ['base_url' => 'https://z.test', 'secret' => 's', 'account' => 'z1']]));
    $reply = bksReply($this);
    $res = bksPreview($this, $this->owner, $reply, [bksChat($this, 'Ana', [], $free), bksChat($this, 'Beto', ['last_inbound_at' => now()->subDays(2), 'awaiting_since' => now()->subDays(2)], $free)])->assertOk();
    expect($res->json('to'))->toBe(1)->and($res->json('skipped.0.reason'))->toBe('window');
});

it('solo un envío a la vez por persona, solo con chats que ve y con la respuesta que vio', function () {
    $reply = bksReply($this);
    $mine = bksChat($this, 'Ana', ['assignee_id' => $this->laura->id]);
    $his = bksChat($this, 'Beto', ['assignee_id' => $this->mateo->id]);
    $preview = bksPreview($this, $this->laura, $reply, [$mine, $his])->assertOk();
    expect($preview->json('to'))->toBe(1)->and($preview->json('skipped.0'))->toMatchArray(['reason' => 'gone', 'people' => []]);

    // La cambiaron mientras la miraba: no sale otra cosa.
    ($this->in)(fn () => QuickReply::findByPublicId($reply)->forceFill(['body' => 'Otra cosa.'])->save());
    bksSend($this, $this->laura, $reply, [$mine], ['version' => $preview->json('version')])->assertStatus(409)->assertJsonPath('reason', 'changed');
    expect($this->out)->toBe([]);

    bksHold($this);
    bksSend($this, $this->laura, $reply, [$mine, $his])->assertCreated();
    bksSend($this, $this->laura, $reply, [$mine])->assertStatus(409)->assertJsonPath('reason', 'busy');
    // Ninguno puede recibirlo, no lleva mensaje o ya no existe.
    bksSend($this, $this->mateo, $reply, [$mine])->assertUnprocessable();
    $action = bksReply($this, ['shortcut' => 'cerrar', 'title' => 'Cerrar', 'body' => '', 'steps' => [['type' => 'close']]]);
    bksPreview($this, $this->owner, $action, [$mine])->assertUnprocessable();
    bksPreview($this, $this->owner, 'qr_'.strtoupper((string) Str::ulid()), [$mine])->assertUnprocessable();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    bksPreview($this, $viewer, $reply, [$mine])->assertForbidden();
});

it('quien entra por la agencia también puede, y quien salió del negocio ya no le escribe a nadie', function () {
    $reply = bksReply($this);
    $agency = $this->userWith2fa();
    $this->ws->account->users()->attach($agency->id, ['role' => 'agency_member']);
    bksSend($this, $agency, $reply, [bksChat($this, 'Ana')])->assertCreated()->assertJsonPath('send.sent', 1);

    bksHold($this);
    bksSend($this, $this->laura, $reply, [bksChat($this, 'Beto', ['assignee_id' => $this->laura->id])])->assertCreated();
    bksQueued($this);
    DB::table('workspace_user')->where('user_id', $this->laura->id)->delete();
    bksStep($this);
    expect($this->out)->toBe(['Hola Ana: hoy salimos más tarde.']);
});

it('parar mientras uno está saliendo: ese termina, y ahí se cierra el envío', function () {
    $reply = bksReply($this, ['steps' => [['type' => 'assign', 'user' => $this->mateo->publicId()]]]);
    bksHold($this);
    $chats = [bksChat($this, 'Ana'), bksChat($this, 'Beto')];
    $id = bksSend($this, $this->owner, $reply, $chats)->assertCreated()->json('send.id');
    bksQueued($this);
    ($this->in)(function () use ($id, $chats) {
        $send = BulkSend::findByPublicId($id);
        $send->mark($chats[0]->id, ['state' => BulkSend::SENDING, 'attempts' => 1]);
        $send->save();
    });
    $this->postJson("{$this->api}/bulk-sends/{$id}/stop")->assertOk()->assertJsonPath('send.status', 'stopped')->assertJsonPath('send.waiting', 1)->assertJsonPath('send.finished_at', null);
    expect(bksNotices($this, $this->mateo))->toBe([]);
    bksStep($this);
    $send = $this->getJson("{$this->api}/bulk-sends/{$id}")->assertOk()->json('send');
    expect($send)->toMatchArray(['status' => 'stopped', 'sent' => 1, 'waiting' => 0])->and($send['finished_at'])->not->toBeNull()->and($this->out)->toHaveCount(1)
        ->and(array_column(bksNotices($this, $this->mateo), 0))->toBe(['conversation.assigned']);
});

it('mirar 12 chats cuesta las mismas consultas que mirar 3', function () {
    $reply = bksReply($this);
    $count = function (int $n) use ($reply): int {
        $chats = array_map(fn ($i) => bksChat($this, $i % 2 === 0 ? 'Ana' : null, $i % 3 === 0 ? ['status' => 'closed'] : []), range(1, $n));
        bksPreview($this, $this->owner, $reply, $chats)->assertOk(); // en caliente
        DB::flushQueryLog();
        DB::enableQueryLog();
        bksPreview($this, $this->owner, $reply, $chats)->assertOk()->assertJsonPath('total', $n);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    expect($count(12))->toBe($count(3));
});

it('se borra a los 30 días', function () {
    $reply = bksReply($this);
    bksSend($this, $this->owner, $reply, [bksChat($this, 'Ana')])->assertCreated();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(DB::table('inbox_bulk_sends')->count())->toBe(1);
    $this->travel(31)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(DB::table('inbox_bulk_sends')->count())->toBe(0);
});
