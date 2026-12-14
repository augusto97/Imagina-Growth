<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * La bandeja por páginas (0.26.1, E1 y E2): la lista de chats y los mensajes de un chat se piden con el cursor
 * `{fecha}|{id}`, sin perder ni repetir lo que cae en el mismo segundo.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->now = CarbonImmutable::parse('2026-12-10 10:00:00', 'UTC');
    $this->travelTo($this->now);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

/**
 * `$n` chats abiertos; los primeros `$sameSecond` comparten la fecha del último mensaje.
 *
 * @return list<string>
 */
function pagedChats($test, int $n, int $sameSecond): array
{
    return ($test->in)(function () use ($test, $n, $sameSecond): array {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Cliente '.$i, 'country' => 'CO']);
            $at = $i < $sameSecond ? $test->now->subMinutes(5) : $test->now->subMinutes(10 + $i);
            $ids[] = Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id,
                'status' => 'open', 'last_message_at' => $at])->publicId();
        }

        return $ids;
    });
}

it('la lista llega por páginas sin perder ni repetir los chats del mismo segundo', function () {
    $all = pagedChats($this, 37, 34);
    $first = $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->assertJsonCount(30, 'data');
    $next = $first->json('next_before');
    expect($next)->toBeString()->toContain('|cnv_')
        // Los conteos son de toda la bandeja, no de la página.
        ->and($first->json('counts.unassigned'))->toBe(37);

    // Las páginas siguientes solo traen los chats (rendimiento): la SPA se queda con los conteos, los números, los
    // agentes y los equipos de la primera (`mergeListPages`), así «Ver más» no los vuelve a calcular.
    $second = $this->actingAs($this->owner)->getJson("{$this->api}/conversations?before=".urlencode($next))->assertOk()->assertJsonCount(7, 'data');
    expect($second->json('next_before'))->toBeNull()
        ->and(array_keys($second->json()))->toEqualCanonicalizing(['data', 'next_before']);

    $seen = array_merge(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id'));
    expect($seen)->toHaveCount(37)->and(array_unique($seen))->toHaveCount(37)
        ->and(collect($seen)->sort()->values()->all())->toBe(collect($all)->sort()->values()->all());
});

it('la lista acepta todavía una fecha sola y no se rompe con un cursor que no entiende', function () {
    pagedChats($this, 3, 0);
    // Una fecha sola (lo que mandaba la SPA hasta la 0.26.0): lo de antes de esa fecha.
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?before=".urlencode($this->now->subMinutes(11)->toIso8601String()))
        ->assertOk()->assertJsonCount(1, 'data');
    // Un cursor que no se entiende se ignora: la primera página, con sus conteos.
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?before=".urlencode('ayer|cnv_x'))->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonPath('counts.unassigned', 3);
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?before=".str_repeat('x', 81))->assertUnprocessable();
});

it('el cursor se lee y se escribe igual', function () {
    $at = CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC');
    $id = strtoupper((string) Str::ulid());
    $read = InboxCursor::decode(InboxCursor::encode($at, 'msg_'.$id), 'msg');
    expect($read['id'])->toBe($id)->and($read['at']?->equalTo($at))->toBeTrue()
        // En otra zona horaria es el mismo momento.
        ->and(InboxCursor::decode('2026-12-10T04:00:00-05:00|msg_'.$id, 'msg')['at']?->equalTo($at))->toBeTrue()
        ->and(InboxCursor::decode('|msg_'.$id, 'msg'))->toBe(['at' => null, 'id' => $id])
        ->and(InboxCursor::decode('2026-12-10T09:00:00+00:00|cnv_'.$id, 'msg'))->toBeNull()
        ->and(InboxCursor::decode('', 'msg'))->toBeNull();
});

/**
 * Un chat con `$n` mensajes; de a 4 comparten el segundo.
 *
 * @return array{0: Conversation, 1: list<string>} la conversación y los ids públicos en orden
 */
function longChat($test, int $n): array
{
    return ($test->in)(function () use ($test, $n): array {
        $c = Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->wa->id,
            'status' => 'open', 'last_message_at' => $test->now]);
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $when = $test->now->subMinutes($n)->addMinutes(intdiv($i, 4));
            $rows[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->wa->id,
                'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => $i % 2 === 0 ? 'in' : 'out', 'kind' => 'service', 'source_type' => 'inbox',
                'status' => $i % 2 === 0 ? 'received' : 'sent', 'payload' => Crypt::encryptString((string) json_encode(['text' => 'Mensaje '.$i])),
                'conversation_id' => $c->id, 'created_at' => $when, 'updated_at' => $when];
            usleep(1000); // ULID creciente: con la misma fecha va después el id mayor.
        }
        DB::table('messages')->insert($rows);

        return [$c, array_map(fn (array $r) => Message::ID_PREFIX.'_'.$r['id'], $rows)];
    });
}

it('«Ver mensajes anteriores» trae el chat completo por páginas, en orden y con las notas de cada tramo', function () {
    [$c, $ids] = longChat($this, 123);
    ($this->in)(function () use ($c) {
        // Una nota vieja (antes del primer mensaje cargado) y una reciente.
        foreach ([[$this->now->subMinutes(120), 'Nota vieja'], [$this->now->subMinute(), 'Nota nueva']] as [$at, $body]) {
            $n = ConversationNote::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $c->id, 'user_id' => $this->owner->id, 'body' => $body]);
            $n->forceFill(['created_at' => $at])->save();
        }
    });

    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk();
    expect($detail->json('messages'))->toHaveCount(50)->and($detail->json('has_more'))->toBeTrue()
        ->and(array_column($detail->json('messages'), 'id'))->toBe(array_slice($ids, -50))
        // El chat trae solo las notas de su tramo; la vieja llega con su página.
        ->and(array_column($detail->json('notes'), 'body'))->toBe(['Nota nueva']);

    $seen = array_column($detail->json('messages'), 'id');
    $notes = array_column($detail->json('notes'), 'body');
    $before = $detail->json('next_before');
    $pages = 0;
    while ($before !== null) {
        $page = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}/history?before=".urlencode($before))->assertOk();
        $seen = array_merge(array_column($page->json('messages'), 'id'), $seen);
        $notes = array_merge($notes, array_column($page->json('notes'), 'body'));
        $before = $page->json('next_before');
        expect($page->json('has_more'))->toBe($before !== null);
        $pages++;
    }
    expect($pages)->toBe(2)->and($seen)->toBe($ids)->and($notes)->toBe(['Nota nueva', 'Nota vieja']);
});

it('los mensajes anteriores respetan quién puede ver el chat', function () {
    [$c] = longChat($this, 60);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $before = urlencode((string) $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->json('next_before'));
    $this->actingAs($agent)->getJson("{$this->api}/conversations/{$c->publicId()}/history?before={$before}")->assertNotFound();
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}/history")->assertUnprocessable();
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}/history?before={$before}")->assertOk()->assertJsonCount(10, 'messages')
        ->assertJsonPath('has_more', false)->assertJsonPath('next_before', null);
});
