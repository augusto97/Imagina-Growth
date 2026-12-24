<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Models\QueueWatch;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Actions\ReleaseMember;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Avísame» de la pestaña «Ahora» (0.88.0, docs/diseno/equipo-en-orden.md §5): apagado de fábrica, de cada quien, con la misma cifra de
 * la lista, solo en el horario de atención y como mucho una vez por hora.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')); // martes
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->marta = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    $this->push = FakePushNotifier::install();
});

function watchChats($test, int $many, int $minutes): void
{
    ($test->in)(function () use ($test, $many, $minutes) {
        foreach (range(1, $many) as $i) {
            $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Ana', 'country' => 'CO']);
            Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'status' => 'open', 'ai_mode' => 'off',
                'awaiting_since' => now()->subMinutes($minutes), 'last_inbound_at' => now()->subMinutes($minutes), 'last_message_at' => now()->subMinutes($minutes)]);
        }
    });
}

function watchNotices($test): array
{
    return ($test->in)(fn () => Notice::query()->where('kind', 'conversation.queue_waiting')->orderBy('id')->get()->map(fn (Notice $n) => [$n->user_id, $n->title, $n->body])->all());
}

it('viene apagado; al prenderlo avisa a esa persona, con el mismo número de la lista y un enlace a «Ahora»', function () {
    app(InboxPresence::class)->heartbeat($this->ws->id, $this->laura->id, true);
    watchChats($this, 4, 42);
    watchChats($this, 3, 10);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/now")->assertOk()->json('data.watch'))->toBe(['on' => false, 'chats' => 5, 'minutes' => 15]);
    $this->artisan('igr:inbox:queue-watch')->assertSuccessful();
    expect(watchNotices($this))->toBe([]);

    // Cuatro llevan más de 15 minutos: con 5 no avisa, con 4 sí.
    $this->actingAs($this->owner)->putJson("{$this->api}/now/watch", ['on' => true])->assertOk()->assertExactJson(['data' => ['on' => true, 'chats' => 5, 'minutes' => 15]]);
    $this->artisan('igr:inbox:queue-watch')->assertSuccessful();
    expect(watchNotices($this))->toBe([]);
    $this->actingAs($this->owner)->putJson("{$this->api}/now/watch", ['on' => true, 'chats' => 4, 'minutes' => 15])->assertOk();
    $this->artisan('igr:inbox:queue-watch')->assertSuccessful();
    expect(watchNotices($this))->toBe([[$this->owner->id, '4 clientes llevan más de 15 minutos esperando', 'El que más lleva, 42 minutos.']])
        ->and(count($this->actingAs($this->owner)->getJson("{$this->api}/conversations?view=needs_person&waited=15")->json('data')))->toBe(4)
        ->and($this->push->sent)->toHaveCount(1)
        ->and($this->push->sent[0])->toMatchArray(['user' => $this->owner->id, 'url' => "/w/{$this->ws->publicId()}/bandeja?tab=ahora"])
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/now")->json('data.watch'))->toBe(['on' => true, 'chats' => 4, 'minutes' => 15]);
});

it('como mucho uno por hora, aunque se cambie el número, y si nadie está lo dice', function () {
    watchChats($this, 2, 80);
    $set = fn (int $chats, int $minutes = 60) => $this->actingAs($this->owner)->putJson("{$this->api}/now/watch", ['on' => true, 'chats' => $chats, 'minutes' => $minutes])->assertOk();
    $set(2);
    $this->artisan('igr:inbox:queue-watch');
    expect(watchNotices($this))->toBe([[$this->owner->id, '2 clientes llevan más de 1 hora esperando', 'El que más lleva, 1 h 20 min. Nadie de tu equipo está disponible.']]);
    $set(1, 15);
    foreach (range(1, 11) as $_) {
        $this->travel(5)->minutes();
        $this->artisan('igr:inbox:queue-watch');
    }
    expect(watchNotices($this))->toHaveCount(1);
    $this->travel(5)->minutes(); // una hora después
    $this->artisan('igr:inbox:queue-watch');
    expect(watchNotices($this))->toHaveCount(2)->and(watchNotices($this)[1][1])->toBe('2 clientes llevan más de 15 minutos esperando');
});

it('no avisa fuera del horario de atención ni un festivo', function (string $when, int $notices) {
    $this->travelTo(CarbonImmutable::parse($when, 'America/Bogota'));
    watchChats($this, 1, 30);
    $this->actingAs($this->owner)->putJson("{$this->api}/now/watch", ['on' => true, 'chats' => 1])->assertOk();
    $this->artisan('igr:inbox:queue-watch');
    expect(watchNotices($this))->toHaveCount($notices);
})->with([
    'un martes a las 10' => ['2026-11-17 10:00:00', 1],
    'a las 9 de la noche' => ['2026-11-17 21:00:00', 0],
    'un domingo' => ['2026-11-15 10:00:00', 0],
    'el 25 de diciembre' => ['2026-12-25 10:00:00', 0],
]);

it('es de cada quien: quien no ve todos los chats no lo puede prender, y quien deja de verlos o sale del equipo deja de recibirlo', function () {
    watchChats($this, 1, 30);
    $this->actingAs($this->laura)->putJson("{$this->api}/now/watch", ['on' => true])->assertForbidden();
    $this->actingAs($this->marta)->putJson("{$this->api}/now/watch", ['on' => true, 'chats' => 1])->assertOk();
    $this->actingAs($this->owner)->putJson("{$this->api}/now/watch", ['on' => true, 'chats' => 1])->assertOk();
    // Marta pasa a ser asesora: no le llega y se le quita.
    $this->ws->users()->updateExistingPivot($this->marta->id, ['role' => WorkspaceRole::Agent->value]);
    $this->artisan('igr:inbox:queue-watch');
    expect(array_column(watchNotices($this), 0))->toBe([$this->owner->id])
        ->and(DB::table('inbox_queue_watches')->pluck('user_id')->all())->toBe([$this->owner->id]);
    $this->actingAs($this->owner)->putJson("{$this->api}/now/watch", ['on' => false])->assertOk()->assertJsonPath('data.on', false);
    expect(DB::table('inbox_queue_watches')->count())->toBe(0);

    ($this->in)(fn () => QueueWatch::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id]));
    app(ReleaseMember::class)->handle($this->ws, $this->owner);
    expect(DB::table('inbox_queue_watches')->count())->toBe(0);
});

it('los números tienen que ser razonables', function (array $body) {
    $this->actingAs($this->owner)->putJson("{$this->api}/now/watch", $body)->assertUnprocessable();
})->with([[['on' => true, 'chats' => 0]], [['on' => true, 'chats' => 101]], [['on' => true, 'minutes' => 4]], [['on' => true, 'minutes' => 241]], [['chats' => 5]]]);
