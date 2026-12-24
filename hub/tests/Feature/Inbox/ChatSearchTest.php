<?php

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Search\ChatSearch;
use App\Domain\Inbox\Search\ChatStretch;
use App\Domain\Inbox\Search\SearchTerm;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * «Buscar en este chat» (0.88.0, docs/diseno/equipo-en-orden.md §8.3): `ChatSearch` dice qué mensajes y notas lo tienen y `ChatStretch`
 * lleva de una vez a uno viejo, sin cargar todo lo que hay en medio.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    Str::createUlidsUsing(fn () => new Ulid(Ulid::generate(CarbonImmutable::now())));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id,
        'status' => 'open', 'opened_at' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addHours(24)]));
    $this->url = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}";
    // Un mensaje de hace tantos minutos.
    $this->say = function (int $minutes, array|string $payload, string $direction = 'in', ?Conversation $chat = null): string {
        $id = (string) Str::ulid();
        $at = now()->subMinutes($minutes)->toDateTimeString();
        $payload = is_string($payload) ? ['type' => 'text', 'text' => $payload] : $payload;
        DB::table('messages')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'conversation_id' => ($chat ?? $this->chat)->id, 'channel_account_id' => $this->wa->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.Str::random(12), 'idempotency_key' => 'cst:'.$id, 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
            'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => Crypt::encryptString((string) json_encode($payload)), 'queued_at' => $at, 'created_at' => $at, 'updated_at' => $at]);

        return Message::ID_PREFIX.'_'.$id;
    };
    $this->note = fn (int $minutes, string $body, ?string $by = null): string => ($this->in)(function () use ($minutes, $body, $by) {
        $note = ConversationNote::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'user_id' => $by, 'body' => $body]);
        $note->forceFill(['created_at' => now()->subMinutes($minutes)])->save();

        return $note->publicId();
    });
    $this->search = fn (string $q, ?string $before = null) => $this->actingAs($this->owner)->postJson($this->url.'/search', ['q' => $q] + ($before !== null ? ['before' => $before] : []));
});

afterEach(fn () => Str::createUlidsNormally());

it('encuentra en los mensajes, las notas, los nombres de los archivos y lo que se entendió de audios y fotos, de lo más nuevo a lo más viejo', function () {
    $audio = ($this->say)(90, ['type' => 'audio', 'transcript' => ['status' => 'done', 'text' => 'La pieza de los niños la quiero en azul celeste']]);
    $file = ($this->say)(80, ['type' => 'document', 'media' => ['filename' => 'Lista de precios Celeste.pdf']], 'out');
    $note = ($this->note)(70, 'Ojo: el CELESTE se demora ocho días', $this->owner->id);
    $photo = ($this->say)(60, ['type' => 'image', 'text' => 'Así', 'vision' => ['status' => 'done', 'kind' => 'other', 'description' => 'Una pared celeste con humedad.']]);
    ($this->say)(50, '¿Y el blanco hueso?');
    $text = ($this->say)(40, 'Celeste, de una', 'out');
    $ai = ($this->note)(30, 'El cliente prefiere celeste');

    $response = ($this->search)('celeste')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($response->json('data'))->toBe(['hits' => [$ai, $text, $photo, $note, $file, $audio], 'until' => null, 'next' => null]);
});

it('no importan las tildes, las mayúsculas ni los puntos de los números, y con varias palabras tienen que estar todas', function () {
    $price = ($this->say)(30, 'La tipo 2 está en $ 45.000 el galón.', 'out');
    $phone = ($this->say)(20, 'Mi otro número es 300 123 4567');
    ($this->say)(10, 'Hola, ¿ya salió?');

    expect(($this->search)('GALON')->json('data.hits'))->toBe([$price])
        ->and(($this->search)('45000')->json('data.hits'))->toBe([$price])
        ->and(($this->search)('$45.000')->json('data.hits'))->toBe([$price])
        ->and(($this->search)('galón tipo')->json('data.hits'))->toBe([$price])
        ->and(($this->search)('galón azul')->json('data.hits'))->toBe([])
        ->and(($this->search)('3001234567')->json('data.hits'))->toBe([$phone])
        // Una palabra corta cuenta al empezar otra: «la» no sale en «Hola».
        ->and(($this->search)('la')->json('data.hits'))->toBe([$price])
        ->and(($this->search)('a')->json('data.hits'))->toBe([]);
});

it('también lo que se compartió sin ser texto: el comprobante, una ubicación, un contacto o un pedido del catálogo', function () {
    $receipt = ($this->say)(50, ['type' => 'image', 'vision' => ['status' => 'done', 'kind' => 'payment_receipt', 'description' => 'Un comprobante.', 'receipt' => ['amount' => '272000.00', 'reference' => 'M4471903', 'bank' => 'Bancolombia']]]);
    $place = ($this->say)(40, ['type' => 'location', 'location' => ['lat' => 4.6, 'lng' => -74.1, 'name' => 'Bodega norte', 'address' => 'Calle 80 # 12-34']]);
    $card = ($this->say)(30, ['type' => 'contacts', 'contacts' => [['name' => 'Pedro Maestro', 'phones' => ['+57 311 555 0101'], 'company' => 'Obras SAS']]]);
    $order = ($this->say)(20, ['type' => 'order', 'order' => ['items' => [['id' => 'A1', 'qty' => 2, 'name' => 'Rodillo antigota']]]]);

    expect(($this->search)('m4471903')->json('data.hits'))->toBe([$receipt])
        ->and(($this->search)('272.000')->json('data.hits'))->toBe([$receipt])
        ->and(($this->search)('bodega')->json('data.hits'))->toBe([$place])
        ->and(($this->search)('3115550101')->json('data.hits'))->toBe([$card])
        ->and(($this->search)('rodillo')->json('data.hits'))->toBe([$order]);
});

it('no encuentra lo que ya no se ve: un mensaje eliminado, el archivo que borró el equipo ni lo de otro chat', function () {
    ($this->say)(50, ['type' => 'text', 'text' => 'Mi clave es girasol', 'revoked' => true]);
    ($this->say)(40, ['type' => 'image', 'vision' => ['status' => 'done', 'description' => 'girasol'], 'media' => ['filename' => 'girasol.jpg'], 'erased' => ['what' => 'image', 'reason' => 'card', 'by' => $this->owner->id, 'at' => now()->toIso8601String()]]);
    $left = ($this->say)(30, ['type' => 'image', 'text' => 'Te mando el girasol', 'erased' => ['what' => 'image', 'reason' => 'card', 'by' => $this->owner->id, 'at' => now()->toIso8601String()]]);
    $other = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->email->id, 'status' => 'closed', 'opened_at' => now()]));
    ($this->say)(20, 'girasol en otro chat', 'in', $other);

    expect(($this->search)('girasol')->json('data.hits'))->toBe([$left]);
});

it('en un chat muy largo para, dice hasta qué fecha buscó y sigue desde ahí sin saltarse ni repetir ninguno', function () {
    app()->instance(ChatSearch::class, new ChatSearch(messages: 20, batch: 5));
    // Cuatro del mismo segundo justo donde se corta, y una nota en ese mismo segundo.
    $all = [];
    foreach (range(1, 50) as $i) {
        $all[] = ($this->say)($i >= 18 && $i <= 22 ? 20 : $i, 'pintura '.$i);
    }
    $note = ($this->note)(20, 'pintura en la nota', $this->owner->id);

    $first = ($this->search)('pintura')->assertOk()->json('data');
    expect($first['until'])->not->toBeNull()->and($first['next'])->not->toBeNull();
    $seen = $first['hits'];
    $next = $first['next'];
    $asked = 1;
    while ($next !== null) {
        $page = ($this->search)('pintura', $next)->assertOk()->json('data');
        array_push($seen, ...$page['hits']);
        $next = $page['next'];
        $asked++;
    }
    expect($asked)->toBe(3)->and($seen)->toHaveCount(51)->and(array_unique($seen))->toHaveCount(51)->and(array_diff([...$all, $note], $seen))->toBe([]);
});

it('no se demora en un chat de miles de mensajes y no deja lo que se busca en la base ni en la caché', function () {
    $rows = [];
    $payload = fn (int $i): string => Crypt::encryptString((string) json_encode(['type' => 'text', 'text' => 'Hola, ¿me confirmas el pedido número '.$i.' que hice la semana pasada por la página? Mil gracias.']));
    foreach (range(1, 5200) as $i) {
        $at = now()->subMinutes(6000 - $i)->toDateTimeString();
        $rows[] = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'conversation_id' => $this->chat->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'idempotency_key' => 'big:'.$i, 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => $payload($i), 'queued_at' => $at, 'created_at' => $at, 'updated_at' => $at];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('messages')->insert($chunk);
    }
    $queries = [];
    DB::listen(function ($q) use (&$queries): void {
        $queries[] = $q->sql.' '.json_encode($q->bindings);
    });
    $stored = [];
    Cache::shouldReceive('put')->andReturnUsing(function (...$args) use (&$stored) {
        $stored[] = json_encode($args);

        return true;
    })->byDefault();

    $started = microtime(true);
    $found = ($this->in)(fn () => app(ChatSearch::class)->find($this->chat, SearchTerm::of('número 4321')));
    $took = microtime(true) - $started;

    expect($found['hits'])->toHaveCount(1)->and($found['until'])->not->toBeNull()
        ->and($took)->toBeLessThan(3.0)
        ->and(count($queries))->toBe(11)
        ->and(implode("\n", $queries))->not->toContain('4321')
        ->and($stored)->toBe([]);
});

it('llega de una vez a un mensaje cercano y lo deja unido a lo que ya se ve', function () {
    foreach (range(1, 120) as $i) {
        $ids[$i] = ($this->say)($i, 'mensaje '.$i, $i % 2 === 0 ? 'in' : 'out');
    }
    $note = ($this->note)(75, 'una nota de ese rato', $this->owner->id);
    ($this->in)(fn () => ConversationEvent::record($this->ws->id, $this->chat->id, 'status', $this->owner->id, ['from' => 'closed', 'to' => 'open'])->forceFill(['created_at' => now()->subMinutes(78)])->save());
    $detail = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json();
    expect($detail['messages'][0]['id'])->toBe($ids[50])->and($detail['next_before'])->not->toBeNull();

    $page = $this->getJson($this->url.'/stretch?item='.$ids[80].'&before='.urlencode($detail['next_before']))->assertOk()->json();
    // Desde 25 antes hasta justo antes de lo que ya se ve, en orden.
    expect(array_column($page['messages'], 'id'))->toBe(array_map(fn (int $i): string => $ids[$i], range(105, 51)))
        ->and($page['joined'])->toBeTrue()->and($page['next_after'])->toBeNull()->and($page['has_more'])->toBeTrue()
        ->and($page['next_before'])->toEndWith($ids[105])
        ->and(array_column($page['notes'], 'id'))->toBe([$note])
        ->and(array_column($page['events'], 'kind'))->toContain('status');
    // Y desde ahí se sigue subiendo como siempre.
    $older = $this->getJson($this->url.'/history?before='.urlencode($page['next_before']))->assertOk()->json();
    expect(array_column($older['messages'], 'id'))->toBe(array_map(fn (int $i): string => $ids[$i], range(120, 106)))->and($older['has_more'])->toBeFalse();
});

it('a uno lejano llega con lo de alrededor y se puede seguir leyendo hasta lo último', function () {
    foreach (range(1, 400) as $i) {
        // Varios en el mismo segundo: el orden lo da el id.
        $ids[$i] = ($this->say)(intdiv($i - 1, 3), 'mensaje '.$i);
    }
    $shown = ($this->in)(fn () => Message::query()->where('conversation_id', $this->chat->id)->orderBy('created_at')->orderBy('id')->get(['id'])->map(fn (Message $m): string => $m->publicId())->all());
    $detail = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json();
    $target = $shown[40];
    $before = '&before='.urlencode($detail['next_before']);

    $page = $this->getJson($this->url.'/stretch?item='.$target.$before)->assertOk()->json();
    expect(array_column($page['messages'], 'id'))->toBe(array_slice($shown, 15, 51))
        ->and($page['joined'])->toBeFalse()->and($page['has_more'])->toBeTrue();
    $seen = array_column($page['messages'], 'id');
    $asked = 0;
    while (! $page['joined']) {
        $page = $this->getJson($this->url.'/stretch?after='.urlencode($page['next_after']).$before)->assertOk()->json();
        array_push($seen, ...array_column($page['messages'], 'id'));
        $asked++;
    }
    // Todo, una vez cada uno, hasta donde empieza lo que ya se ve.
    expect($seen)->toBe(array_slice($shown, 15, 335))->and($asked)->toBe(6)->and($page['next_after'])->toBeNull();
});

it('llega a una nota, y si el mensaje ya no está lo dice', function () {
    foreach (range(1, 250) as $i) {
        $ids[$i] = ($this->say)($i, 'mensaje '.$i);
    }
    $note = ($this->note)(220, 'La nota vieja', $this->owner->id);
    $detail = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json();
    $before = '&before='.urlencode($detail['next_before']);

    $page = $this->getJson($this->url.'/stretch?item='.$note.$before)->assertOk()->json();
    expect(array_column($page['notes'], 'id'))->toBe([$note])->and(array_column($page['messages'], 'id'))->toContain($ids[220], $ids[221], $ids[219])->and($page['joined'])->toBeFalse();
    $this->getJson($this->url.'/stretch?item=msg_01JZZZZZZZZZZZZZZZZZZZZZZZ'.$before)->assertNotFound();
    $this->getJson($this->url.'/stretch?item=cnv_01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertUnprocessable();
    $this->getJson($this->url.'/stretch')->assertUnprocessable();
    $this->getJson($this->url.'/stretch?after=nada')->assertNotFound();
});

it('busca quien ve el chat, y nadie más', function () {
    $hit = ($this->say)(10, 'El pedido 10683 salió');
    [$agent] = [$this->addMember($this->ws, WorkspaceRole::Agent, true)];
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);

    // El rol agente solo ve los suyos.
    $this->actingAs($agent)->postJson($this->url.'/search', ['q' => 'pedido'])->assertNotFound();
    $this->actingAs($agent)->getJson($this->url.'/stretch?item='.$hit)->assertNotFound();
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $agent->id])->save());
    $this->actingAs($agent)->postJson($this->url.'/search', ['q' => 'pedido'])->assertOk()->assertJsonPath('data.hits', [$hit]);
    $this->actingAs($viewer)->postJson($this->url.'/search', ['q' => 'pedido'])->assertForbidden();
    $this->actingAs($this->owner)->postJson($this->url.'/search', ['q' => str_repeat('a', 81)])->assertUnprocessable();
});
