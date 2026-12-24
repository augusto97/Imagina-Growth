<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\HeldSend;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Deshacer un envío» con lo demás de la 0.88.0 (docs/diseno/equipo-en-orden.md §2, §3 y §8): lo que una respuesta rápida hace con el chat
 * corre cuando el mensaje sale de verdad, una vez, y se deshace con él; cerrar, uno o varios, saca antes lo que falte; a quien solo
 * nombraron puede deshacer lo suyo; y quien espera a una persona sigue esperando desde que la IA le pasó el chat.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota')); // jueves
    Str::createUlidsUsing(fn () => new Ulid(Ulid::generate(CarbonImmutable::now())));
    Storage::fake(InboxMedia::DISK);
    URL::forceScheme('https');
    FakePushNotifier::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    foreach ([[$this->owner, 'Marta'], [$this->laura, 'Laura'], [$this->mateo, 'Mateo']] as [$user, $name]) {
        $user->forceFill(['name' => $name])->save();
    }
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    $this->sent = [];
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $this->sent[] = $r['text']['body'] ?? $r['type'];

        return Http::response(['messages' => [['id' => 'wamid.OUT'.count($this->sent)]]]);
    }]);
    $this->chat = hwtChat($this, $this->contact, $this->laura);
    $this->url = "{$this->api}/conversations/{$this->chat->publicId()}";
    $this->now = fn (): Conversation => ($this->in)(fn () => Conversation::query()->findOrFail($this->chat->id));
});

afterEach(fn () => Str::createUlidsNormally());

function hwtChat($test, Contact $contact, ?User $owner, array $with = []): Conversation
{
    return ($test->in)(fn () => Conversation::query()->forceCreate($with + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id,
        'status' => 'open', 'ai_mode' => 'off', 'assignee_id' => $owner?->id, 'awaiting_since' => now()->subMinutes(20), 'last_inbound_at' => now()->subMinutes(20),
        'last_message_at' => now()->subMinutes(20), 'window_expires_at' => now()->addHours(20), 'opened_at' => now()->subHours(2), 'unread_count' => 1]));
}

function hwtReply($test, array $steps, array $with = []): string
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/quick-replies", $with + ['shortcut' => 'demora', 'title' => 'Demora', 'body' => 'Sale mañana.', 'steps' => $steps])->assertCreated()->json('id');
}

/** Lo que manda el editor de esa persona. Devuelve con qué se suelta o se deshace. */
function hwtHold($test, User $as, string $text, ?string $reply = null): string
{
    $id = (string) Str::uuid();
    $test->actingAs($as)->postJson("{$test->url}/held", ['client_id' => $id, 'seconds' => 5, 'items' => [['type' => 'text', 'client_id' => $id, 'text' => $text]], 'quick_reply_id' => $reply])
        ->assertCreated()->assertJsonPath('data.status', 'held');

    return $id;
}

function hwtRelease($test, User $as, string $id, array $more = [])
{
    return $test->actingAs($as)->postJson("{$test->url}/held/{$id}/release", $more);
}

/** Lo que hace el hub cuando la pantalla no lo soltó. */
function hwtHub($test, string $id): void
{
    ($test->in)(fn () => app(HeldSends::class)->releaseDue(HeldSend::query()->where('client_id', $id)->sole()->id));
}

/** @return list<string> qué pasó en el chat, en orden */
function hwtStory($test): array
{
    return ($test->in)(fn () => ConversationEvent::query()->where('conversation_id', $test->chat->id)->orderBy('id')->get()
        ->map(fn (ConversationEvent $e) => $e->kind === 'status' ? $e->kind.':'.$e->data['to'] : $e->kind)->all());
}

it('lo que la respuesta rápida hace con el chat corre cuando el mensaje sale, una sola vez, y se dice con «Deshacer»', function () {
    $reply = hwtReply($this, [['type' => 'labels', 'add' => ['Demorado'], 'remove' => []], ['type' => 'assign', 'user' => $this->mateo->publicId()]]);
    $id = hwtHold($this, $this->laura, 'Tu pedido sale mañana, Ana.', $reply);
    // Mientras se puede deshacer no ha pasado nada, y quien vuelve a abrir el chat sabe cuál usó.
    expect(($this->now)()->labels)->toBeNull()->and($this->sent)->toBe([]);
    $this->actingAs($this->laura)->getJson($this->url)->assertOk()->assertJsonPath('held.0.quick_reply_id', $reply);

    $this->travel(5)->seconds();
    $steps = hwtRelease($this, $this->laura, $id)->assertOk()->assertJsonPath('data.status', 'sent')->json('data.steps');
    expect($steps)->toMatchArray(['done' => ['etiqueta Demorado', 'pasa a Mateo'], 'missing' => [], 'gone' => true])->and($steps['undo'])->toBeString()
        ->and(($this->now)()->labels)->toBe(['Demorado'])->and(($this->now)()->assignee_id)->toBe($this->mateo->id)
        ->and(array_slice(hwtStory($this), 0, 1))->toBe(['message'])->and($this->sent)->toBe(['Tu pedido sale mañana, Ana.']);

    // La pantalla no alcanzó a oír la respuesta y vuelve a preguntar, o el hub llega tarde: dice lo mismo y no lo hace otra vez.
    $this->actingAs($this->owner)->patchJson($this->url, ['labels' => []])->assertOk();
    expect(hwtRelease($this, $this->laura, $id)->assertOk()->json('data.steps'))->toBe($steps);
    hwtHub($this, $id);
    // Tampoco si se repite el pedido de guardarlo: el chat ya no es suyo, y aun así se le dice que salió.
    $this->actingAs($this->laura)->postJson("{$this->url}/held", ['client_id' => $id, 'seconds' => 5, 'items' => [['type' => 'text', 'client_id' => $id, 'text' => 'Tu pedido sale mañana, Ana.']], 'quick_reply_id' => $reply])
        ->assertCreated()->assertJsonPath('data.status', 'sent')->assertJsonPath('data.steps.done', $steps['done']);
    expect(($this->now)()->labels)->toBe([])->and($this->sent)->toHaveCount(1);

    $this->postJson("{$this->api}/bulk/undo", ['token' => $steps['undo']])->assertOk();
    expect(($this->now)()->assignee_id)->toBe($this->laura->id);
});

it('si lo suelta el hub también se hace, y si algo ya no se pudo le avisa a quien lo escribió, una vez', function () {
    $reply = hwtReply($this, [['type' => 'labels', 'add' => ['Demorado'], 'remove' => []], ['type' => 'assign', 'user' => $this->mateo->publicId()]]);
    $id = hwtHold($this, $this->laura, 'Tu pedido sale mañana.', $reply);
    $this->ws->users()->detach($this->mateo->id);
    $this->travel(11)->seconds();
    hwtHub($this, $id);
    hwtHub($this, $id);
    $notices = ($this->in)(fn () => Notice::query()->where('user_id', $this->laura->id)->get());
    expect($this->sent)->toHaveCount(1)->and(($this->now)()->labels)->toBe(['Demorado'])->and(($this->now)()->assignee_id)->toBe($this->laura->id)
        ->and($notices)->toHaveCount(1)
        ->and($notices[0]->kind)->toBe('conversation.held_failed')->and($notices[0]->title)->toStartWith('Salió tu mensaje para Ana')->and($notices[0]->title)->toEndWith('pero faltó algo')
        ->and($notices[0]->body)->toBe('Mateo ya no está en el equipo.');
});

it('al deshacerlo no se hace nada con el chat y dice qué respuesta era', function () {
    $reply = hwtReply($this, [['type' => 'close']]);
    $id = hwtHold($this, $this->laura, 'Tu pedido sale mañana.', $reply);
    $this->actingAs($this->laura)->postJson("{$this->url}/held/{$id}/undo")->assertOk()->assertJsonPath('data.status', 'undone')->assertJsonPath('data.quick_reply_id', $reply)->assertJsonMissingPath('data.steps');
    $this->travel(20)->seconds();
    hwtHub($this, $id);
    $this->artisan('igr:inbox:held')->assertSuccessful();
    expect($this->sent)->toBe([])->and(($this->now)()->status)->toBe('open')->and(hwtStory($this))->toBe([]);
});

it('si el mensaje no puede salir, lo demás espera con él, y al volver a enviarlo se hace', function () {
    $reply = hwtReply($this, [['type' => 'close']]);
    $id = hwtHold($this, $this->laura, 'Tu pedido sale mañana.', $reply);
    ($this->in)(fn () => $this->chat->forceFill(['window_expires_at' => now()->subHour(), 'last_inbound_at' => now()->subHours(25)])->save());
    $this->travel(5)->seconds();
    hwtRelease($this, $this->laura, $id)->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.quick_reply_id', $reply)->assertJsonMissingPath('data.steps');
    expect(($this->now)()->status)->toBe('open')->and($this->sent)->toBe([]);

    ($this->in)(fn () => $this->chat->forceFill(['window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()])->save());
    hwtRelease($this, $this->laura, $id, ['again' => true])->assertOk()->assertJsonPath('data.status', 'sent')->assertJsonPath('data.steps.done', ['se cierra']);
    expect(($this->now)()->status)->toBe('closed')->and($this->sent)->toHaveCount(1);
});

it('cerrar con una respuesta rápida saca antes lo que otra persona acaba de escribir: el chat queda cerrado con todo enviado', function () {
    $reply = hwtReply($this, [['type' => 'close']]);
    $mine = hwtHold($this, $this->owner, 'Sale mañana. ¡Gracias!', $reply);
    $this->travel(2)->seconds();
    $hers = hwtHold($this, $this->laura, 'Te mando la guía apenas la tenga.');
    $this->travel(3)->seconds();
    hwtRelease($this, $this->owner, $mine)->assertOk()->assertJsonPath('data.steps.done', ['se cierra']);
    expect($this->sent)->toBe(['Sale mañana. ¡Gracias!', 'Te mando la guía apenas la tenga.'])->and(array_slice(hwtStory($this), -1))->toBe(['status:closed']);

    $this->travel(10)->seconds();
    hwtRelease($this, $this->laura, $hers)->assertOk()->assertJsonPath('data.status', 'sent');
    $this->artisan('igr:inbox:held')->assertSuccessful();
    expect(($this->now)()->status)->toBe('closed')->and($this->sent)->toHaveCount(2)->and(($this->now)()->awaiting_since)->toBeNull();
});

it('lo que se hace con varios chats a la vez también espera a lo que alguien acaba de escribir en uno', function (string $action, array $after) {
    ($this->in)(fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    ($this->in)(fn () => $this->chat->forceFill(['ai_hold' => 'team'])->save());
    $id = hwtHold($this, $this->laura, 'Ya lo empacamos.');
    $this->actingAs($this->owner)->postJson("{$this->api}/bulk", ['action' => $action, 'conversations' => [$this->chat->publicId()]])->assertOk()->assertJsonPath('done', 1);
    expect($this->sent)->toBe(['Ya lo empacamos.']);
    $this->travel(11)->seconds();
    hwtHub($this, $id);
    $chat = ($this->now)();
    expect($this->sent)->toHaveCount(1)->and([$chat->status, $chat->ai_mode, $chat->ai_hold])->toBe($after);
})->with([
    'cerrar' => ['close', ['closed', 'off', 'team']],
    'devolver a la IA' => ['give_back', ['open', 'auto', null]],
]);

it('una respuesta a varios chats no le llega a quien alguien del equipo le acaba de escribir', function () {
    $reply = hwtReply($this, []);
    $preview = fn () => $this->actingAs($this->owner)->postJson("{$this->api}/bulk-sends/preview", ['quick_reply_id' => $reply, 'conversations' => [$this->chat->publicId()]])->assertOk();
    expect($preview()->json('to'))->toBe(1);
    $id = hwtHold($this, $this->laura, 'Hola Ana, ya te confirmo.');
    expect($preview()->json('to'))->toBe(0)->and($preview()->json('skipped.0.reason'))->toBe('answered');
    // Si lo deshace, la persona sigue esperando.
    $this->actingAs($this->laura)->postJson("{$this->url}/held/{$id}/undo")->assertOk();
    expect($preview()->json('to'))->toBe(1);
});

it('a quien solo nombraron puede deshacer lo suyo y buscar en el chat; su respuesta rápida no lo mueve y no borra archivos', function () {
    $reply = hwtReply($this, [['type' => 'close']]);
    $this->actingAs($this->mateo)->postJson("{$this->url}/held", ['client_id' => $x = (string) Str::uuid(), 'seconds' => 5, 'items' => [['type' => 'text', 'client_id' => $x, 'text' => 'Hola']]])->assertNotFound();
    $this->actingAs($this->laura)->postJson("{$this->url}/notes", ['body' => '@Mateo ¿puedes mirar este pedido?'])->assertCreated();

    $id = hwtHold($this, $this->mateo, 'Hola Ana, soy Mateo.');
    $this->actingAs($this->mateo)->postJson("{$this->url}/held/{$id}/undo")->assertOk()->assertJsonPath('data.status', 'undone');
    $id = hwtHold($this, $this->mateo, 'Hola Ana, te ayudo yo.', $reply);
    $this->travel(5)->seconds();
    hwtRelease($this, $this->mateo, $id)->assertOk()->assertJsonPath('data.status', 'sent')->assertJsonPath('data.quick_reply_id', null)->assertJsonMissingPath('data.steps');
    expect($this->sent)->toBe(['Hola Ana, te ayudo yo.'])->and(($this->now)()->status)->toBe('open')->and(($this->now)()->assignee_id)->toBe($this->laura->id);

    $message = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole()->publicId());
    $this->postJson("{$this->url}/search", ['q' => 'ayudo'])->assertOk()->assertJsonPath('data.hits', [$message]);
    $this->getJson("{$this->url}/messages/{$message}/erase")->assertForbidden();
    $this->postJson("{$this->url}/messages/{$message}/erase", ['reason' => 'mistake'])->assertForbidden();
});

it('quien esperaba a una persona desde que la IA le pasó el chat queda atendido a la hora del clic', function () {
    // La IA lo pasó a las 9:50 y le siguió haciendo compañía: nadie le debe un mensaje, pero lleva diez minutos esperando a alguien.
    $since = now()->subMinutes(10);
    ($this->in)(fn () => $this->chat->forceFill(['ai_mode' => 'auto', 'ai_hold' => 'handoff', 'person_since' => $since, 'awaiting_since' => null, 'last_outbound_at' => now()->subMinute()])->save());
    $row = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->json('data.0');
    $id = hwtHold($this, $this->laura, 'Hola Ana, ya te atiendo.');
    // Mientras se pueda deshacer, sigue esperando.
    expect($row()['waiting_since'])->toBe($since->toIso8601String());
    $clicked = now();
    $this->travel(3)->seconds();
    $wrote = now();
    ($this->in)(function (): void {
        (new Message)->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'conversation_id' => $this->chat->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.IN2', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => '¿Sigues ahí?'], 'created_at' => now()])->save();
        $this->chat->forceFill(['awaiting_since' => now(), 'last_inbound_at' => now(), 'last_message_at' => now(), 'unread_count' => 1])->save();
    });
    $this->travel(2)->seconds();
    hwtRelease($this, $this->laura, $id)->assertOk()->assertJsonPath('data.status', 'sent');

    $chat = ($this->now)();
    $event = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'message')->sole());
    // Lo que escribió después del clic espera desde ahí; lo de antes quedó contestado a los diez minutos, no a los diez y cinco segundos.
    expect($chat->awaiting_since?->toIso8601String())->toBe($wrote->toIso8601String())->and($chat->unread_count)->toBe(1)
        ->and($row()['waiting_since'])->toBe($wrote->toIso8601String())
        ->and(CarbonImmutable::parse($event->data['waiting'])->toIso8601String())->toBe($since->toIso8601String())
        ->and($chat->last_outbound_at?->toIso8601String())->toBe($clicked->toIso8601String())
        ->and(DB::table('conversation_events')->where('conversation_id', $chat->id)->where('kind', 'first_response')->count())->toBe(1);
});
