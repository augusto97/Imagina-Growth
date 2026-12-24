<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\SetInboxStatus;
use App\Domain\Inbox\Actions\TransferChats;
use App\Domain\Inbox\Jobs\MoveChats;
use App\Domain\Inbox\Models\ChatTransfer;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Realtime\InboxPeopleChanged;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Pasar sus chats a otra persona», «Repartir ahora» y «Deshacer» (0.88.0, docs/diseno/equipo-en-orden.md §5): por tandas, sin dejar
 * chats a medias, sin quitarle uno a quien ya lo tomó y con un solo aviso a cada quien.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')); // martes
    $this->owner->forceFill(['name' => 'Marta'])->save();
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->sofia = $this->addMember($this->ws, WorkspaceRole::Agent);
    foreach (['laura' => 'Laura', 'mateo' => 'Mateo', 'sofia' => 'Sofía'] as $k => $name) {
        $this->{$k}->forceFill(['name' => $name])->save();
    }
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
});

function passChat($test, ?User $owner, int $minutes = 20, array $with = [], bool $waits = true): Conversation
{
    return ($test->in)(function () use ($test, $owner, $minutes, $with, $waits) {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Ana', 'country' => 'CO']);

        return Conversation::query()->create($with + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'status' => 'open', 'ai_mode' => 'off',
            'assignee_id' => $owner?->id, 'awaiting_since' => $waits ? now()->subMinutes($minutes) : null, 'last_inbound_at' => now()->subMinutes($minutes), 'last_message_at' => now()->subMinutes($minutes)]);
    });
}

function passOnline($test, User ...$users): void
{
    foreach ($users as $user) {
        app(InboxPresence::class)->heartbeat($test->ws->id, $user->id, true);
    }
}

function passOut($test, User $user, string $status = 'lunch'): void
{
    ($test->in)(fn () => app(SetInboxStatus::class)->handle($test->ws->id, $user->id, $status, null, $user->id));
    Cache::put(RedisKey::for($test->ws->id, 'inbox:online:'.$user->id), 1, 120); // con el celular abierto
}

function passRouting($test, array $rules = [], array $routing = [], bool $auto = true): void
{
    $test->actingAs($test->owner)->putJson("{$test->api}/settings", ['auto_assign' => $auto, 'rules' => $rules,
        'routing' => array_replace(['method' => 'round_robin', 'max_open' => null, 'sticky' => false, 'reopen_offline' => false], $routing)])->assertOk();
}

/** Con quién quedó cada chat ahora. */
function passOwners($test, Conversation ...$chats): array
{
    return array_map(fn (Conversation $c) => DB::table('conversations')->where('id', $c->id)->value('assignee_id'), $chats);
}

function passGo($test, User $from, array $body = [])
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/now/people/{$from->publicId()}/hand-over", $body);
}

function passNotices($test, User $user): array
{
    return ($test->in)(fn () => Notice::query()->where('user_id', $user->id)->orderBy('id')->get(['kind', 'title', 'body', 'url'])->map(fn (Notice $n) => [$n->kind, $n->title, $n->body, $n->url])->all());
}

it('pasa los chats abiertos de una persona a otra: dice cuántos, con un solo aviso a cada quien y su línea en cada chat', function () {
    $push = FakePushNotifier::install();
    $chats = [passChat($this, $this->laura), passChat($this, $this->laura, 5), passChat($this, $this->laura, 60, [], false)];
    $snoozed = passChat($this, $this->laura, 20, ['status' => 'pending']);
    $closed = passChat($this, $this->laura, 20, ['status' => 'closed']);
    $family = passChat($this, $this->laura);
    DB::table('contacts')->where('id', $family->contact_id)->update(['relationship' => 'personal']);
    $other = passChat($this, $this->sofia);

    $data = passGo($this, $this->laura, ['to' => $this->mateo->publicId()])->assertOk()->json('data');
    expect($data)->toMatchArray(['status' => 'done', 'total' => 3, 'moved' => 3, 'unplaced' => 0, 'undone' => 0, 'can_undo' => true,
        'from' => ['id' => $this->laura->publicId(), 'name' => 'Laura'], 'to' => ['id' => $this->mateo->publicId(), 'name' => 'Mateo'], 'by' => ['id' => $this->owner->publicId(), 'name' => 'Marta']])
        ->and(passOwners($this, ...$chats))->toBe(array_fill(0, 3, $this->mateo->id))
        // Los que dejó en espera, los cerrados, los de familia y los de otros no se tocan.
        ->and(passOwners($this, $snoozed, $closed, $family, $other))->toBe([$this->laura->id, $this->laura->id, $this->laura->id, $this->sofia->id]);

    $ws = $this->ws->publicId();
    expect(passNotices($this, $this->mateo))->toBe([['conversation.assigned_many', 'Te pasaron 3 chats de Laura', '2 clientes esperan respuesta.', "/w/{$ws}/bandeja?vista=mios"]])
        ->and(passNotices($this, $this->laura))->toBe([['conversation.passed_on', 'Marta le pasó 3 de tus chats a Mateo', null, "/w/{$ws}/bandeja"]])
        ->and(passNotices($this, $this->owner))->toBe([])
        ->and(collect($push->sent)->where('user', $this->mateo->id)->count())->toBe(1);
    $event = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $chats[0]->id)->sole());
    expect($event->kind)->toBe('assigned')->and($event->actor)->toBe($this->owner->id)->and($event->data)->toBe(['user' => $this->mateo->publicId()]);
    $audit = AuditLog::query()->where('action', 'inbox.chats_transferred')->sole();
    expect($audit->user_id)->toBe($this->owner->id)->and($audit->changes)->toMatchArray(['count' => 3]);

    // «Ahora» lo muestra unos minutos a todos los que la ven.
    $now = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/now")->assertOk()->json('data.transfers');
    expect($now())->toHaveCount(1)->and($now()[0])->toMatchArray(['id' => $data['id'], 'moved' => 3, 'can_undo' => true]);
    $this->travel(11)->minutes();
    expect($now())->toBe([]);
});

it('solo los que esperan, o entre quienes están disponibles y tienen cupo', function () {
    $waits = passChat($this, $this->laura);
    $answered = passChat($this, $this->laura, 60, [], false);
    passGo($this, $this->laura, ['to' => $this->mateo->publicId(), 'only' => 'waiting'])->assertOk()->assertJsonPath('data.moved', 1);
    expect(passOwners($this, $waits, $answered))->toBe([$this->mateo->id, $this->laura->id]);

    // Entre los demás: Laura no se los vuelve a quedar aunque esté, Sofía está en el almuerzo y Mateo tiene cupo para uno más.
    passRouting($this, [], ['max_open' => 2]);
    passOnline($this, $this->laura, $this->mateo);
    passOut($this, $this->sofia);
    $more = [$answered, passChat($this, $this->laura), passChat($this, $this->laura, 90)];
    $data = passGo($this, $this->laura)->assertOk()->json('data');
    expect($data)->toMatchArray(['total' => 3, 'moved' => 1, 'unplaced' => 2, 'to' => null])
        // Primero el que más lleva esperando.
        ->and(passOwners($this, ...$more))->toBe([$this->laura->id, $this->laura->id, $this->mateo->id])
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $more[2]->id)->sole())->data)->toBe(['user' => $this->mateo->publicId(), 'via' => 'shared'])
        // Y la historia del chat dice que fue al repartirlos.
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$more[2]->publicId()}")->assertOk()->json('events.0.data'))->toBe(['user' => 'Mateo', 'via' => 'shared']);
});

it('dice en palabras por qué no se puede: nadie más está, todos llegaron al tope, esa persona no atiende o no hay chats', function () {
    passChat($this, $this->laura);
    $error = fn (array $body, string $field, ?User $from = null): string => (string) passGo($this, $from ?? $this->laura, $body)->assertUnprocessable()->json("errors.{$field}.0");
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);

    expect($error(['to' => $this->laura->publicId()], 'to'))->toBe('Elige a otra persona que atienda los chats de este negocio.')
        ->and($error(['to' => $viewer->publicId()], 'to'))->toBe('Elige a otra persona que atienda los chats de este negocio.')
        ->and($error([], 'to'))->toBe('Nadie más está disponible ahora. Elige a una persona o espera a que alguien vuelva.')
        ->and($error(['to' => $this->mateo->publicId()], 'chats', $this->sofia))->toBe('No tiene chats abiertos para pasar.');
    passOnline($this, $this->mateo);
    passRouting($this, [], ['max_open' => 1]);
    passChat($this, $this->mateo);
    expect($error([], 'to'))->toBe('Quienes están disponibles ya tienen 1 chat, el tope por persona. Súbelo en Ajustes o elige a una persona.');
    // Elegir a alguien a propósito sí pasa del tope.
    passGo($this, $this->laura, ['to' => $this->mateo->publicId()])->assertOk()->assertJsonPath('data.moved', 1);
    // Un asesor no los puede pasar.
    $this->actingAs($this->laura)->postJson("{$this->api}/now/people/{$this->mateo->publicId()}/hand-over", ['to' => $this->laura->publicId()])->assertForbidden();
    $this->actingAs($this->laura)->postJson("{$this->api}/now/share")->assertForbidden();
});

it('muchos chats van por tandas: la primera al instante, las demás en la cola, y repetir una no mueve nada dos veces', function () {
    Queue::fake([MoveChats::class]);
    Event::fake([InboxPeopleChanged::class]);
    $chats = array_map(fn (int $i) => passChat($this, $this->laura, 200 - $i), range(1, 120));

    $data = passGo($this, $this->laura, ['to' => $this->mateo->publicId()])->assertAccepted()->json('data');
    expect($data)->toMatchArray(['status' => 'running', 'total' => 120, 'position' => 50, 'moved' => 50, 'can_undo' => false])
        ->and(array_count_values(passOwners($this, ...$chats)))->toBe([$this->mateo->id => 50, $this->laura->id => 70])
        ->and(array_unique(passOwners($this, ...array_slice($chats, 0, 50))))->toBe([$this->mateo->id]);   // los que más llevaban
    Queue::assertPushed(MoveChats::class, 1);
    // Mientras tanto nadie más los mueve, y un chat que tomó Sofía o que se cerró no se le quita a nadie.
    passGo($this, $this->laura, ['to' => $this->sofia->publicId()])->assertUnprocessable()->assertJsonPath('errors.chats.0', 'Esos chats ya se están moviendo. Espera un momento.');
    DB::table('conversations')->where('id', $chats[60]->id)->update(['assignee_id' => $this->sofia->id]);
    DB::table('conversations')->where('id', $chats[61]->id)->update(['status' => 'closed']);

    $id = ChatTransfer::query()->withoutGlobalScopes()->sole()->id;
    $run = fn () => ($this->in)(fn () => (new MoveChats($this->ws->id, $id))->handle(app(TransferChats::class)));
    $run();
    $row = fn () => ChatTransfer::query()->withoutGlobalScopes()->sole();
    expect($row())->status->toBe('running')->position->toBe(100)->moved_count->toBe(98);
    expect(passNotices($this, $this->mateo))->toBe([]);
    $stale = $row();
    $run();
    expect($row())->status->toBe('done')->position->toBe(120)->moved_count->toBe(118);
    // Repetida, o por otro proceso que se quedó con la copia de antes: no pasa nada.
    $run();
    ($this->in)(fn () => app(TransferChats::class)->advance($stale));
    expect($row())->moved_count->toBe(118)->and(passNotices($this, $this->mateo))->toHaveCount(1)
        ->and(passNotices($this, $this->mateo)[0][1])->toBe('Te pasaron 118 chats de Laura')
        ->and(passOwners($this, $chats[60], $chats[61]))->toBe([$this->sofia->id, $this->laura->id])
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'assigned')->count()))->toBe(118);
    Event::assertDispatched(InboxPeopleChanged::class);
});

it('si una tanda falla no deja chats a medias: los que faltaban siguen con quien los tenía y se dice', function () {
    $chats = array_map(fn (int $i) => passChat($this, $this->laura, 200 - $i), range(1, 70));
    Queue::fake([MoveChats::class]);
    passGo($this, $this->laura, ['to' => $this->mateo->publicId()])->assertAccepted();
    // El segundo chat de la tanda que sigue revienta: no queda ni el primero.
    $broken = $chats[51]->id;
    ConversationEvent::creating(function (ConversationEvent $event) use (&$broken): void {
        if ($event->conversation_id === $broken) {
            throw new RuntimeException('se cayó la base de datos');
        }
    });
    $job = new MoveChats($this->ws->id, ChatTransfer::query()->withoutGlobalScopes()->sole()->id);
    expect(fn () => ($this->in)(fn () => $job->handle(app(TransferChats::class))))->toThrow(RuntimeException::class)
        ->and(array_count_values(passOwners($this, ...$chats)))->toBe([$this->mateo->id => 50, $this->laura->id => 20])
        ->and(ChatTransfer::query()->withoutGlobalScopes()->sole()->position)->toBe(50);
    $job->failed(null);
    $broken = null;
    expect(ChatTransfer::query()->withoutGlobalScopes()->sole())->status->toBe('failed')->moved_count->toBe(50)
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/now")->json('data.transfers.0'))->toMatchArray(['status' => 'failed', 'moved' => 50, 'total' => 70, 'can_undo' => true])
        ->and(passNotices($this, $this->mateo)[0][1])->toBe('Te pasaron 50 chats de Laura');
    // Lo que faltó se pasa otra vez.
    passGo($this, $this->laura, ['to' => $this->mateo->publicId()])->assertOk()->assertJsonPath('data.moved', 20);
});

it('si quien los recibe sale del equipo a mitad de camino, los demás se quedan donde estaban', function () {
    Queue::fake([MoveChats::class]);
    array_map(fn (int $i) => passChat($this, $this->laura, 200 - $i), range(1, 55));
    passGo($this, $this->laura, ['to' => $this->mateo->publicId()])->assertAccepted();
    $this->ws->users()->updateExistingPivot($this->mateo->id, ['role' => WorkspaceRole::Viewer->value]);
    $id = ChatTransfer::query()->withoutGlobalScopes()->sole()->id;
    ($this->in)(fn () => (new MoveChats($this->ws->id, $id))->handle(app(TransferChats::class)));
    expect(ChatTransfer::query()->withoutGlobalScopes()->sole())->status->toBe('failed')->moved_count->toBe(50)
        ->and(DB::table('conversations')->where('assignee_id', $this->laura->id)->count())->toBe(5);
});

it('«Repartir ahora» reparte los que esperan sin dueño con las reglas de siempre, también con el reparto apagado', function () {
    $ventas = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->sofia->id], 'method' => 'round_robin']));
    passRouting($this, [['when' => ['intent' => 'complaint'], 'to' => ['user' => $this->laura->publicId()]]], ['max_open' => 2], false);
    // Nadie está: se dice, y no se mueve nada.
    $lone = passChat($this, null);
    $this->actingAs($this->owner)->postJson("{$this->api}/now/share")->assertUnprocessable()->assertJsonPath('errors.to.0', 'Nadie está disponible ahora. Se pueden repartir cuando alguien vuelva.');
    $this->actingAs($this->owner)->postJson("{$this->api}/now/share", ['team' => $ventas->publicId()])->assertUnprocessable()->assertJsonPath('errors.to.0', 'Nadie de Ventas está disponible ahora. Se pueden repartir cuando alguien vuelva.');

    passOnline($this, $this->laura, $this->mateo, $this->sofia);
    passOut($this, $this->mateo, 'pause');
    $complaint = passChat($this, null, 30, ['intent' => 'complaint']);
    $queued = passChat($this, null, 40, ['team_id' => $ventas->id]);
    $ai = passChat($this, null, 5, ['ai_mode' => 'auto'], false);                 // lo atiende la IA: no espera a nadie
    $data = $this->actingAs($this->owner)->postJson("{$this->api}/now/share")->assertOk()->json('data');
    expect($data)->toMatchArray(['total' => 3, 'moved' => 3, 'from' => null, 'to' => null, 'team' => null])
        ->and(passOwners($this, $complaint, $queued))->toBe([$this->laura->id, $this->sofia->id])
        ->and(passOwners($this, $lone)[0])->toBeIn([$this->laura->id, $this->sofia->id])       // nunca Mateo: está en pausa
        ->and(passOwners($this, $ai))->toBe([null])
        ->and(passNotices($this, $this->mateo))->toBe([]);
    expect(collect([...passNotices($this, $this->laura), ...passNotices($this, $this->sofia)])->pluck(0)->unique()->all())->toBe(['conversation.assigned_many']);

    // Solo la cola de un equipo, y los que no caben se quedan esperando y se dice cuántos.
    DB::table('conversations')->update(['status' => 'closed']);
    $more = [passChat($this, null, 50, ['team_id' => $ventas->id]), passChat($this, null, 40, ['team_id' => $ventas->id]), passChat($this, null, 30, ['team_id' => $ventas->id]), passChat($this, null, 60)];
    $data = $this->actingAs($this->owner)->postJson("{$this->api}/now/share", ['team' => $ventas->publicId()])->assertOk()->json('data');
    expect($data)->toMatchArray(['total' => 3, 'moved' => 2, 'unplaced' => 1, 'team' => 'Ventas'])
        ->and(passOwners($this, ...$more))->toBe([$this->sofia->id, $this->sofia->id, null, null]);
    $this->actingAs($this->owner)->postJson("{$this->api}/now/share", ['team' => $ventas->publicId()])->assertUnprocessable();
});

it('deshacer devuelve los que nadie ha tocado y deja los que ya respondieron, cambiaron de dueño o se cerraron', function () {
    $chats = [passChat($this, $this->laura), passChat($this, $this->laura), passChat($this, $this->laura), passChat($this, $this->laura), passChat($this, $this->laura)];
    $id = passGo($this, $this->laura, ['to' => $this->mateo->publicId()])->assertOk()->json('data.id');
    ($this->in)(function () use ($chats) {
        ConversationEvent::record($this->ws->id, $chats[0]->id, 'message', $this->mateo->id, ['type' => 'text']);  // Mateo ya le respondió
        ConversationEvent::record($this->ws->id, $chats[1]->id, 'message', 'ai', ['type' => 'text']);              // lo respondió la IA: nadie lo tocó
        app(AssignConversation::class)->assign($chats[2]->fresh(), $this->sofia->id, $this->owner->id);
        $chats[3]->fresh()->forceFill(['status' => 'closed'])->save();
    });
    $data = $this->actingAs($this->owner)->postJson("{$this->api}/now/transfers/{$id}/undo")->assertOk()->json('data');
    expect($data)->toMatchArray(['status' => 'undone', 'moved' => 5, 'undone' => 2, 'can_undo' => false])
        ->and(passOwners($this, ...$chats))->toBe([$this->mateo->id, $this->laura->id, $this->sofia->id, $this->mateo->id, $this->laura->id])
        ->and(array_column(passNotices($this, $this->mateo), 1))->toBe(['Te pasaron 5 chats de Laura', 'Marta deshizo el cambio: los chats volvieron a Laura'])
        ->and(array_column(passNotices($this, $this->laura), 1))->toBe(['Marta le pasó 5 de tus chats a Mateo', '2 de tus chats volvieron a ti'])
        ->and(AuditLog::query()->where('action', 'inbox.chats_returned')->sole()->changes)->toMatchArray(['count' => 2]);
    // Dos veces no.
    $this->actingAs($this->owner)->postJson("{$this->api}/now/transfers/{$id}/undo")->assertUnprocessable()->assertJsonPath('errors.transfer.0', 'Ya se deshizo.');
});

it('deshacer un reparto los deja otra vez sin dueño, y si quien los tenía ya no atiende también; pasados diez minutos ya no se puede', function () {
    passOnline($this, $this->mateo);
    $free = passChat($this, null);
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/now/share")->assertOk()->json('data.id');
    expect(passOwners($this, $free))->toBe([$this->mateo->id]);
    $this->actingAs($this->owner)->postJson("{$this->api}/now/transfers/{$id}/undo")->assertOk()->assertJsonPath('data.undone', 1);
    expect(passOwners($this, $free))->toBe([null]);

    $hers = passChat($this, $this->laura);
    $id = passGo($this, $this->laura, ['to' => $this->mateo->publicId()])->assertOk()->json('data.id');
    $this->ws->users()->updateExistingPivot($this->laura->id, ['role' => WorkspaceRole::Viewer->value]);
    $this->actingAs($this->owner)->postJson("{$this->api}/now/transfers/{$id}/undo")->assertOk();
    expect(passOwners($this, $hers))->toBe([null]);

    passChat($this, $this->sofia);
    $id = passGo($this, $this->sofia, ['to' => $this->mateo->publicId()])->assertOk()->json('data.id');
    $this->travel(11)->minutes();
    $this->actingAs($this->owner)->postJson("{$this->api}/now/transfers/{$id}/undo")->assertUnprocessable()
        ->assertJsonPath('errors.transfer.0', 'Ya no se puede deshacer: pasaron más de 10 minutos. Puedes volver a pasar los chats a mano.');
});

it('quien ya no atiende deja sus chats a la vista, y se pueden pasar', function () {
    $left = passChat($this, $this->laura);
    $this->ws->users()->updateExistingPivot($this->laura->id, ['role' => WorkspaceRole::Viewer->value]);
    passGo($this, $this->laura, ['to' => $this->mateo->publicId()])->assertOk()->assertJsonPath('data.moved', 1);
    expect(passOwners($this, $left))->toBe([$this->mateo->id]);
});

it('las listas de chats que se pasaron se borran a los 30 días', function () {
    passChat($this, $this->laura);
    passGo($this, $this->laura, ['to' => $this->mateo->publicId()])->assertOk();
    $this->travel(29)->days();
    $this->artisan('igr:retention:purge');
    expect(DB::table('inbox_transfers')->count())->toBe(1);
    $this->travel(2)->days();
    $this->artisan('igr:retention:purge');
    expect(DB::table('inbox_transfers')->count())->toBe(0);
});
