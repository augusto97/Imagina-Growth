<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\ChatReminders;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\SendChatRating;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Varios chats a la vez» (0.88.0, docs/diseno/equipo-en-orden.md §2): hacer algo en varios deja lo mismo que hacerlo uno por uno, con un
 * solo aviso, dice qué se quedó como estaba y por qué, y «Deshacer» devuelve cada chat a como estaba sin pisar lo que alguien cambió después.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')); // martes
    $this->owner->forceFill(['name' => 'Marta'])->save();
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->laura->forceFill(['name' => 'Laura'])->save();
    $this->mateo->forceFill(['name' => 'Mateo'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
});

function bulkChat($test, ?User $owner = null, array $with = [], string $name = 'Ana'): Conversation
{
    return ($test->in)(function () use ($test, $owner, $with, $name) {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'country' => 'CO']);

        return Conversation::query()->create($with + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'status' => 'open', 'ai_mode' => 'off',
            'assignee_id' => $owner?->id, 'awaiting_since' => now()->subMinutes(20), 'last_inbound_at' => now()->subMinutes(20), 'last_message_at' => now()->subMinutes(20),
            'opened_at' => now()->subHours(2), 'unread_count' => 2]);
    });
}

function bulk($test, User $as, string $action, array $chats, array $with = [])
{
    return $test->actingAs($as)->postJson("{$test->api}/bulk", ['action' => $action, 'conversations' => array_map(fn (Conversation $c) => $c->publicId(), $chats)] + $with);
}

function bulkUndo($test, User $as, ?string $token)
{
    return $test->actingAs($as)->postJson("{$test->api}/bulk/undo", ['token' => $token]);
}

/** Cómo está la fila del chat ahora, sin lo que cambia con cada guardado. */
function bulkRow(Conversation $c): array
{
    return array_diff_key((array) DB::table('conversations')->where('id', $c->id)->first(), ['updated_at' => 0]);
}

/** La historia de un chat: qué pasó, quién y con qué datos. */
function bulkStory($test, Conversation $c): array
{
    return ($test->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->orderBy('id')->get()->map(fn (ConversationEvent $e) => [$e->kind, $e->actor, $e->data])->all());
}

function bulkNotices($test, User $user): array
{
    return ($test->in)(fn () => Notice::query()->where('user_id', $user->id)->orderBy('id')->get()->map(fn (Notice $n) => [$n->kind, $n->title, $n->body, $n->url])->all());
}

it('cerrar varios deja lo mismo que cerrarlos uno por uno, sin la encuesta, y dice los que se quedaron como estaban', function () {
    Queue::fake([SendChatRating::class]);
    ($this->in)(function () {
        $settings = (array) $this->ws->settings;
        data_set($settings, 'inbox.service', ['rating' => ['enabled' => true]]);
        $this->ws->forceFill(['settings' => $settings])->save();
    });
    $answered = fn (Conversation $c) => ($this->in)(fn () => ConversationEvent::record($this->ws->id, $c->id, 'message', $this->laura->id));
    $answered($alone = bulkChat($this, $this->laura));
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$alone->publicId()}", ['status' => 'closed'])->assertOk();

    $answered($a = bulkChat($this, $this->laura));
    $answered($b = bulkChat($this, $this->mateo));
    $closed = bulkChat($this, null, ['status' => 'closed', 'resolved_at' => now()->subDay()]);
    $review = bulkChat($this, null, ['ai_mode' => 'auto', 'ai_hold' => 'review']);
    $res = bulk($this, $this->owner, 'close', [$a, $b, $closed, $review])->assertOk();
    $res->assertJsonPath('done', 2)->assertJsonPath('skipped', [['reason' => 'closed', 'count' => 1], ['reason' => 'review', 'count' => 1]]);
    expect($res->json('undo'))->toBeString();

    // La misma fila y la misma historia que el que se cerró solo; ahí queda, además, que a estos no se les preguntó nada.
    $asked = fn (Conversation $c) => array_map(fn (array $e) => $e[2]['survey'] ?? null, bulkStory($this, $c));
    $story = fn (Conversation $c) => array_map(fn (array $e) => [$e[0], $e[1], is_array($e[2]) ? array_diff_key($e[2], ['survey' => 0]) : $e[2]], bulkStory($this, $c));
    $same = fn (Conversation $c) => array_intersect_key(bulkRow($c), array_flip(['status', 'unread_count', 'awaiting_since', 'resolved_at', 'ai_mode', 'ai_hold', 'assignee_id']));
    expect($same($a))->toBe($same($alone))->and($story($a))->toBe($story($alone))->and($asked($a))->toContain(false)->and($asked($alone))->not->toContain(false)
        ->and(bulkRow($review)['status'])->toBe('open')->and(bulkStory($this, $closed))->toBe([]);
    // Uno solo pregunta cómo te atendimos; varios, no.
    Queue::assertPushed(SendChatRating::class, 1);
    Queue::assertPushed(SendChatRating::class, fn (SendChatRating $job) => $job->conversationId === $alone->id);
    $audit = AuditLog::query()->where('action', 'inbox.chats_bulk')->sole();
    expect($audit->user_id)->toBe($this->owner->id)->and($audit->changes)->toMatchArray(['what' => 'close', 'count' => 2]);
});

it('asignar varios a una persona le manda un solo aviso, y uno solo el de siempre', function () {
    $chats = [bulkChat($this), bulkChat($this, $this->mateo), bulkChat($this, null, ['awaiting_since' => null])];
    $hers = bulkChat($this, $this->laura);
    bulk($this, $this->owner, 'assign', [...$chats, $hers], ['user_id' => $this->laura->publicId()])->assertOk()
        ->assertJsonPath('done', 3)->assertJsonPath('skipped', [['reason' => 'same', 'count' => 1]]);
    $ws = $this->ws->publicId();
    foreach ($chats as $c) {
        expect(bulkRow($c)['assignee_id'])->toBe($this->laura->id)->and(bulkStory($this, $c))->toBe([['assigned', $this->owner->id, ['user' => $this->laura->publicId()]]]);
    }
    expect(bulkNotices($this, $this->laura))->toBe([['conversation.assigned_many', 'Te asignaron 3 chats', '2 clientes esperan respuesta.', "/w/{$ws}/bandeja?vista=mios"]])
        ->and(bulkNotices($this, $this->mateo))->toBe([]);

    $one = bulkChat($this, null, [], 'Pedro');
    bulk($this, $this->owner, 'assign', [$one], ['user_id' => $this->mateo->publicId()])->assertOk()->assertJsonPath('done', 1);
    expect(bulkNotices($this, $this->mateo)[0][0])->toBe('conversation.assigned')->and(bulkNotices($this, $this->mateo)[0][1])->toBe('Te asignaron el chat de Pedro');
    // A uno mismo no se avisa; y soltarlos los deja sin asignar.
    bulk($this, $this->owner, 'assign', $chats, ['user_id' => $this->owner->publicId()])->assertOk()->assertJsonPath('done', 3);
    bulk($this, $this->owner, 'assign', $chats, ['user_id' => null])->assertOk()->assertJsonPath('done', 3);
    expect(bulkNotices($this, $this->owner))->toBe([])->and(bulkRow($chats[0])['assignee_id'])->toBeNull();
});

it('pasarlos a un equipo los reparte como siempre: un aviso a cada quien y, si no hay nadie, uno al equipo', function () {
    $team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->laura->id, $this->mateo->id], 'method' => 'round_robin']));
    $chats = [bulkChat($this), bulkChat($this), bulkChat($this)];
    // Nadie está: esperan en la cola del equipo, con un solo aviso a todos.
    bulk($this, $this->owner, 'assign', $chats, ['team_id' => $team->publicId()])->assertOk()->assertJsonPath('done', 3)->assertJsonPath('queued', 3);
    expect(array_map(fn ($c) => [bulkRow($c)['assignee_id'], bulkRow($c)['team_id']], $chats))->toBe(array_fill(0, 3, [null, $team->id]))
        ->and(array_column(bulkNotices($this, $this->laura), 0))->toBe(['conversation.team_queue'])
        ->and(bulkNotices($this, $this->laura)[0][1])->toBe('3 chats esperan en Ventas')
        ->and(array_column(bulkNotices($this, $this->mateo), 0))->toBe(['conversation.team_queue']);

    // Con las dos personas disponibles se reparten por turnos.
    foreach ([$this->laura, $this->mateo] as $user) {
        app(InboxPresence::class)->heartbeat($this->ws->id, $user->id, true);
    }
    $more = [bulkChat($this), bulkChat($this), bulkChat($this), bulkChat($this)];
    bulk($this, $this->owner, 'assign', $more, ['team_id' => $team->publicId()])->assertOk()->assertJsonPath('done', 4)->assertJsonPath('queued', 0);
    $owners = array_count_values(array_map(fn ($c) => bulkRow($c)['assignee_id'], $more));
    expect($owners)->toEqualCanonicalizing([$this->laura->id => 2, $this->mateo->id => 2])
        ->and(bulkNotices($this, $this->laura)[1][1])->toBe('Te asignaron 2 chats');
});

it('etiquetar varios: pone y quita sin pisar las demás, también en los cerrados, y dice los que ya no aceptan más', function () {
    $a = bulkChat($this, null, ['labels' => ['Nuevo', 'VIP']]);
    $b = bulkChat($this, null, ['status' => 'closed', 'labels' => null]);
    $has = bulkChat($this, null, ['labels' => ['Demorado']]);
    $full = bulkChat($this, null, ['labels' => array_map(fn ($n) => 'E'.$n, range(1, 10))]);
    bulk($this, $this->owner, 'labels', [$a, $b, $has, $full], ['labels_add' => ['Demorado'], 'labels_remove' => ['Nuevo']])->assertOk()
        ->assertJsonPath('done', 2)->assertJsonPath('skipped', [['reason' => 'same', 'count' => 1], ['reason' => 'labels_full', 'count' => 1]]);
    expect(json_decode(bulkRow($a)['labels'], true))->toBe(['VIP', 'Demorado'])->and(json_decode(bulkRow($b)['labels'], true))->toBe(['Demorado'])
        ->and(bulkRow($b)['status'])->toBe('closed')->and(bulkStory($this, $a))->toBe([['label', $this->owner->id, ['added' => ['Demorado'], 'removed' => ['Nuevo']]]]);
    bulk($this, $this->owner, 'labels', [$a])->assertUnprocessable();
});

it('posponer varios los deja en espera y vuelven solos a esa hora a nombre de quien los tiene, con un solo aviso', function () {
    $chats = [bulkChat($this, $this->laura), bulkChat($this, $this->laura), bulkChat($this)];
    $res = bulk($this, $this->owner, 'snooze', $chats, ['preset' => 'tomorrow_9'])->assertOk()->assertJsonPath('done', 3);
    expect($res->json('until'))->toBe('2026-11-18T14:00:00+00:00');
    foreach ($chats as $c) {
        expect(bulkRow($c)['status'])->toBe('pending');
    }
    $reminders = ($this->in)(fn () => InboxReminder::query()->where('snooze', true)->orderBy('id')->get());
    expect($reminders->pluck('user_id')->all())->toBe([$this->laura->id, $this->laura->id, $this->owner->id])->and($reminders->every(fn ($r) => $r->cancel_on_reply))->toBeTrue();
    expect(bulkStory($this, $chats[0])[0])->toBe(['status', $this->owner->id, ['from' => 'open', 'to' => 'pending', 'until' => '2026-11-18T14:00:00+00:00']]);

    // Posponer otra vez cambia la hora: no quedan dos.
    bulk($this, $this->owner, 'snooze', [$chats[2]], ['at' => '2026-11-19T15:00'])->assertOk()->assertJsonPath('done', 1);
    expect(($this->in)(fn () => InboxReminder::query()->where('conversation_id', $chats[2]->id)->where('status', 'pending')->count()))->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00:30', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(array_map(fn ($c) => bulkRow($c)['status'], $chats))->toBe(['open', 'open', 'pending']);
    $ws = $this->ws->publicId();
    expect(bulkNotices($this, $this->laura))->toBe([['conversation.reminder', 'Volvieron 2 chats que estaban pospuestos', 'Están arriba en la bandeja.', "/w/{$ws}/bandeja?vista=mios"]]);
});

it('un chat pospuesto que alguien cerró no se reabre a esa hora', function () {
    $c = bulkChat($this, $this->laura);
    bulk($this, $this->laura, 'snooze', [$c], ['preset' => 'in_1h'])->assertOk();
    $this->actingAs($this->laura)->patchJson("{$this->api}/conversations/{$c->publicId()}", ['status' => 'closed'])->assertOk();
    $this->travel(2)->hours();
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(bulkRow($c)['status'])->toBe('closed')->and(bulkNotices($this, $this->laura))->toBe([]);
});

it('abrirlo antes termina lo pospuesto: si después lo dejan en espera, no vuelve a la hora de antes', function () {
    $c = bulkChat($this, $this->laura);
    $url = "{$this->api}/conversations/{$c->publicId()}";
    bulk($this, $this->laura, 'snooze', [$c], ['preset' => 'in_1h'])->assertOk();
    $back = $this->getJson($url)->json('snoozed_until');
    // «Deshacer» lo deja pospuesto otra vez, si lo cerraron y si lo abrieron.
    bulkUndo($this, $this->laura, bulk($this, $this->laura, 'close', [$c])->assertOk()->json('undo'))->assertOk()->assertJson(['undone' => 1]);
    expect(bulkRow($c)['status'])->toBe('pending')->and($back)->not->toBeNull()->and($this->getJson($url)->json('snoozed_until'))->toBe($back);
    $this->patchJson($url, ['status' => 'open'])->assertOk()->assertJsonPath('snoozed_until', null);
    $this->postJson("{$url}/undo", ['kind' => 'status', 'expect' => 'open', 'restore' => 'pending'])->assertOk();
    expect($this->getJson($url)->json('snoozed_until'))->toBe($back);

    $this->patchJson($url, ['status' => 'open'])->assertOk();
    $this->patchJson($url, ['status' => 'pending'])->assertOk();
    expect($this->getJson($url)->json('snoozed_until'))->toBeNull();
    $this->travel(2)->hours();
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(bulkRow($c)['status'])->toBe('pending')->and(bulkNotices($this, $this->laura))->toBe([]);
});

it('mientras está pospuesto dice cuándo vuelve, no cuenta como atrasado y vuelve antes si el cliente escribe', function () {
    ($this->in)(function () {
        $settings = (array) $this->ws->settings;
        data_set($settings, 'inbox.service', ['response' => ['enabled' => true, 'minutes' => 30, 'hours_only' => false, 'reassign' => true]]);
        $this->ws->forceFill(['settings' => $settings])->save();
    });
    $c = bulkChat($this, $this->laura);
    bulk($this, $this->laura, 'snooze', [$c], ['preset' => 'tomorrow_9'])->assertOk();
    $back = '2026-11-18T14:00:00+00:00';
    expect($this->getJson("{$this->api}/conversations?status=pending")->assertOk()->json('data.0.snoozed_until'))->toBe($back)
        ->and($this->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk()->json('snoozed_until'))->toBe($back)
        // Y la historia del chat, hasta cuándo.
        ->and(collect($this->getJson("{$this->api}/conversations/{$c->publicId()}")->json('events'))->firstWhere('data.to', 'pending')['data']['until'])->toBe($back)
        // No es un recordatorio personal: el chat ya lo dice.
        ->and($this->getJson("{$this->api}/conversations/{$c->publicId()}/later")->assertOk()->json('data.reminders'))->toBe([]);

    app(InboxPresence::class)->heartbeat($this->ws->id, $this->mateo->id, true);
    $since = ($this->in)(fn () => $c->refresh()->awaiting_since->getTimestamp());
    $this->travel(40)->minutes();
    app(InboxPresence::class)->heartbeat($this->ws->id, $this->mateo->id, true);
    WatchResponseTime::dispatchSync($this->ws->id, $c->id, $since);
    expect(bulkRow($c))->toMatchArray(['assignee_id' => $this->laura->id, 'response_late_at' => null]);

    ($this->in)(function () use ($c) {
        expect(ChatReminders::cancelOnReply($c))->toBe(1);
        $c->forceFill(['status' => 'open'])->save();
    });
    expect($this->getJson("{$this->api}/conversations/{$c->publicId()}")->json('snoozed_until'))->toBeNull();
});

it('al volver, si el cliente sigue esperando, el tiempo máximo de respuesta empieza a contar desde ahí', function () {
    ($this->in)(function () {
        $settings = (array) $this->ws->settings;
        data_set($settings, 'inbox.service', ['response' => ['enabled' => true, 'minutes' => 30, 'hours_only' => false, 'reassign' => false]]);
        $this->ws->forceFill(['settings' => $settings])->save();
    });
    $waits = bulkChat($this, $this->laura);
    $answered = bulkChat($this, $this->laura, ['awaiting_since' => null], 'Berta');
    bulk($this, $this->laura, 'snooze', [$waits, $answered], ['preset' => 'tomorrow_9'])->assertOk()->assertJsonPath('done', 2);
    Queue::fake([WatchResponseTime::class]);
    $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00:30', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();

    // Solo el que espera, y con el tiempo completo: el que lo pospuso lo tiene otra vez delante.
    expect(Queue::pushed(WatchResponseTime::class))->toHaveCount(1);
    $watch = Queue::pushed(WatchResponseTime::class)->first();
    expect($watch->conversationId)->toBe($waits->id)->and(CarbonImmutable::parse($watch->delay)->equalTo(now()->addMinutes(30)))->toBeTrue();

    $this->travelTo($watch->delay);
    app()->call([$watch, 'handle']);
    expect(collect(bulkNotices($this, $this->laura))->pluck(0)->all())->toContain('conversation.response_late')
        ->and(bulkRow($waits)['response_late_at'])->not->toBeNull();
});

it('si quien lo pospuso ya no está en el equipo, al volver se enteran quienes reciben los chats sin dueño', function () {
    $c = bulkChat($this, $this->laura);
    bulk($this, $this->laura, 'snooze', [$c], ['preset' => 'in_1h'])->assertOk();
    DB::table('conversations')->where('id', $c->id)->update(['assignee_id' => null]);
    DB::table('workspace_user')->where('workspace_id', $this->ws->id)->where('user_id', $this->laura->id)->delete();
    $this->travel(61)->minutes();
    $this->artisan('igr:inbox:later')->assertSuccessful();

    expect(bulkRow($c)['status'])->toBe('open')->and(bulkNotices($this, $this->laura))->toBe([])
        ->and(collect(bulkNotices($this, $this->owner))->pluck(1)->all())->toBe(['Vuelve al chat de Ana']);
});

it('marca como leídos los que puede leer y devuelve a la IA como el botón de siempre', function () {
    Queue::fake([RunConversationAgent::class]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'attention' => AgentSettings::defaultAttention(), 'discount_rules' => ['enabled' => false]]));
    $free = bulkChat($this);
    $hers = bulkChat($this, $this->laura);
    $read = bulkChat($this, null, ['unread_count' => 0]);
    bulk($this, $this->owner, 'read', [$free, $hers, $read])->assertOk()->assertJsonPath('done', 1)
        ->assertJsonPath('skipped', [['reason' => 'someone_elses', 'count' => 1], ['reason' => 'same', 'count' => 1]]);
    expect(bulkRow($free)['unread_count'])->toBe(0)->and(bulkRow($hers)['unread_count'])->toBe(2);

    $handed = bulkChat($this, null, ['ai_hold' => 'handoff', 'handoff_reason' => 'asked_for_person']);
    $ai = bulkChat($this, null, ['ai_mode' => 'auto']);
    $family = bulkChat($this);
    DB::table('contacts')->where('id', $family->contact_id)->update(['relationship' => 'personal']);
    $token = bulk($this, $this->owner, 'give_back', [$handed, $ai, $family])->assertOk()->assertJsonPath('done', 1)
        ->assertJsonPath('skipped', [['reason' => 'ai_on', 'count' => 1], ['reason' => 'no_ai', 'count' => 1]])->json('undo');
    expect(bulkRow($handed)['ai_mode'])->toBe('auto')->and(bulkRow($handed)['handoff_reason'])->toBeNull();
    bulkUndo($this, $this->owner, $token)->assertOk()->assertJson(['undone' => 1, 'kept' => 0]);
    expect(bulkRow($handed))->toMatchArray(['ai_mode' => 'off', 'ai_hold' => 'handoff', 'handoff_reason' => 'asked_for_person']);

    ($this->in)(fn () => AgentSettings::query()->update(['enabled' => false]));
    bulk($this, $this->owner, 'give_back', [$handed])->assertUnprocessable()->assertJsonPath('message', 'El agente con IA está apagado. Préndelo y vuelve a intentar.');
});

it('nadie toca un chat que no ve, ni se lo asigna a otra persona sin ver todos', function () {
    $mine = bulkChat($this, $this->laura);
    $his = bulkChat($this, $this->mateo);
    bulk($this, $this->laura, 'close', [$mine, $his])->assertOk()->assertJsonPath('done', 1)->assertJsonPath('skipped', [['reason' => 'gone', 'count' => 1]]);
    expect(bulkRow($his)['status'])->toBe('open');
    $other = bulkChat($this, $this->laura);
    bulk($this, $this->laura, 'assign', [$other], ['user_id' => $this->mateo->publicId()])->assertForbidden();
    expect(bulkRow($other)['assignee_id'])->toBe($this->laura->id);
    // Soltarlo o pasarlo a un equipo sí, como en el chat.
    bulk($this, $this->laura, 'assign', [$other], ['user_id' => null])->assertOk()->assertJsonPath('done', 1);
    // Quien no atiende la bandeja, nada.
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    bulk($this, $viewer, 'read', [$mine])->assertForbidden();
});

it('el que tomó otra persona mientras elegía se queda con ella', function () {
    $taken = bulkChat($this, $this->mateo);
    $free = bulkChat($this);
    $seen = [$taken->publicId() => null, $free->publicId() => null];
    foreach ([['close', []], ['assign', ['user_id' => $this->owner->publicId()]], ['snooze', ['preset' => 'in_1h']]] as [$action, $with]) {
        bulk($this, $this->owner, $action, [$taken], $with + ['seen' => $seen])->assertOk()->assertJsonPath('done', 0)->assertJsonPath('undo', null)
            ->assertJsonPath('skipped', [['reason' => 'taken', 'count' => 1]]);
    }
    expect(bulkRow($taken))->toMatchArray(['status' => 'open', 'assignee_id' => $this->mateo->id]);
    bulk($this, $this->owner, 'close', [$free], ['seen' => $seen])->assertOk()->assertJsonPath('done', 1);

    // En la cola de su equipo: deja de verse al tomarlo otra persona, y se dice así.
    $team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->laura->id, $this->mateo->id], 'method' => 'round_robin']));
    $queue = bulkChat($this, $this->mateo, ['team_id' => $team->id]);
    bulk($this, $this->laura, 'assign', [$queue], ['user_id' => $this->laura->publicId(), 'seen' => [$queue->publicId() => null]])->assertOk()
        ->assertJsonPath('done', 0)->assertJsonPath('skipped', [['reason' => 'taken', 'count' => 1]]);
});

it('«Deshacer» devuelve cada chat a como estaba, con lo que se borra al cerrar', function () {
    $a = bulkChat($this, $this->laura, ['first_response_seconds' => 40, 'ai_routed_at' => now()->subHour()]);
    $b = bulkChat($this, null, ['status' => 'pending', 'unread_count' => 0]);
    $note = ($this->in)(fn () => app(UpdateConversation::class)->note($a, 'Ofrécele envío gratis', $this->owner->id, true));
    $before = [bulkRow($a), bulkRow($b)];
    $token = bulk($this, $this->owner, 'close', [$a, $b])->assertOk()->json('undo');
    expect(($this->in)(fn () => $note->refresh()->ai_cleared_at))->not->toBeNull();
    $this->travel(5)->seconds();
    bulkUndo($this, $this->owner, $token)->assertOk()->assertJson(['undone' => 2, 'kept' => 0]);
    expect([bulkRow($a), bulkRow($b)])->toBe($before)->and(($this->in)(fn () => $note->refresh()->ai_cleared_at))->toBeNull();

    // La segunda vez dice lo mismo y no hace nada más.
    $story = bulkStory($this, $a);
    bulkUndo($this, $this->owner, $token)->assertOk()->assertJson(['undone' => 2, 'kept' => 0]);
    expect(bulkStory($this, $a))->toBe($story);
});

it('«Deshacer» también con la persona, el equipo, las etiquetas, lo pospuesto y lo leído', function () {
    $team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->mateo->id], 'method' => 'round_robin']));
    $c = bulkChat($this, $this->laura, ['labels' => ['VIP'], 'team_id' => $team->id]);
    $before = bulkRow($c);
    $try = function (string $action, array $with) use ($c, $before) {
        $token = bulk($this, $this->owner, $action, [$c], $with)->assertOk()->assertJsonPath('done', 1)->json('undo');
        expect(bulkRow($c))->not->toBe($before);
        bulkUndo($this, $this->owner, $token)->assertOk()->assertJson(['undone' => 1, 'kept' => 0]);
        expect(bulkRow($c))->toBe($before);
    };
    $try('assign', ['user_id' => $this->owner->publicId()]);
    $try('labels', ['labels_add' => ['Demorado'], 'labels_remove' => ['VIP']]);
    $try('snooze', ['preset' => 'in_1h']);
    expect(($this->in)(fn () => InboxReminder::query()->where('status', 'pending')->count()))->toBe(0);
    DB::table('conversations')->where('id', $c->id)->update(['assignee_id' => null]);
    $before = bulkRow($c);
    $token = bulk($this, $this->owner, 'read', [$c])->assertOk()->json('undo');
    bulkUndo($this, $this->owner, $token)->assertOk()->assertJson(['undone' => 1]);
    expect(bulkRow($c))->toBe($before);
});

it('«Deshacer» no pisa lo que alguien cambió después y dice cuántos fueron', function () {
    $answered = bulkChat($this);
    $moved = bulkChat($this);
    $still = bulkChat($this);
    $token = bulk($this, $this->owner, 'assign', [$answered, $moved, $still], ['user_id' => $this->laura->publicId()])->assertOk()->json('undo');
    ($this->in)(fn () => ConversationEvent::record($this->ws->id, $answered->id, 'message', $this->laura->id)); // Laura ya respondió uno
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$moved->publicId()}/assign", ['user_id' => $this->mateo->publicId()])->assertOk();
    bulkUndo($this, $this->owner, $token)->assertOk()->assertJson(['undone' => 1, 'kept' => 2]);
    expect(array_map(fn ($c) => bulkRow($c)['assignee_id'], [$answered, $moved, $still]))->toBe([$this->laura->id, $this->mateo->id, null])
        ->and(bulkNotices($this, $this->laura)[1][1])->toBe('Marta deshizo el cambio: 1 chat ya no está contigo');
});

it('«Deshacer» es de quien lo hizo y dura dos minutos', function () {
    $c = bulkChat($this);
    $token = bulk($this, $this->owner, 'close', [$c])->assertOk()->json('undo');
    bulkUndo($this, $this->laura, $token)->assertStatus(409);
    expect(bulkRow($c)['status'])->toBe('closed');
    $this->travel(3)->minutes();
    bulkUndo($this, $this->owner, $token)->assertStatus(409)->assertJsonPath('message', 'Ya no se puede deshacer: pasaron más de 2 minutos. Cámbialos a mano.');
    expect(bulkRow($c)['status'])->toBe('closed');
});

it('dos toques seguidos no hacen el trabajo dos veces y responden lo mismo', function () {
    $chats = [bulkChat($this), bulkChat($this)];
    $key = (string) Str::uuid();
    $first = bulk($this, $this->owner, 'close', $chats, ['key' => $key])->assertOk()->json();
    $again = bulk($this, $this->owner, 'close', $chats, ['key' => $key])->assertOk()->json();
    expect($again)->toBe($first)->and($first['done'])->toBe(2)->and(bulkStory($this, $chats[0]))->toHaveCount(1);
});

it('hasta 50 a la vez, sin repetidos ni ids que no son de un chat', function () {
    $c = bulkChat($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/bulk", ['action' => 'close', 'conversations' => []])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("{$this->api}/bulk", ['action' => 'close', 'conversations' => array_fill(0, 51, $c->publicId())])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("{$this->api}/bulk", ['action' => 'nada', 'conversations' => [$c->publicId()]])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("{$this->api}/bulk", ['action' => 'close', 'conversations' => [$c->publicId(), $c->publicId(), 'cnv_nada']])->assertOk()
        ->assertJsonPath('done', 1)->assertJsonPath('skipped', [['reason' => 'gone', 'count' => 1]]);
});

/** El negocio pide (o no) decir cómo terminó cada chat al cerrarlo. */
function bulkAsks($test, string $mode): void
{
    $test->actingAs($test->owner)->putJson("{$test->api}/outcomes", ['mode' => $mode])->assertOk();
}

/** Cómo terminó la vez pasada, hace tres días. */
function bulkEnded(Conversation $c, string $outcome, User $by): void
{
    DB::table('conversations')->where('id', $c->id)->update(['outcome' => $outcome, 'outcome_at' => now()->subDays(3), 'outcome_by' => $by->id]);
}

/** @return array{0: string|null, 1: string|null, 2: string|null} cómo terminó, cuándo y quién lo cerró */
function bulkOutcome(Conversation $c): array
{
    $row = bulkRow($c);

    return [$row['outcome'], $row['outcome_at'], $row['outcome_by']];
}

it('cerrar varios diciendo cómo terminaron lo deja en todos, también en su historia y en las cifras', function () {
    [$a, $b] = [bulkChat($this, $this->laura), bulkChat($this, $this->laura, [], 'Beto')];
    $closed = bulkChat($this, null, ['status' => 'closed'], 'Caro');
    bulkEnded($closed, 'sold', $this->mateo);
    $before = bulkOutcome($closed);
    bulk($this, $this->laura, 'close', [$a, $b], ['outcome' => 'resolved'])->assertOk()->assertJsonPath('done', 2);
    bulk($this, $this->owner, 'close', [$closed], ['outcome' => 'resolved'])->assertOk()->assertJsonPath('done', 0);
    foreach ([$a, $b] as $c) {
        expect(bulkOutcome($c))->toBe(['resolved', now()->format('Y-m-d H:i:s'), $this->laura->id])->and(last(bulkStory($this, $c))[2])->toMatchArray(['to' => 'closed', 'outcome' => 'resolved']);
    }
    // El que ya estaba cerrado conserva el suyo.
    expect(bulkOutcome($closed))->toBe($before);
    $stats = $this->actingAs($this->owner)->getJson("{$this->api}/outcomes/stats")->assertOk()->json();
    expect(json_encode($stats))->toContain('resolved');
    // Uno que ya no está en la lista no cierra ninguno.
    $c = bulkChat($this, null, [], 'Dora');
    bulk($this, $this->owner, 'close', [$c], ['outcome' => 'regalado'])->assertUnprocessable()->assertJsonValidationErrors('outcome');
    expect(bulkRow($c)['status'])->toBe('open');
});

it('si el negocio lo pide, no se cierran varios sin decirlo, menos los que no cuentan', function () {
    bulkAsks($this, 'required');
    $mother = bulkChat($this, null, [], 'Mamá');
    DB::table('contacts')->where('id', $mother->contact_id)->update(['relationship' => 'personal']);
    $ana = bulkChat($this);
    bulk($this, $this->owner, 'close', [$mother, $ana])->assertUnprocessable()->assertJsonPath('errors.outcome.0', 'Elige cómo terminó el chat para cerrarlo.');
    expect(bulkRow($ana)['status'])->toBe('open')->and(bulkRow($mother)['status'])->toBe('open');
    // Ninguno de los elegidos cuenta: ni el de la familia ni el que ya estaba cerrado.
    $closed = bulkChat($this, null, ['status' => 'closed'], 'Caro');
    bulk($this, $this->owner, 'close', [$mother, $closed])->assertOk()->assertJsonPath('done', 1);
    expect(bulkOutcome($mother))->toBe([null, null, null]);

    // Juntos y con resultado: queda en el del cliente y el personal sigue sin contar.
    DB::table('conversations')->where('id', $mother->id)->update(['status' => 'open']);
    bulk($this, $this->owner, 'close', [$mother, $ana], ['outcome' => 'sold'])->assertOk()->assertJsonPath('done', 2);
    expect(bulkOutcome($mother))->toBe([null, null, null])->and(bulkOutcome($ana)[0])->toBe('sold');
});

it('«Deshacer» un cierre devuelve el resultado de antes, menos si alguien ya lo corrigió', function () {
    $again = bulkChat($this, $this->laura);
    bulkEnded($again, 'quoted', $this->mateo);
    $first = bulkChat($this, $this->laura, [], 'Beto');
    $before = [bulkRow($again), bulkRow($first)];
    $token = bulk($this, $this->owner, 'close', [$again, $first], ['outcome' => 'sold'])->assertOk()->json('undo');
    expect(array_map(fn ($c) => bulkOutcome($c)[0], [$again, $first]))->toBe(['sold', 'sold']);
    $this->travel(5)->seconds();
    bulkUndo($this, $this->owner, $token)->assertOk()->assertJson(['undone' => 2, 'kept' => 0]);
    expect([bulkRow($again), bulkRow($first)])->toBe($before);

    // Laura corrige el suyo antes de que Marta lo deshaga: se queda como lo dejó ella.
    $token = bulk($this, $this->owner, 'close', [$again, $first], ['outcome' => 'sold'])->assertOk()->json('undo');
    $this->travel(5)->seconds();
    $this->actingAs($this->laura)->patchJson("{$this->api}/conversations/{$again->publicId()}", ['outcome' => 'resolved'])->assertOk();
    bulkUndo($this, $this->owner, $token)->assertOk()->assertJson(['undone' => 1, 'kept' => 1]);
    expect(bulkRow($again)['status'])->toBe('closed')->and(bulkOutcome($again)[0])->toBe('resolved')->and(bulkRow($first))->toBe($before[1]);
});

it('«Deshacer» el cierre de uno que la IA pasó lo deja esperando a una persona desde cuando era', function () {
    $c = bulkChat($this, $this->laura, ['ai_mode' => 'auto', 'ai_hold' => 'handoff', 'handoff_reason' => 'asked_human', 'person_since' => now()->subMinutes(45), 'awaiting_since' => now()->subMinutes(5)]);
    $before = bulkRow($c);
    $token = bulk($this, $this->owner, 'close', [$c])->assertOk()->json('undo');
    $this->travel(5)->seconds();
    bulkUndo($this, $this->owner, $token)->assertOk()->assertJson(['undone' => 1]);
    expect(bulkRow($c))->toBe($before)->and(($this->in)(fn () => WaitingChats::clock($c->refresh())?->toDateTimeString()))->toBe($before['person_since']);
});
