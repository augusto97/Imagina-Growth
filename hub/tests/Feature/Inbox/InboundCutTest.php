<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Jobs\PushInboundMessage;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Support\ChatRating;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Un corte mientras entra un mensaje no lo deja invisible ni lo pierde (0.84.0, auditoría C2 y C6): el reintento del proveedor
 * termina lo que faltaba, mientras otro proceso lo está guardando responde 503 (y no «ya está»), lo que nadie reintenta lo
 * termina el rescate, y uno que falla no deja afuera a los que venían con él.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT1']], 'message_id' => 'm_OUT'])]);
    ($this->in)(function () {
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
            'handoff_rules' => AgentSettings::defaultHandoff(), 'attention' => array_replace(AgentSettings::defaultAttention(), ['when' => 'always']), 'discount_rules' => ['enabled' => false]]);
        $social = fn (string $channel, string $provider, string $id, array $config) => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => $channel,
            'provider' => $provider, 'display_name' => $provider, 'status' => 'active', 'is_default' => false, 'external_id' => $id, 'identity' => $id, 'config' => $config]);
        $this->accounts = [
            'whatsapp' => $this->wa,
            'messenger' => $social('messenger', 'meta_messenger', '5551', ['page_id' => '5551', 'page_access_token' => 'EAAP']),
            'instagram' => $social('instagram', 'meta_instagram', '1784', ['page_id' => '5551', 'ig_user_id' => '1784', 'page_access_token' => 'EAAP']),
        ];
    });
    Queue::fake();
});

function cutPost($test, array $payload)
{
    $body = (string) json_encode($payload);

    return $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body);
}

/** @param list<array{0: string, 1: string, 2: string}> $messages [quién, id, texto] */
function cutSend($test, string $channel, array $messages, array $extra = [])
{
    if ($channel === 'whatsapp') {
        return cutPost($test, ['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
            'contacts' => array_map(fn ($m) => ['wa_id' => $m[0], 'profile' => ['name' => 'Luisa']], $messages),
            'messages' => array_map(fn ($m) => ['from' => $m[0], 'id' => $m[1], 'timestamp' => (string) now()->getTimestamp(),
                ...($extra !== [] ? $extra : ['type' => 'text', 'text' => ['body' => $m[2]]])], $messages),
        ]]]]]]);
    }
    $owner = $channel === 'messenger' ? '5551' : '1784';

    return cutPost($test, ['object' => $channel === 'messenger' ? 'page' : 'instagram', 'entry' => [['id' => $owner, 'time' => now()->getTimestampMs(),
        'messaging' => array_map(fn ($m) => ['sender' => ['id' => $m[0]], 'recipient' => ['id' => $owner], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => $m[1], 'text' => $m[2]]], $messages)]]]);
}

/** La base falla una vez en la consulta que tenga estas partes. */
function cutFailOnce(string ...$parts): object
{
    $state = (object) ['failed' => false];
    DB::connection()->beforeExecuting(function (string $sql) use ($state, $parts): void {
        if (! $state->failed && collect($parts)->every(fn ($p) => str_contains($sql, $p))) {
            $state->failed = true;
            throw new QueryException('mysql', $sql, [], new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
        }
    });

    return $state;
}

/** Cómo quedó el chat y qué se puso en marcha. */
function cutState($test): array
{
    return ($test->in)(function (): array {
        $chat = Conversation::query()->latest('id')->first();

        return ['messages' => Message::query()->where('direction', 'in')->count(), 'unread' => $chat?->unread_count, 'shown' => $chat?->last_message_at !== null,
            'waiting' => $chat?->awaiting_since !== null, 'ai' => Queue::pushed(RunConversationAgent::class)->count(), 'push' => Queue::pushed(PushInboundMessage::class)->count()];
    });
}

it('un fallo justo después de guardar: el reintento del proveedor termina lo que faltaba, una sola vez', function (string $channel, string $who) {
    $cut = cutFailOnce('update', 'unread_count');
    cutSend($this, $channel, [[$who, 'id.A', '¿Tienen la pintura azul?']])->assertStatus(503);
    expect($cut->failed)->toBeTrue()->and(cutState($this))->toMatchArray(['messages' => 1, 'unread' => 0, 'ai' => 0, 'push' => 0]);

    cutSend($this, $channel, [[$who, 'id.A', '¿Tienen la pintura azul?']])->assertOk();
    $whole = ['messages' => 1, 'unread' => 1, 'shown' => true, 'waiting' => true, 'ai' => 1, 'push' => 1];
    expect(cutState($this))->toBe($whole);

    cutSend($this, $channel, [[$who, 'id.A', '¿Tienen la pintura azul?']])->assertOk();
    expect(cutState($this))->toBe($whole)
        ->and(($this->in)(fn () => Message::query()->where('direction', 'in')->sole()->status))->toBe('received');
})->with([['whatsapp', '573001234567'], ['messenger', '9001'], ['instagram', '7001']]);

it('si el corte fue después de ponerlo en la bandeja, el reintento no lo cuenta ni guarda el archivo dos veces', function () {
    $broken = true;
    Event::listen(InboundMessageReceived::class, function () use (&$broken): void {
        if ($broken) {
            $broken = false;
            throw new RuntimeException('Redis no respondió');
        }
    });
    $photo = ['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg', 'caption' => 'Este es el color']];
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', '']], $photo)->assertStatus(503);
    expect(cutState($this)['unread'])->toBe(1);

    $this->travel(20)->seconds();
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', '']], $photo)->assertOk();
    expect(cutState($this)['unread'])->toBe(1)
        ->and(($this->in)(fn () => MessageAttachment::query()->count()))->toBe(1)
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'opened')->count()))->toBe(1);
});

it('mientras otro proceso lo está guardando responde 503, y cuando termina entra', function (string $channel, string $who) {
    $key = RedisKey::for($this->ws->id, 'inbound:'.$this->accounts[$channel]->id.':'.sha1('id.A'));
    $other = Cache::lock($key, 90);
    expect($other->get())->toBeTrue();
    cutSend($this, $channel, [[$who, 'id.A', 'Quiero comprar']])->assertStatus(503);
    expect(cutState($this)['messages'])->toBe(0);

    $other->release();
    cutSend($this, $channel, [[$who, 'id.A', 'Quiero comprar']])->assertOk();
    expect(cutState($this))->toMatchArray(['messages' => 1, 'unread' => 1, 'ai' => 1]);
})->with([['whatsapp', '573001234567'], ['messenger', '9001'], ['instagram', '7001']]);

it('si el proceso murió con la marca puesta, el reintento entra en cuanto la marca vence', function () {
    Cache::lock(RedisKey::for($this->ws->id, 'inbound:'.$this->wa->id.':'.sha1('id.A')), 90)->get();
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', 'Quiero comprar']])->assertStatus(503);
    $this->travel(2)->minutes();
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', 'Quiero comprar']])->assertOk();
    expect(cutState($this))->toMatchArray(['messages' => 1, 'unread' => 1, 'ai' => 1]);
});

it('ya guardado y completo, un reintento simultáneo responde bien aunque otro tenga la marca', function () {
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', 'Quiero comprar']])->assertOk();
    Cache::lock(RedisKey::for($this->ws->id, 'inbound:'.$this->wa->id.':'.sha1('id.A')), 90)->get();
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', 'Quiero comprar']])->assertOk();
    expect(cutState($this))->toMatchArray(['messages' => 1, 'unread' => 1, 'ai' => 1]);
});

it('los eventos del mensaje llevan el mismo ID en el reintento, para que una automatización no corra dos veces', function () {
    ($this->in)(fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp',
        'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.PROMO', 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'campaign', 'status' => 'delivered', 'sent_at' => now()->subHour()]));
    $seen = [];
    Event::listen(EventIngested::class, function (EventIngested $e) use (&$seen): void {
        $seen[$e->event][] = $e->eventId;
    });
    cutFailOnce('update', 'unread_count');
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', 'Hola, ¿tienen envío?']])->assertStatus(503);
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', 'Hola, ¿tienen envío?']])->assertOk();
    expect($seen['whatsapp.inbound'])->toHaveCount(2)->and(array_unique($seen['whatsapp.inbound']))->toHaveCount(1)
        ->and($seen['message.replied'])->toHaveCount(2)->and(array_unique($seen['message.replied']))->toHaveCount(1);
});

it('una baja que se cortó a mitad se cumple y se confirma una sola vez', function () {
    $cut = cutFailOnce('update', 'unread_count');
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', 'BAJA']])->assertStatus(503);
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', 'BAJA']])->assertOk();
    expect($cut->failed)->toBeTrue();
    ($this->in)(function () {
        expect(ContactConsent::query()->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->value('status'))->toBe('revoked')
            ->and(Message::query()->where('direction', 'out')->where('source_type', 'system')->count())->toBe(1);
    });
});

it('uno que falla no deja afuera a los que vienen en el mismo aviso', function () {
    DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
        if (str_contains($sql, 'insert into `messages`') && in_array('id.MALO', $bindings, true)) {
            throw new QueryException('mysql', $sql, [], new PDOException('SQLSTATE[22001]: Data too long'));
        }
    });
    $batch = [['573001234567', 'id.MALO', 'hola'], ['573009998877', 'id.BUENO', 'Quiero comprar']];
    cutSend($this, 'whatsapp', $batch)->assertStatus(503); // el proveedor vuelve a mandar el que falló
    $saved = fn () => ($this->in)(fn () => Message::query()->where('direction', 'in')->pluck('provider_message_id')->all());
    expect($saved())->toBe(['id.BUENO'])->and(cutState($this))->toMatchArray(['unread' => 1, 'ai' => 1]);

    cutSend($this, 'whatsapp', $batch)->assertStatus(503);
    expect($saved())->toBe(['id.BUENO'])->and(cutState($this))->toMatchArray(['unread' => 1, 'ai' => 1]);
});

it('lo que nadie reintentó lo termina el rescate en unos minutos, con la IA y el aviso', function () {
    cutFailOnce('update', 'unread_count');
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', '¿Tienen la pintura azul?']])->assertStatus(503);

    $this->travel(1)->minutes(); // puede estar entrando todavía
    $this->artisan('igr:inbox:finish-inbound')->assertSuccessful();
    expect(cutState($this))->toMatchArray(['unread' => 0, 'ai' => 0]);

    $this->travel(4)->minutes();
    $this->artisan('igr:inbox:finish-inbound')->assertSuccessful();
    $this->artisan('igr:inbox:finish-inbound')->assertSuccessful();
    expect(cutState($this))->toMatchArray(['unread' => 1, 'waiting' => true, 'ai' => 1, 'push' => 1]);
});

it('lo que lleva más de una hora a medias queda a la vista, sin despertar a la IA ni avisar, y una baja se cumple', function () {
    $stored = fn (string $id, string $text, CarbonImmutable $at) => ($this->in)(function () use ($id, $text, $at) {
        $chat = Conversation::query()->firstOrCreate(['channel_account_id' => $this->wa->id, 'contact_id' => $this->contact->id], ['workspace_id' => $this->ws->id, 'status' => 'open']);
        $m = new Message(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'conversation_id' => $chat->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'provider_message_id' => $id, 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'receiving', 'queued_at' => $at,
            'payload' => ['type' => 'text', 'text' => $text]]);
        $m->forceFill(['created_at' => $at, 'updated_at' => $at]);
        $m->timestamps = false;
        $m->save();
        $chat->forceFill(['last_inbound_at' => $at])->save();
    });
    $stored('id.1', 'Buenas, ¿cuánto vale?', CarbonImmutable::now()->subHours(3));
    $stored('id.2', 'BAJA', CarbonImmutable::now()->subHours(2));

    $this->artisan('igr:inbox:finish-inbound')->assertSuccessful();
    $this->artisan('igr:inbox:finish-inbound')->assertSuccessful();
    expect(cutState($this))->toBe(['messages' => 2, 'unread' => 2, 'shown' => true, 'waiting' => true, 'ai' => 0, 'push' => 0]);
    ($this->in)(function () {
        expect(Conversation::query()->sole()->last_message_at?->equalTo(now()->subHours(2)))->toBeTrue()
            ->and(Conversation::query()->sole()->awaiting_since?->equalTo(now()->subHours(3)))->toBeTrue()
            ->and(ContactConsent::query()->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->value('status'))->toBe('revoked')
            ->and(Message::query()->where('direction', 'out')->count())->toBe(0) // la confirmación ya no viene al caso
            ->and(Message::query()->where('status', 'receiving')->count())->toBe(0);
    });
});

it('un paso que falla siempre no repite los avisos: al tercer intento el mensaje queda a la vista y se cierra', function () {
    Event::listen(InboundMessageReceived::class, fn () => throw new RuntimeException('siempre falla'));
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', '¿Tienen la pintura azul?']])->assertStatus(503);
    foreach (range(1, 6) as $_) {
        $this->travel(4)->minutes();
        $this->artisan('igr:inbox:finish-inbound')->assertSuccessful();
    }
    expect(cutState($this))->toMatchArray(['messages' => 1, 'unread' => 1, 'waiting' => true])
        ->and(Queue::pushed(PushInboundMessage::class)->count())->toBeLessThanOrEqual(3)
        ->and(($this->in)(fn () => Message::query()->where('direction', 'in')->sole()->status))->toBe('received');
    cutSend($this, 'whatsapp', [['573001234567', 'id.A', '¿Tienen la pintura azul?']])->assertOk(); // y el proveedor deja de insistir
});

/** Un chat como quedaba antes de la 0.84.0: el mensaje guardado y el chat sin enterarse. */
function cutOldChat($test, string $phone, array $chat, array $messages): Conversation
{
    return ($test->in)(function () use ($test, $phone, $chat, $messages): Conversation {
        $contact = strtoupper((string) Str::ulid());
        DB::table('contacts')->insert(['id' => $contact, 'workspace_id' => $test->ws->id, 'first_name' => $phone, 'lifecycle_stage' => 'lead', 'created_at' => now(), 'updated_at' => now()]);
        $conversation = Conversation::query()->create(['workspace_id' => $test->ws->id, 'channel_account_id' => $test->wa->id, 'contact_id' => $contact, 'status' => 'open']);
        $conversation->forceFill($chat)->save();
        foreach ($messages as $i => [$at, $extra]) {
            $m = new Message(['workspace_id' => $test->ws->id, 'contact_id' => $contact, 'conversation_id' => $conversation->id, 'channel_account_id' => $test->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'provider_message_id' => $phone.'.'.$i, 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'queued_at' => $at, 'payload' => ['type' => 'text', 'text' => 'Hola'], ...$extra]);
            $m->forceFill(['created_at' => $at, 'updated_at' => $at]);
            $m->timestamps = false;
            $m->save();
        }

        return $conversation;
    });
}

it('los que ya habían quedado invisibles aparecen en la bandeja, sin contar doble y sin despertar a la IA', function () {
    $day = CarbonImmutable::now()->subDays(20);
    $new = cutOldChat($this, 'uno', ['last_inbound_at' => $day], [[$day, []]]);
    $back = cutOldChat($this, 'dos', ['last_inbound_at' => $day->addHours(5), 'last_message_at' => $day, 'last_outbound_at' => $day, 'opened_at' => $day->subHour(), 'resolved_at' => $day], [
        [$day->subHour(), []], [$day->addHours(4), []], [$day->addHours(5), []],
    ]);
    foreach (range(1, 2) as $_) {
        $this->artisan('igr:messages:recover-inbound')->assertSuccessful();
    }
    ($this->in)(function () use ($new, $back, $day) {
        expect($new->refresh())->unread_count->toBe(1)->and($new->last_message_at?->equalTo($day))->toBeTrue()->and($new->awaiting_since?->equalTo($day))->toBeTrue()
            ->and($back->refresh())->unread_count->toBe(2)->and($back->last_message_at?->equalTo($day->addHours(5)))->toBeTrue()
            ->and($back->awaiting_since?->equalTo($day->addHours(4)))->toBeTrue()->and($back->resolved_at)->toBeNull()
            ->and($back->opened_at?->equalTo($day->addHours(4)))->toBeTrue();
    });
    Queue::assertNotPushed(RunConversationAgent::class);
    Queue::assertNotPushed(PushInboundMessage::class);
});

it('la foto que venía en un mensaje invisible también se baja, una sola vez', function () {
    $day = CarbonImmutable::now()->subDays(2);
    cutOldChat($this, 'foto', ['last_inbound_at' => $day], [[$day, ['payload' => ['type' => 'image', 'text' => 'Este color', 'media' => ['id' => 'media-9', 'mime' => 'image/jpeg']]]]]);
    foreach (range(1, 2) as $_) {
        $this->artisan('igr:messages:recover-inbound')->assertSuccessful();
    }
    ($this->in)(fn () => expect(MessageAttachment::query()->sole())->kind->toBe('image')->provider_media_id->toBe('media-9')->caption->toBe('Este color'));
    expect(Queue::pushed(StoreInboundMedia::class)->count())->toBe(1);
});

it('el anuncio del que venía la persona no se pierde si el primer intento falla antes de guardar', function () {
    $key = RedisKey::for($this->ws->id, 'social_referral:'.$this->accounts['messenger']->id.':'.sha1('9001'));
    Cache::put($key, ['type' => 'ad', 'id' => 'AD-77', 'ad' => null], now()->addDay());
    cutFailOnce('insert into `messages`');
    cutSend($this, 'messenger', [['9001', 'id.A', 'Vi el anuncio']])->assertStatus(503);
    cutSend($this, 'messenger', [['9001', 'id.A', 'Vi el anuncio']])->assertOk();
    cutSend($this, 'messenger', [['9001', 'id.B', '¿Sigue la promoción?']])->assertOk();
    $origin = ($this->in)(fn () => Message::query()->where('direction', 'in')->orderBy('id')->get()->map(fn (Message $m) => ($m->payload ?? [])['referral_id'] ?? null)->all());
    expect($origin)->toBe(['AD-77', null]);
});

it('el rescate no toca los chats sanos, los cerrados, los bloqueados, el historial ni la respuesta de la encuesta', function () {
    $day = CarbonImmutable::now()->subDays(2);
    $chats = [
        // Sano: el reloj del proveedor va unos segundos adelante.
        cutOldChat($this, 'sano', ['last_inbound_at' => $day->addSeconds(8), 'last_message_at' => $day->addSeconds(3)], [[$day->addSeconds(2), []]]),
        // Alguien lo cerró después.
        cutOldChat($this, 'cerrado', ['last_inbound_at' => $day, 'status' => 'closed', 'resolved_at' => $day->addHour()], [[$day, []]]),
        cutOldChat($this, 'bloqueado', ['last_inbound_at' => $day, 'blocked_at' => $day->subDay(), 'blocked_scope' => 'window'], [[$day, ['payload' => ['type' => 'text', 'text' => 'x', 'no_ai' => true, 'quiet' => true]]]]),
        // Se desbloqueó después: lo que escribió mientras tanto no cuenta como pendiente.
        cutOldChat($this, 'desbloqueado', ['last_inbound_at' => $day], [[$day, ['payload' => ['type' => 'text', 'text' => 'x', 'no_ai' => true, 'quiet' => true]]]]),
        cutOldChat($this, 'historial', ['last_inbound_at' => $day], [[$day, ['source_type' => 'history']]]),
    ];
    // Ya le respondieron: solo sube en la lista.
    $answered = cutOldChat($this, 'respondido', ['last_inbound_at' => $day, 'last_outbound_at' => $day->addMinutes(5)], [[$day, []]]);
    $this->artisan('igr:messages:recover-inbound')->assertSuccessful();
    ($this->in)(function () use ($chats, $answered) {
        foreach ($chats as $chat) {
            expect($chat->refresh())->unread_count->toBe(0)->awaiting_since->toBeNull();
        }
        expect($answered->refresh())->unread_count->toBe(0)->awaiting_since->toBeNull()->and($answered->last_message_at)->not->toBeNull();
    });
});

it('la respuesta de la encuesta sigue sin reabrir el chat aunque el aviso se repita', function () {
    cutSend($this, 'whatsapp', [['573001234567', 'id.1', 'Hola']])->assertOk();
    $chat = ($this->in)(function () {
        $chat = Conversation::query()->sole();
        $chat->forceFill(['status' => 'closed', 'resolved_at' => now(), 'awaiting_since' => null, 'unread_count' => 0])->save();
        ConversationEvent::record($this->ws->id, $chat->id, ChatRating::ASKED, 'system', []);

        return $chat;
    });
    $this->travel(5)->minutes();
    $tap = ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'csat:5', 'title' => 'Muy bien']]];
    $broken = true;
    Event::listen(InboundMessageReceived::class, function () use (&$broken): void {
        if ($broken) {
            $broken = false;
            throw new RuntimeException('Redis no respondió');
        }
    });
    cutSend($this, 'whatsapp', [['573001234567', 'id.2', '']], $tap)->assertStatus(503);
    cutSend($this, 'whatsapp', [['573001234567', 'id.2', '']], $tap)->assertOk();
    $this->travel(2)->hours();
    $this->artisan('igr:messages:recover-inbound')->assertSuccessful();
    ($this->in)(fn () => expect($chat->refresh())->status->toBe('closed')->unread_count->toBe(0)->awaiting_since->toBeNull());
});
