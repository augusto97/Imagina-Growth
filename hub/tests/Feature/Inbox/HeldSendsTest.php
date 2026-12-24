<?php

use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\ReleaseHeldSend;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\HeldSend;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\DefaultMessageDispatcher;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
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
use Symfony\Component\Uid\Ulid;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * «Deshacer un envío» (0.88.0, docs/diseno/equipo-en-orden.md §8, `HeldSends`): lo que se manda desde el editor espera unos segundos en
 * el hub. Nunca se pierde, nunca sale dos veces y, si se deshizo, nunca sale; el chat queda como si hubiera salido al hacer clic. Las
 * carreras con varios procesos a la vez están en `HeldSendsRaceTest`.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    // Jueves 10 de diciembre de 2026, 10:00 en Bogotá. Los identificadores, con esa hora: así se sabe qué llegó después del clic.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    Str::createUlidsUsing(fn () => new Ulid(Ulid::generate(CarbonImmutable::now())));
    Storage::fake(InboxMedia::DISK);
    URL::forceScheme('https');
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    // Lo que recibió Meta, en orden: el texto, el pie o el tipo de archivo.
    $this->sent = [];
    $this->rejects = fn (string $text): bool => false;
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $b = json_decode($r->body(), true) ?? [];
        $kind = $b['type'] ?? '';
        if ($r->method() !== 'POST' || ! in_array($kind, ['text', 'image', 'document', 'audio', 'location'], true)) {
            return Http::response(['success' => true]);
        }
        $text = $b['text']['body'] ?? $b[$kind]['caption'] ?? $b[$kind]['name'] ?? null;
        if ($text !== null && ($this->rejects)($text)) {
            return Http::response(['error' => ['message' => '(#131026) Message undeliverable', 'code' => 131026]], 400);
        }
        $this->sent[] = $kind === 'text' ? $text : trim("[{$kind}] ".$text);

        return Http::response(['messages' => [['id' => 'wamid.OUT'.count($this->sent)]]]);
    }]);
    $this->inbound = function (string $text) {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
            'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret')], $body)->assertOk();
    };
    ($this->inbound)('Hola, ¿tienen cita mañana?');
    $this->chat = ($this->in)(fn () => Conversation::query()->where('channel_account_id', $this->wa->id)->sole());
    $this->url = "{$this->api}/conversations/{$this->chat->publicId()}";
    $this->now = fn (): Conversation => ($this->in)(fn () => Conversation::query()->findOrFail($this->chat->id));

    $this->text = fn (string $text, array $more = []): array => ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => $text, ...$more];
    $this->hold = fn (array $items, array $more = [], $as = null) => $this->actingAs($as ?? $this->owner)
        ->postJson("{$this->url}/held", ['client_id' => $items[0]['client_id'], 'seconds' => 5, 'items' => $items, ...$more]);
    $this->release = fn (array $items, array $more = [], $as = null) => $this->actingAs($as ?? $this->owner)->postJson("{$this->url}/held/{$items[0]['client_id']}/release", $more);
    $this->undo = fn (array $items, $as = null) => $this->actingAs($as ?? $this->owner)->postJson("{$this->url}/held/{$items[0]['client_id']}/undo");
    $this->rows = fn () => ($this->in)(fn () => HeldSend::query()->orderBy('clicked_at')->get());
    $this->outs = fn () => ($this->in)(fn () => Message::query()->where('conversation_id', $this->chat->id)->where('direction', 'out')->orderBy('id')->get());
    $this->pdf = fn (string $name = 'Lista de precios.pdf'): string => $this->actingAs($this->owner)->post("{$this->url}/attachments",
        ['file' => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n")])->assertCreated()->json('id');
    // Los que siguen en la fila lo vuelven a intentar (en las pruebas la cola corre al momento y no repite).
    $this->queue = fn () => ($this->in)(function () {
        foreach (Message::query()->where('status', 'queued')->orderBy('id')->get() as $m) {
            SendMessageJob::dispatchSync($m->workspace_id, $m->id);
        }
    });
    // El despachador de verdad, salvo cuando `$answer` responde otra cosa (o lanza).
    $this->dispatcher = fn (Closure $answer) => app()->instance(MessageDispatcher::class, new class(app(DefaultMessageDispatcher::class), $answer) implements MessageDispatcher
    {
        public function __construct(private readonly MessageDispatcher $real, private readonly Closure $answer) {}

        public function dispatch(OutboundMessage $message): DispatchResult
        {
            return ($this->answer)($message) ?? $this->real->dispatch($message);
        }
    });
});

afterEach(fn () => Str::createUlidsNormally());

it('espera en el hub sin salir y sale una sola vez cuando la pantalla lo suelta', function () {
    $items = [($this->text)('Sí, tenemos a las 9 y a las 11')];
    $held = ($this->hold)($items)->assertCreated()->json('data');

    expect($held['status'])->toBe('held')
        ->and($held['release_in'])->toBe(5000)
        ->and($held['items'][0]['text'])->toBe('Sí, tenemos a las 9 y a las 11')
        ->and($this->sent)->toBe([])
        ->and(($this->outs)())->toHaveCount(0)
        // Cifrado, como los mensajes.
        ->and(DB::table('inbox_held_sends')->value('items'))->not->toContain('tenemos');

    $this->travel(5)->seconds();
    expect(($this->release)($items)->assertOk()->json('data.status'))->toBe('sent')
        ->and(($this->release)($items)->assertOk()->json('data.status'))->toBe('sent')
        ->and($this->sent)->toBe(['Sí, tenemos a las 9 y a las 11'])
        // Ya salió: del texto no queda copia.
        ->and(DB::table('inbox_held_sends')->value('items'))->toBeNull();

    // Repetir el pedido de guardarlo (la respuesta se perdió) tampoco lo manda otra vez.
    expect(($this->hold)($items)->assertCreated()->json('data.status'))->toBe('sent');
    $this->artisan('igr:inbox:held')->assertSuccessful();
    expect($this->sent)->toHaveCount(1);
});

it('queda como si hubiera salido al hacer clic: su hora, la primera respuesta y el chat sin esperar', function () {
    $this->travel(90)->seconds(); // el cliente espera desde las 10:00:00
    $clicked = CarbonImmutable::now();
    $items = [($this->text)('Sí, a las 9')];
    ($this->hold)($items)->assertCreated();
    expect(($this->now)()->awaiting_since)->not->toBeNull(); // todavía no le ha llegado nada

    $this->travel(5)->seconds();
    ($this->release)($items)->assertOk();

    $c = ($this->now)();
    $message = ($this->outs)()->sole();
    expect($c->first_response_seconds)->toBe(90)
        ->and($c->awaiting_since)->toBeNull()
        ->and($c->unread_count)->toBe(0)
        ->and($c->last_outbound_at->getTimestamp())->toBe($clicked->getTimestamp())
        ->and($message->queued_at->getTimestamp())->toBe($clicked->getTimestamp())
        ->and($message->created_at->getTimestamp())->toBe($clicked->getTimestamp())
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'message')->sole()->actor))->toBe($this->owner->id);
});

it('si la pantalla no lo suelta, lo suelta el hub unos segundos después: el trabajo y, si se perdió, el comando', function () {
    Queue::fake([ReleaseHeldSend::class]);
    $first = [($this->text)('Uno')];
    ($this->hold)($first)->assertCreated();
    $job = null;
    Queue::assertPushedOn('messages:live', ReleaseHeldSend::class, function (ReleaseHeldSend $j) use (&$job): bool {
        $job = $j;

        return CarbonImmutable::parse($j->delay)->equalTo(CarbonImmutable::now()->addSeconds(5 + HeldSends::GRACE_SECONDS));
    });
    ($this->in)(fn () => $job->handle(app(HeldSends::class))); // antes de tiempo no hace nada
    expect($this->sent)->toBe([]);

    $this->travel(10)->seconds();
    ($this->in)(fn () => $job->handle(app(HeldSends::class)));
    expect($this->sent)->toBe(['Uno']);

    // Ni la pantalla ni el trabajo: el comando de cada minuto.
    ($this->hold)([($this->text)('Dos')])->assertCreated();
    $this->travel(5)->seconds();
    $this->artisan('igr:inbox:held')->assertSuccessful(); // les deja su tiempo a la pantalla y al trabajo
    expect($this->sent)->toBe(['Uno']);
    $this->travel(60)->seconds();
    $this->artisan('igr:inbox:held')->assertSuccessful();
    expect($this->sent)->toBe(['Uno', 'Dos']);
});

it('deshecho no sale nunca, y lo escrito y el archivo vuelven para usarlos otra vez', function () {
    $upload = ($this->pdf)();
    $items = [['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload, 'text' => 'Te mando los precios']];
    ($this->hold)($items)->assertCreated();

    $undone = ($this->undo)($items)->assertOk()->json('data');
    expect($undone['status'])->toBe('undone')
        ->and($undone['items'][0]['text'])->toBe('Te mando los precios')
        ->and($undone['items'][0]['upload'])->toMatchArray(['id' => $upload, 'name' => 'lista-de-precios.pdf', 'kind' => 'document'])
        ->and($undone['items'][0]['upload'])->not->toHaveKey('path');

    // Nada lo revive: ni la pantalla, ni el trabajo, ni el comando, ni volver a guardarlo.
    $this->travel(2)->minutes();
    expect(($this->release)($items)->assertOk()->json('data.status'))->toBe('undone')
        ->and(($this->release)($items, ['again' => true])->assertOk()->json('data.status'))->toBe('undone')
        ->and(($this->hold)($items)->json('data.status'))->toBe('undone');
    $this->artisan('igr:inbox:held')->assertSuccessful();
    expect($this->sent)->toBe([])->and(($this->outs)())->toHaveCount(0)
        // Repetir «Deshacer» (la respuesta se perdió) devuelve lo mismo.
        ->and(($this->undo)($items)->json('data.items.0.text'))->toBe('Te mando los precios');

    // El archivo sigue listo: se corrige el texto y sale.
    $again = [['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload, 'text' => 'Te mando los precios de diciembre']];
    ($this->hold)($again)->assertCreated();
    ($this->release)($again)->assertOk();
    expect($this->sent)->toBe(['[document] Te mando los precios de diciembre']);
});

it('deshacer algo que todavía no ha llegado al hub lo deja afuera cuando llegue', function () {
    $items = [($this->text)('Se fue la señal')];
    expect(($this->undo)($items)->assertOk()->json('data'))->toMatchArray(['status' => 'undone', 'items' => []])
        ->and(($this->hold)($items)->json('data.status'))->toBe('undone');
    $this->travel(1)->minutes();
    $this->artisan('igr:inbox:held')->assertSuccessful();
    expect($this->sent)->toBe([]);
});

it('ya salió: deshacer lo dice y no devuelve nada', function () {
    $items = [($this->text)('Listo')];
    ($this->hold)($items)->assertCreated();
    ($this->release)($items)->assertOk();

    expect(($this->undo)($items)->assertOk()->json('data'))->toMatchArray(['status' => 'sent', 'items' => []])
        ->and($this->sent)->toBe(['Listo']);
});

it('conserva el orden: los archivos, el texto que no cupo en el pie, la ubicación y lo que se mandó después', function () {
    $long = trim(str_repeat('El tratamiento incluye valoración, limpieza y control. ', 100)); // 5.500 letras: dos mensajes de texto
    $first = [
        ['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => ($this->pdf)('Precios.pdf')],
        ['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => ($this->pdf)('Mapa.pdf'), 'text' => $long],
        ['type' => 'location', 'client_id' => (string) Str::uuid(), 'location' => ['lat' => 4.65, 'lng' => -74.05, 'name' => 'Sede norte']],
    ];
    $second = [($this->text)('¿Te sirve?')];
    ($this->hold)($first)->assertCreated();
    $this->travel(1)->seconds();
    ($this->hold)($second)->assertCreated();

    // El segundo se suelta primero (el pedido del primero se demoró): igual salen en orden.
    $this->travel(5)->seconds();
    ($this->release)($second)->assertOk();
    ($this->release)($first)->assertOk();

    $outs = ($this->outs)();
    expect($this->sent)->toHaveCount(6)
        ->and(array_slice($this->sent, 0, 2))->toBe(['[document]', '[document]'])
        ->and($this->sent[2])->toStartWith('El tratamiento')
        ->and($this->sent[3])->not->toBe('¿Te sirve?')
        ->and($this->sent[4])->toContain('Sede norte')
        ->and($this->sent[5])->toBe('¿Te sirve?')
        // En el chat, igual: por la hora y, si es la misma, por el id.
        ->and($outs->sortBy([['queued_at', 'asc'], ['id', 'asc']])->map(fn (Message $m) => (string) (((array) $m->payload)['text'] ?? ''))->values()->last())->toBe('¿Te sirve?')
        ->and($outs->pluck('id')->all())->toBe($outs->sortBy('id')->pluck('id')->all())
        ->and(($this->in)(fn () => MessageAttachment::query()->whereIn('message_id', $outs->pluck('id'))->count()))->toBe(2);
});

it('cada quien deshace lo suyo: quien escribe después no le quita su tiempo a la otra persona ni sale antes', function () {
    $laura = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $mine = [($this->text)('Ya te confirmo')];
    $hers = [($this->text)('Hola, soy Laura')];
    ($this->hold)($mine, ['seconds' => 10])->assertCreated();
    $this->travel(1)->seconds();
    // Con 5 segundos saldría a los 6; el anterior se puede deshacer hasta los 10.
    expect(($this->hold)($hers, [], $laura)->assertCreated()->json('data.release_in'))->toBe(9000);

    // Lo de otra persona no se ve ni se toca.
    expect($this->actingAs($laura)->getJson($this->url)->assertOk()->json('held.*.items.0.text'))->toBe(['Hola, soy Laura']);
    ($this->release)($mine, [], $laura)->assertNotFound();
    ($this->undo)($mine, $laura)->assertStatus(409);
    expect($this->actingAs($this->owner)->getJson($this->url)->json('held.0.status'))->toBe('held');

    // Laura manda otra cosa que no espera: lo suyo ya no se deshace, pero en la fila le da el paso a lo mío, que se escribió antes.
    $this->actingAs($laura)->postJson("{$this->url}/messages", ($this->text)('Te llamo'))->assertCreated();
    ($this->queue)();
    expect($this->sent)->toBe([])
        ->and(($this->rows)()->pluck('status')->all())->toBe(['held', 'sent']);
    ($this->release)($mine)->assertOk();
    ($this->queue)();
    expect($this->sent)->toBe(['Ya te confirmo', 'Hola, soy Laura', 'Te llamo']);
});

it('si la primera persona lo deshace, sale lo de la otra', function () {
    $laura = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $mine = [($this->text)('Ya te confirmo')];
    ($this->hold)($mine)->assertCreated();
    $this->travel(1)->seconds();
    $this->actingAs($laura)->postJson("{$this->url}/messages", ($this->text)('Hola, soy Laura'))->assertCreated();
    ($this->queue)();
    expect($this->sent)->toBe([]);
    ($this->undo)($mine)->assertOk();
    ($this->queue)();
    expect($this->sent)->toBe(['Hola, soy Laura']);
});

it('lo que esa persona mande sin esperar sale después de lo que todavía se podía deshacer', function () {
    ($this->hold)([($this->text)('Primero')])->assertCreated();
    $this->travel(1)->seconds();
    $this->actingAs($this->owner)->postJson("{$this->url}/messages", ($this->text)('Segundo'))->assertCreated();

    expect($this->sent)->toBe(['Primero', 'Segundo'])
        ->and(($this->outs)()->map(fn (Message $m) => ((array) $m->payload)['text'])->all())->toBe(['Primero', 'Segundo']);
});

it('«Volver a enviar» el mismo por el camino directo no lo manda dos veces, llegue primero el que llegue', function () {
    $lost = [($this->text)('Se perdió la respuesta')];
    ($this->hold)($lost)->assertCreated(); // llegó, pero la pantalla no se enteró
    $this->actingAs($this->owner)->postJson("{$this->url}/messages", $lost[0])->assertOk()->assertJsonPath('status', 'duplicate');
    expect($this->sent)->toBe(['Se perdió la respuesta']);

    $late = [($this->text)('Llegó tarde')];
    $this->actingAs($this->owner)->postJson("{$this->url}/messages", $late[0])->assertCreated();
    ($this->hold)($late)->assertCreated();
    expect(($this->release)($late)->json('data.status'))->toBe('sent')
        ->and($this->sent)->toBe(['Se perdió la respuesta', 'Llegó tarde']);
});

it('si el cliente escribe en esos segundos, su mensaje queda sin leer y esperando desde que lo escribió', function () {
    $this->travel(30)->seconds();
    $items = [($this->text)('Sí, a las 9')];
    ($this->hold)($items)->assertCreated();
    $this->travel(3)->seconds();
    $wrote = CarbonImmutable::now();
    ($this->inbound)('¿Y a las 11?');
    $this->travel(2)->seconds();
    ($this->release)($items)->assertOk();

    $c = ($this->now)();
    expect($c->unread_count)->toBe(1)
        ->and($c->awaiting_since->getTimestamp())->toBe($wrote->getTimestamp())
        ->and($c->last_message_at->getTimestamp())->toBe($wrote->getTimestamp())
        ->and($c->last_outbound_at->getTimestamp())->toBe($wrote->subSeconds(3)->getTimestamp())
        ->and($c->first_response_seconds)->toBe(30);
    // En el chat, lo del equipo va antes de lo que el cliente escribió después.
    $shown = $this->actingAs($this->owner)->getJson($this->url)->json('messages');
    expect(array_column($shown, 'text'))->toBe(['Hola, ¿tienen cita mañana?', 'Sí, a las 9', '¿Y a las 11?']);
});

it('si nadie esperaba y el cliente escribe en esos segundos, la espera es la de su mensaje', function () {
    ($this->in)(fn () => $this->chat->forceFill(['awaiting_since' => null, 'unread_count' => 0])->save());
    $items = [($this->text)('Te recuerdo tu cita de mañana')];
    ($this->hold)($items)->assertCreated();
    $this->travel(2)->seconds();
    ($this->inbound)('¡Gracias!');
    $since = ($this->now)()->awaiting_since;
    $this->travel(3)->seconds();
    ($this->release)($items)->assertOk();

    expect(($this->now)()->awaiting_since->getTimestamp())->toBe($since->getTimestamp())
        ->and(($this->now)()->unread_count)->toBe(1)
        ->and(($this->now)()->first_response_seconds)->toBeNull();
});

it('lo que no puede salir se dice al hacer clic, igual que el envío de siempre, y no queda guardado', function () {
    $this->actingAs($this->owner);
    expect(($this->hold)([($this->text)(str_repeat('a', 30000))])->assertStatus(422)->json('message'))->toContain('Es muy largo');
    ($this->hold)([($this->text)('Hola', ['reply_to' => 'msg_'.strtoupper((string) Str::ulid())])])->assertStatus(422);
    ($this->hold)([['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => 'upl_no_existe']])->assertStatus(422);
    ($this->hold)([($this->text)('   ')])->assertStatus(422);
    // El identificador es el de la primera parte.
    ($this->hold)([($this->text)('Hola')], ['client_id' => (string) Str::uuid()])->assertStatus(422);
    ($this->hold)([($this->text)('Hola')], ['seconds' => 60])->assertStatus(422);

    // Pasaron más de 24 horas: solo una plantilla.
    $this->travel(25)->hours();
    $direct = $this->postJson("{$this->url}/messages", ($this->text)('Hola'));
    $held = ($this->hold)([($this->text)('Hola')]);
    expect($held->status())->toBe($direct->status())
        ->and($held->json('reason'))->toBe($direct->json('reason'))
        ->and($held->json('message'))->toBe($direct->json('message'))
        ->and(($this->rows)())->toHaveCount(0);
});

it('si ya no puede salir al soltarlo, queda con el motivo y lo escrito; si lo soltó el hub, le avisa a quien lo escribió', function () {
    $items = [($this->text)('Sí, a las 9')];
    ($this->hold)($items)->assertCreated();
    // Justo en esos segundos se cerró la ventana de 24 horas.
    ($this->in)(fn () => DB::table('conversations')->where('id', $this->chat->id)->update(['window_expires_at' => now()->subMinute(), 'last_inbound_at' => now()->subHours(25)]));
    ($this->in)(fn () => DB::table('messages')->where('conversation_id', $this->chat->id)->where('direction', 'in')->update(['created_at' => now()->subHours(25)]));
    $this->travel(5)->seconds();

    $failed = ($this->release)($items)->assertOk()->json('data');
    expect($failed['status'])->toBe('failed')
        ->and($failed['problem']['message'])->not->toBe('')
        ->and($failed['items'][0]['text'])->toBe('Sí, a las 9')
        ->and($this->sent)->toBe([])
        // Lo está viendo en su pantalla: no hace falta avisarle.
        ->and(DB::table('notices')->where('kind', 'conversation.held_failed')->count())->toBe(0)
        ->and($this->actingAs($this->owner)->getJson($this->url)->json('held.0.status'))->toBe('failed');

    $lost = [($this->text)('Te confirmo')];
    ($this->in)(fn () => HeldSend::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'user_id' => $this->owner->id, 'client_id' => $lost[0]['client_id'],
        'items' => [['n' => 0] + $lost[0]], 'status' => 'held', 'clicked_at' => now()->subSeconds(20), 'release_at' => now()->subSeconds(15)]));
    $this->artisan('igr:inbox:held')->assertSuccessful();
    $notice = ($this->in)(fn () => Notice::query()->where('kind', 'conversation.held_failed')->sole());
    expect($notice->user_id)->toBe($this->owner->id)
        ->and($notice->title)->toContain('Ana')
        ->and((string) json_encode($notice))->not->toContain('Te confirmo');

    // El cliente vuelve a escribir: «Volver a enviar» el que había quedado.
    ($this->inbound)('¿Hola?');
    expect(($this->release)($lost)->json('data.status'))->toBe('failed') // sin pedirlo no se manda
        ->and(($this->release)($lost, ['again' => true])->json('data.status'))->toBe('sent')
        ->and($this->sent)->toBe(['Te confirmo'])
        ->and(($this->now)()->awaiting_since)->toBeNull();
});

it('un texto largo que se corta a la mitad deja solo lo que faltó', function () {
    $blocked = true;
    ($this->dispatcher)(function (OutboundMessage $m) use (&$blocked) {
        return $blocked && str_ends_with((string) $m->idempotencyKey, ':2') ? DispatchResult::denied('channel_unavailable') : null;
    });
    $long = trim(str_repeat('El tratamiento incluye valoración, limpieza y control. ', 100)).' FIN';
    $items = [($this->text)($long)];
    ($this->hold)($items)->assertCreated();
    $failed = ($this->release)($items)->json('data');

    expect($failed['status'])->toBe('failed')
        ->and($failed['problem']['partly'])->toBeTrue()
        ->and($failed['items'][0]['text'])->toEndWith(' FIN')
        ->and(mb_strlen($failed['items'][0]['text']))->toBeLessThan(mb_strlen($long))
        ->and($this->sent)->toHaveCount(1);
    $blocked = false;
    expect(($this->release)($items, ['again' => true])->json('data.status'))->toBe('sent')
        ->and($this->sent)->toHaveCount(2)
        ->and(preg_replace('/\s+/u', ' ', implode(' ', $this->sent)))->toBe($long);
});

it('un error pasajero lo devuelve a la espera y sale en el siguiente intento; después de 15 minutos se rinde y avisa', function () {
    $down = true;
    ($this->dispatcher)(function () use (&$down) {
        return $down ? throw new RuntimeException('Redis no responde') : null;
    });
    $items = [($this->text)('Uno')];
    ($this->hold)($items)->assertCreated();
    $this->travel(5)->seconds();
    ($this->release)($items)->assertStatus(500);
    expect(($this->rows)()->sole()->status)->toBe('held')
        // Y se puede deshacer mientras no salga.
        ->and($this->actingAs($this->owner)->getJson($this->url)->json('held.0.status'))->toBe('held');
    $down = false;
    expect(($this->release)($items)->json('data.status'))->toBe('sent')->and($this->sent)->toBe(['Uno']);

    $down = true;
    $lost = [($this->text)('Dos')];
    ($this->hold)($lost)->assertCreated();
    $this->travel(16)->minutes();
    $this->artisan('igr:inbox:held')->assertSuccessful();
    $row = ($this->rows)()->last();
    expect($row->status)->toBe('failed')
        ->and($row->problem['message'])->not->toContain('Redis')
        ->and(DB::table('notices')->where('kind', 'conversation.held_failed')->count())->toBe(1);
});

it('si el proceso se cae a la mitad, otro lo termina sin repetir lo que ya salió', function () {
    // Tres partes: la primera salió completa; la segunda quedó creada, sin anotarse en el chat ni entrar a la fila; la tercera, sin empezar.
    $upload = ($this->pdf)();
    $items = [($this->text)('Uno'), ['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload, 'text' => 'Dos'], ($this->text)('Tres')];
    ($this->hold)($items)->assertCreated();
    $this->travel(5)->seconds();
    $died = new class extends Error {};
    $queue = app('queue');
    $n = 0;
    ($this->dispatcher)(function (OutboundMessage $m) use (&$n, $died) {
        if (++$n === 2) {
            Queue::fake([SendMessageJob::class]);
            app(DefaultMessageDispatcher::class)->dispatch($m);
            DB::table('inbox_held_sends')->update(['locked_until' => now()->addSeconds(30)]);
            throw $died;
        }

        return null;
    });
    // El proceso muere: ni siquiera alcanza a devolverlo a la espera.
    try {
        ($this->in)(fn () => (new ReflectionMethod(HeldSends::class, 'deliver'))->invoke(app(HeldSends::class), HeldSend::query()->sole(), null));
    } catch (Error) {
    }
    DB::table('inbox_held_sends')->update(['status' => 'releasing', 'locked_until' => now()->addSeconds(30)]);
    app()->forgetInstance(MessageDispatcher::class);
    Queue::swap($queue);
    expect($this->sent)->toBe(['Uno'])->and(($this->outs)())->toHaveCount(1);

    // Mientras el alquiler siga vigente, nadie más lo toma y no se puede deshacer: ya iba en camino.
    expect(($this->release)($items)->json('data.status'))->toBe('releasing')
        ->and(($this->undo)($items)->json('data.status'))->toBe('releasing');
    $this->travel(31)->seconds();
    $this->artisan('igr:inbox:held')->assertSuccessful();

    expect($this->sent)->toBe(['Uno', '[document] Dos', 'Tres'])
        ->and(($this->rows)()->sole()->status)->toBe('sent')
        ->and(($this->outs)())->toHaveCount(3)
        ->and(($this->in)(fn () => MessageAttachment::query()->count()))->toBe(1)
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'message')->count()))->toBe(3);
});

it('cerrar el chat o cambiarle la IA hace salir antes lo último que se escribió', function () {
    $laura = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    ($this->hold)([($this->text)('¡Gracias por escribirnos!')])->assertCreated();
    $this->actingAs($laura)->patchJson($this->url, ['status' => 'closed'])->assertOk();

    expect($this->sent)->toBe(['¡Gracias por escribirnos!'])
        ->and(($this->now)()->status)->toBe('closed') // y no se reabre
        ->and(($this->now)()->awaiting_since)->toBeNull();
});

it('el cierre por inactividad no cierra un chat con algo por salir', function () {
    $this->ws->forceFill(['settings' => ['inbox' => ['service' => ServiceLevel::normalize(['idle' => ['enabled' => true, 'remind' => false, 'close_hours' => 2]])]]])->save();
    ($this->in)(fn () => $this->chat->forceFill(['awaiting_since' => null, 'last_outbound_at' => now()->subHours(5)])->save());
    $items = [($this->text)('Ya te confirmo')];
    ($this->hold)($items)->assertCreated();
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect(($this->now)()->status)->toBe('open');

    ($this->undo)($items)->assertOk();
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect(($this->now)()->status)->toBe('closed')->and($this->sent)->toBe([]);
});

it('«Marcar como no leído» después de escribir: sale antes, y la marca queda', function () {
    $items = [($this->text)('Son $ 50.000')];
    ($this->hold)($items)->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->url}/unread")->assertOk();
    expect($this->sent)->toBe(['Son $ 50.000'])->and((int) ($this->now)()->unread_count)->toBe(1);
    ($this->release)($items)->assertOk()->assertJsonPath('data.status', 'sent');
    expect($this->sent)->toHaveCount(1)->and((int) ($this->now)()->unread_count)->toBe(1);
});

it('la limpieza borra lo que ya salió o se deshizo al día siguiente, y lo que no pudo salir a la semana con su archivo', function () {
    $upload = ($this->pdf)();
    $sent = [($this->text)('Uno')];
    $undone = [['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload, 'text' => 'Dos']];
    foreach ([$sent, $undone] as $items) {
        ($this->hold)($items)->assertCreated();
    }
    ($this->undo)($undone)->assertOk();
    ($this->release)($sent)->assertOk();
    $file = InboxMedia::DISK;
    Storage::disk($file)->put('inbox/'.$this->ws->id.'/out/2026/12/solo.pdf', '%PDF');
    ($this->in)(fn () => HeldSend::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'user_id' => $this->owner->id, 'client_id' => (string) Str::uuid(),
        'items' => [['n' => 0, 'type' => 'media', 'client_id' => (string) Str::uuid(), 'upload' => ['id' => 'x', 'path' => 'inbox/'.$this->ws->id.'/out/2026/12/solo.pdf']]], 'status' => 'failed', 'clicked_at' => now(), 'release_at' => now()]));

    $this->travel(23)->hours();
    $this->artisan('igr:inbox:held')->assertSuccessful();
    expect(($this->rows)())->toHaveCount(3);
    $this->travel(2)->hours();
    $this->artisan('igr:inbox:held')->assertSuccessful();
    expect(($this->rows)()->pluck('status')->all())->toBe(['failed'])
        ->and(Storage::disk($file)->exists('inbox/'.$this->ws->id.'/out/2026/12/solo.pdf'))->toBeTrue();
    $this->travel(7)->days();
    $this->artisan('igr:inbox:held')->assertSuccessful();
    expect(($this->rows)())->toHaveCount(0)
        ->and(Storage::disk($file)->exists('inbox/'.$this->ws->id.'/out/2026/12/solo.pdf'))->toBeFalse();
});

it('entra en exportar y borrar los datos del contacto, con su archivo', function () {
    $upload = ($this->pdf)();
    ($this->hold)([['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload, 'text' => 'Tus resultados']])->assertCreated();
    $path = ($this->rows)()->sole()->items[0]['upload']['path'];
    expect(Storage::disk(InboxMedia::DISK)->exists($path))->toBeTrue();

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact));
    expect($export['held_sends'])->toHaveCount(1)
        ->and($export['held_sends'][0]['items'])->toBe([['type' => 'media', 'text' => 'Tus resultados', 'file' => 'lista-de-precios.pdf']]);

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact));
    expect(DB::table('inbox_held_sends')->count())->toBe(0)
        ->and(Storage::disk(InboxMedia::DISK)->exists($path))->toBeFalse();
    $this->travel(1)->minutes();
    $this->artisan('igr:inbox:held')->assertSuccessful();
    expect($this->sent)->toBe([]);
});
