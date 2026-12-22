<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WebhookUrlToken;
use App\Domain\Messaging\WebChat\WebChatAccounts;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Lo que entra no se pierde (0.75.0): dos mensajes a la vez de alguien nuevo quedan en un solo chat de una sola persona, lo
 * que se había guardado sin chat vuelve a la bandeja, y un número en pausa sigue recibiendo sin enviar ni contestar.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT']], 'message_id' => 'm_OUT'])]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
});

/** Un aviso de Meta firmado. */
function irMeta($test, array $payload)
{
    $body = json_encode($payload);

    return $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body);
}

function irWhatsApp($test, string $from, string $text, string $id = 'wamid.IN1')
{
    return irMeta($test, ['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Luisa']]],
        'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);
}

function irSocial($test, string $object, string $owner, string $sender, string $text, string $mid)
{
    return irMeta($test, ['object' => $object, 'entry' => [['id' => $owner, 'time' => now()->getTimestampMs(), 'messaging' => [
        ['sender' => ['id' => $sender], 'recipient' => ['id' => $owner], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => $mid, 'text' => $text]],
    ]]]]);
}

function irAccount($test, string $channel, string $provider, string $external, array $config, string $status = 'active'): ChannelAccount
{
    return ($test->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $test->ws->id, 'channel' => $channel, 'provider' => $provider,
        'display_name' => $provider, 'status' => $status, 'is_default' => false, 'external_id' => $external, 'identity' => $external, 'config' => $config]));
}

it('si otro proceso crea el chat en el mismo instante, el mensaje entra en ese chat y no se pierde', function () {
    // El choque: buscó el chat, no lo encontró y, antes de crearlo, el otro mensaje ya dejó el suyo.
    $other = null;
    DB::listen(function (QueryExecuted $q) use (&$other): void {
        if ($other === null && str_starts_with($q->sql, 'select * from `conversations`')) {
            $other = strtoupper((string) Str::ulid());
            DB::table('conversations')->insert(['id' => $other, 'workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id,
                'contact_id' => $this->contact->id, 'status' => 'open', 'labels' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        }
    });
    irWhatsApp($this, '573001234567', 'Hola, ¿tienen pintura azul?')->assertOk();

    ($this->in)(function () use (&$other) {
        expect(Conversation::query()->count())->toBe(1)
            ->and(Message::query()->where('direction', 'in')->sole()->conversation_id)->toBe($other)
            ->and(Conversation::query()->sole()->window_expires_at?->isFuture())->toBeTrue();
    });
});

it('si otro proceso crea a la persona en el mismo instante, los dos mensajes quedan con una sola persona', function (string $channel) {
    if ($channel === 'messenger') {
        irAccount($this, 'messenger', 'meta_messenger', '5551', ['page_id' => '5551', 'page_access_token' => 'EAAP-token']);
    }
    $winner = null;
    Contact::creating(function (Contact $c) use (&$winner, $channel): void {
        if ($winner !== null) {
            return;
        }
        $winner = strtoupper((string) Str::ulid());
        $bidx = $channel === 'whatsapp' ? BlindIndex::phone($this->ws->id, '+573009998877') : null;
        DB::table('contacts')->insert(['id' => $winner, 'workspace_id' => $c->workspace_id, 'phone_bidx' => $bidx, 'lifecycle_stage' => 'lead', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('contact_identities')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $c->workspace_id, 'contact_id' => $winner,
            'type' => $channel === 'whatsapp' ? 'phone_hash' : 'messenger_psid', 'value' => $bidx ?? '5551:9001', 'first_seen_at' => now(), 'last_seen_at' => now()]);
    });
    $before = ($this->in)(fn () => Contact::query()->count());
    $channel === 'whatsapp'
        ? irWhatsApp($this, '573009998877', 'Hola')->assertOk()
        : irSocial($this, 'page', '5551', '9001', 'Hola', 'm_IN1')->assertOk();

    ($this->in)(function () use (&$winner, $before) {
        expect(Contact::query()->count())->toBe($before + 1)
            ->and(Message::query()->where('direction', 'in')->sole()->contact_id)->toBe($winner)
            ->and(Conversation::query()->sole()->contact_id)->toBe($winner)
            ->and(ContactIdentity::query()->where('contact_id', $winner)->count())->toBeGreaterThanOrEqual(1);
    });
})->with(['whatsapp', 'messenger']);

it('el mensaje y su chat se guardan juntos: si falla el mensaje no queda un chat vacío y el reintento entra completo', function () {
    $fail = true;
    Message::creating(function () use (&$fail): void {
        if ($fail) {
            throw new RuntimeException('Se cayó la base');
        }
    });
    irWhatsApp($this, '573001234567', 'Hola');
    expect(($this->in)(fn () => [Message::query()->count(), Conversation::query()->count()]))->toBe([0, 0]);

    $fail = false;
    irWhatsApp($this, '573001234567', 'Hola')->assertOk();
    ($this->in)(fn () => expect(Message::query()->where('direction', 'in')->sole()->conversation_id)->toBe(Conversation::query()->sole()->id));
});

it('un mensaje espera a que termine de entrar el anterior de la misma persona, y si no llega su turno entra igual', function () {
    config(['igr-messaging.inbound_turn_seconds' => 0]);
    $lock = Cache::lock(RedisKey::for($this->ws->id, 'inbound:turn:'.$this->wa->id.':'.sha1('573001234567')), 30);
    expect($lock->get())->toBeTrue();
    irWhatsApp($this, '573001234567', 'Hola')->assertOk();
    expect(($this->in)(fn () => Message::query()->where('direction', 'in')->count()))->toBe(1)
        ->and($lock->isOwnedByCurrentProcess())->toBeTrue(); // no soltó el turno de otro
});

it('los mensajes que quedaron sin chat aparecen en la bandeja, sin repetir y sin mezclar negocios', function () {
    Bus::fake([RunConversationAgent::class, SendAutoReply::class]);
    $orphan = fn (string $ws, string $contact, string $account, string $id, CarbonImmutable $at) => DB::table('messages')->insert([
        'id' => strtoupper((string) Str::ulid($at)), 'workspace_id' => $ws, 'contact_id' => $contact, 'channel_account_id' => $account, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => $id, 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'queued_at' => $at, 'created_at' => $at, 'updated_at' => $at,
    ]);
    $orphan($this->ws->id, $this->contact->id, $this->wa->id, 'wamid.V1', CarbonImmutable::now()->subDays(20));
    $orphan($this->ws->id, $this->contact->id, $this->wa->id, 'wamid.V2', CarbonImmutable::now()->subHours(3));
    $orphan($this->ws->id, $this->contact->id, $this->wa->id, 'wamid.V3', CarbonImmutable::now()->subMinute()); // puede estar entrando todavía
    $other = $this->workspaceFor($this->userWith2fa());

    $this->artisan('igr:messages:recover-inbound')->assertSuccessful();
    ($this->in)(function () {
        $chat = Conversation::query()->sole();
        expect($chat->unread_count)->toBe(2)->and($chat->last_inbound_at?->equalTo(now()->subHours(3)))->toBeTrue()
            ->and($chat->awaiting_since)->not->toBeNull()->and($chat->window_expires_at?->equalTo(now()->addHours(21)))->toBeTrue()
            ->and(Message::query()->where('conversation_id', $chat->id)->count())->toBe(2);
    });
    $this->artisan('igr:messages:recover-inbound')->assertSuccessful();
    expect(($this->in)(fn () => Conversation::query()->sole()->unread_count))->toBe(2)
        ->and(DB::table('conversations')->where('workspace_id', $other->id)->count())->toBe(0);
    Bus::assertNotDispatched(RunConversationAgent::class);
    Bus::assertNotDispatched(SendAutoReply::class);
});

it('un número en pausa recibe y guarda por cualquier proveedor; uno desconectado, no', function (string $provider) {
    [$account, $send] = match ($provider) {
        'meta_cloud' => [$this->wa, fn (string $id) => irWhatsApp($this, '573001234567', 'Hola', $id)],
        'meta_messenger' => [irAccount($this, 'messenger', 'meta_messenger', '5551', ['page_id' => '5551', 'page_access_token' => 'EAAP']),
            fn (string $id) => irSocial($this, 'page', '5551', '9001', 'Hola', $id)],
        'meta_instagram' => [irAccount($this, 'instagram', 'meta_instagram', '1784', ['page_id' => '5551', 'ig_user_id' => '1784', 'page_access_token' => 'EAAP']),
            fn (string $id) => irSocial($this, 'instagram', '1784', '7001', 'Hola', $id)],
        'zender' => [$z = irAccount($this, 'whatsapp', 'zender', '9', ['webhook_secret' => 'zz-secret']),
            fn (string $id) => $this->post('/webhooks/zender/'.$z->publicId(), ['secret' => 'zz-secret', 'type' => 'whatsapp', 'data' => ['id' => $id, 'phone' => '573001234567', 'message' => 'Hola']])],
        'infobip' => [$s = irAccount($this, 'sms', 'infobip', 'TIENDA', ['base_url' => 'https://abc123.api.infobip.com', 'api_key' => 'clave-de-infobip-0123456789', 'from' => 'TIENDA']),
            fn (string $id) => $this->postJson('/webhooks/infobip/'.$s->publicId().'/'.WebhookUrlToken::for($s), ['results' => [['messageId' => $id, 'from' => '573001234567', 'to' => 'TIENDA', 'text' => 'Hola', 'receivedAt' => now()->toIso8601String()]]])],
    };
    $entered = fn () => ($this->in)(fn () => Message::query()->where('channel_account_id', $account->id)->where('direction', 'in')->count());

    $account->forceFill(['status' => 'paused'])->save();
    $send('id-1');
    expect($entered())->toBe(1);

    $account->forceFill(['status' => 'disconnected'])->save();
    $send('id-2');
    expect($entered())->toBe(1);
})->with(['meta_cloud', 'meta_messenger', 'meta_instagram', 'zender', 'infobip']);

it('en pausa no sale nada ni contesta la IA, y el chat dice por qué', function () {
    ($this->in)(fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['enabled' => true, 'default_mode' => 'auto']));
    Bus::fake([RunConversationAgent::class, SendAutoReply::class]);
    irWhatsApp($this, '573001234567', 'Hola', 'wamid.IN0')->assertOk();
    Bus::assertDispatchedTimes(RunConversationAgent::class, 1); // activo, contesta

    $this->wa->forceFill(['status' => 'paused'])->save();
    irWhatsApp($this, '573001234567', '¿Cuánto vale el galón?')->assertOk();
    Bus::assertDispatchedTimes(RunConversationAgent::class, 1);
    Bus::assertNotDispatched(SendAutoReply::class);

    $chat = ($this->in)(fn () => Conversation::query()->sole());
    expect($chat->unread_count)->toBe(2);
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}")->assertOk()->assertJsonPath('account.status', 'paused');
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => 'Vale $ 80.000'])
        ->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_contains($m, 'en pausa o desconectado'));
    $sent = ($this->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Service, 'inbox',
        context: ['text' => 'Hola'], channelAccountId: $this->wa->id)));
    expect($sent->status)->toBe('denied')->and($sent->reason)->toBe('channel_unavailable');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'graph.test'));
});

it('el chat de la web en pausa sigue siendo el mismo canal: no se crea otra cuenta', function () {
    [$site] = $this->connectedSite($this->ws);
    ($this->in)(function () use ($site) {
        $web = WebChatAccounts::forSite($site);
        $web->forceFill(['status' => 'paused'])->save();
        expect(WebChatAccounts::forSite($site)->id)->toBe($web->id)->and($web->refresh()->status)->toBe('paused');
    });
});
