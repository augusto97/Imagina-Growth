<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Jobs\SendChatRating;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MetaChatFixtures;

/*
 * Bloquear a quien molesta (0.80.0): el chat queda en silencio aquí y, donde el canal lo permite (WhatsApp oficial, Messenger e
 * Instagram), la persona ya no puede escribir. Lo que llegue mientras tanto se guarda sin avisar, sin IA y sin reabrir; nada le sale
 * por ese canal; y desbloquear lo deja todo como estaba.
 */

uses(MetaChatFixtures::class);

beforeEach(function () {
    $this->setUpMetaChat();
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->path = fn (Conversation $c): string => "{$this->api}/conversations/{$c->publicId()}/block";
    $this->block = fn (Conversation $c) => $this->actingAs($this->owner)->postJson(($this->path)($c))->assertOk();
    $this->unblock = fn (Conversation $c) => $this->actingAs($this->owner)->deleteJson(($this->path)($c));
    $this->say = fn (string $id, string $text) => $this->waIn($id, ['type' => 'text', 'text' => ['body' => $text]]);
    $this->write = fn (ChannelAccount $account, MessageKind $kind = MessageKind::Service): DispatchResult => $this->in(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $this->ws->id, $this->chatOf($account)->contact_id, $account->channel, $kind, 'system', channelAccountId: $account->id, context: ['text' => 'Hola'], idempotencyKey: uniqid('block:', true),
    )));
    $this->asked = fn (string $path): array => array_values(array_map(fn (array $c) => [$c['method'], $c['body']], array_filter($this->graph, fn (array $c) => str_ends_with($c['path'], $path))));
});

it('WhatsApp: bloquea en Meta, cierra el chat sin encuesta y deja quién lo hizo', function () {
    Bus::fake([SendChatRating::class]);
    ($this->say)('wamid.B1', 'Hola');
    $chat = $this->chatOf($this->wa);
    $body = ($this->block)($chat)->json();

    expect($body['blocked'])->toMatchArray(['scope' => 'provider'])->and($body['status'])->toBe('closed')->and($body['unread_count'])->toBe(0)
        ->and(($this->asked)('/1111/block_users'))->toBe([['POST', ['messaging_product' => 'whatsapp', 'block_users' => [['user' => '+573001234567']]]]])
        ->and(collect($body['events'])->where('kind', 'blocked')->first())->toMatchArray(['data' => ['scope' => 'provider']])
        ->and(AuditLog::query()->where('action', 'inbox.contact_blocked')->sole()->user_id)->toBe($this->owner->id);
    Bus::assertNotDispatched(SendChatRating::class);
    // Bloquear dos veces no vuelve a pedirlo.
    ($this->block)($chat->fresh());
    expect(($this->asked)('/1111/block_users'))->toHaveCount(1);
});

it('lo que escribe quien está bloqueado se guarda callado: sin avisos, sin no leídos, sin reabrir y sin archivos', function () {
    ($this->say)('wamid.B2', 'Hola');
    $chat = $this->chatOf($this->wa);
    ($this->block)($chat);
    Event::fake([InboundMessageReceived::class]);
    $this->travel(2)->hours();
    $before = $chat->fresh()->last_message_at;
    $graph = count($this->graph);
    $message = ($this->say)('wamid.B3', '¿Por qué no contestan?');
    $image = $this->waIn('wamid.B4', ['type' => 'image', 'image' => ['id' => '999', 'mime_type' => 'image/jpeg']]);
    $chat = $chat->fresh();

    expect($message->payload)->toMatchArray(['text' => '¿Por qué no contestan?', 'no_ai' => true, 'quiet' => true])
        ->and($image)->not->toBeNull()->and(count($this->graph))->toBe($graph)
        ->and($chat->status)->toBe('closed')->and((int) $chat->unread_count)->toBe(0)->and($chat->last_message_at->eq($before))->toBeTrue()
        ->and($chat->window_expires_at->isFuture())->toBeTrue();
    Event::assertNotDispatched(InboundMessageReceived::class);

    // Pedir la baja sí se cumple, aunque esté bloqueada.
    ($this->say)('wamid.B5', 'STOP');
    expect($this->in(fn () => ContactConsent::query()->where('channel', 'whatsapp')->where('status', 'revoked')->count()))->toBe(1);
});

it('por ese canal no le sale nada, ni un aviso de su pedido; por otro sí', function () {
    ($this->say)('wamid.B6', 'Hola');
    $this->socialIn('messenger', ['message' => ['mid' => 'm_B6', 'text' => 'Hola']]);
    expect(($this->write)($this->wa)->status)->toBe(DispatchResult::QUEUED);
    ($this->block)($this->chatOf($this->wa));
    foreach ([MessageKind::Service, MessageKind::Transactional] as $kind) {
        $result = ($this->write)($this->wa, $kind);
        expect($result->status)->toBe(DispatchResult::DENIED)->and($result->reason)->toBe('contact_blocked');
    }
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$this->chatOf($this->wa)->publicId()}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => 'Hola'])
        ->assertUnprocessable()->assertJson(['reason' => 'contact_blocked', 'message' => 'Bloqueaste a esta persona: desbloquéala en su chat para volver a escribirle.']);
    expect(($this->write)($this->messenger)->status)->toBe(DispatchResult::QUEUED);
});

it('fuera de las 24 horas WhatsApp no deja: se silencia aquí y se bloquea en WhatsApp cuando vuelve a escribir', function () {
    ($this->say)('wamid.B7', 'Hola');
    $this->travel(3)->days();
    $this->onGraph = fn (string $path) => str_ends_with($path, '/block_users') ? Http::response(['messaging_product' => 'whatsapp',
        'block_users' => ['failed_users' => [['input' => '+573001234567', 'errors' => [['message' => 'Re-engagement message', 'code' => 131047]]]]],
        'error' => ['message' => 'Failed to block', 'code' => 139100]], 400) : null;
    expect(($this->block)($this->chatOf($this->wa))->json('blocked.scope'))->toBe('window');

    $this->onGraph = null;
    ($this->say)('wamid.B8', 'Hola otra vez');
    ($this->say)('wamid.B9', '¿Hola?');
    expect($this->chatOf($this->wa)->blocked_scope)->toBe('provider')->and(($this->asked)('/1111/block_users'))->toHaveCount(2);
});

it('Messenger e Instagram: bloquea la conversación; si Meta no lo acepta, queda en silencio aquí y lo dice', function () {
    $this->socialIn('messenger', ['message' => ['mid' => 'm_B7', 'text' => 'Hola']]);
    expect(($this->block)($this->chatOf($this->messenger))->json('blocked.scope'))->toBe('provider')
        ->and(($this->asked)('/5551/moderate_conversations'))->toBe([['POST', ['user_ids' => [['id' => '9001']], 'actions' => ['block_user']]]]);
    ($this->unblock)($this->chatOf($this->messenger))->assertOk()->assertJson(['blocked' => null]);
    expect(($this->asked)('/5551/moderate_conversations')[1][1]['actions'])->toBe(['unblock_user']);

    $this->socialIn('instagram', ['message' => ['mid' => 'm_B8', 'text' => 'Hola']], '7001');
    $this->onGraph = fn (string $path) => str_ends_with($path, '/moderate_conversations') ? Http::response(['error' => ['code' => 1]], 400) : null;
    expect(($this->block)($this->chatOf($this->instagram))->json('blocked.scope'))->toBe('failed');
    $message = $this->socialIn('instagram', ['message' => ['mid' => 'm_B9', 'text' => 'Contesten']], '7001') ?? $this->stored('m_B9');
    expect($message->payload['quiet'])->toBeTrue()->and($this->chatOf($this->instagram)->status)->toBe('closed');
    // Un intento que se quedó sin respuesta pudo haber entrado: al desbloquear también se quita allá, y si no se puede no estorba.
    ($this->unblock)($this->chatOf($this->instagram))->assertOk()->assertJson(['blocked' => null]);
    expect(last(($this->asked)('/5551/moderate_conversations'))[1]['actions'])->toBe(['unblock_user']);
});

it('en un canal que no deja bloquear queda solo en silencio aquí', function () {
    $chat = $this->in(function (): Conversation {
        $account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'zender', 'display_name' => 'Otro número', 'status' => 'active', 'external_id' => 'z1', 'config' => []]);
        $contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'country' => 'CO', 'phone' => '+573009998877']);

        return Conversation::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $account->id, 'contact_id' => $contact->id, 'status' => 'open', 'last_inbound_at' => now()]);
    });
    expect(($this->block)($chat)->json('blocked.scope'))->toBe('here')->and($this->graph)->toBe([]);
    ($this->unblock)($chat->fresh())->assertOk();
    expect($chat->fresh()->isBlocked())->toBeFalse();
});

it('desbloquear: si Meta no deja, sigue bloqueada y lo dice; si deja, vuelve a escribir como siempre', function () {
    ($this->say)('wamid.B10', 'Hola');
    $chat = $this->chatOf($this->wa);
    ($this->block)($chat);
    $this->onGraph = fn (string $path) => str_ends_with($path, '/block_users') ? Http::response(['error' => ['code' => 139103]], 500) : null;
    ($this->unblock)($chat->fresh())->assertUnprocessable()->assertJson(['message' => 'Meta no dejó desbloquear a esta persona ahora. Intenta otra vez en unos minutos.']);
    expect($chat->fresh()->isBlocked())->toBeTrue();

    $this->onGraph = fn (string $path) => str_ends_with($path, '/block_users') ? Http::response(['messaging_product' => 'whatsapp', 'block_users' => ['removed_users' => [['input' => '+573001234567', 'wa_id' => '573001234567']]]]) : null;
    ($this->unblock)($chat->fresh())->assertOk()->assertJson(['blocked' => null]);
    ($this->say)('wamid.B11', 'Gracias');
    expect($chat->fresh())->status->toBe('open')->unread_count->toBe(1)
        ->and(($this->write)($this->wa)->status)->toBe(DispatchResult::QUEUED)
        ->and($this->in(fn () => ConversationEvent::query()->whereIn('kind', ['blocked', 'unblocked'])->orderBy('id')->pluck('kind')->all()))->toBe(['blocked', 'unblocked']);
});

it('si llama, no suena ni reabre el chat', function () {
    config(['igr-messaging.meta.calls.enabled' => true]);
    ($this->say)('wamid.B12', 'Hola');
    $this->in(function () {
        $this->wa->forceFill(['messaging_limit_tier' => 'TIER_2K'])->save();
        CallingAccount::remember($this->wa->fresh(), ['enabled' => true]);
    });
    $chat = $this->chatOf($this->wa);
    ($this->block)($chat);
    $this->metaPost(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'calls', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'calls' => [['id' => 'wacid.B1', 'to' => '573000000000', 'from' => '573001234567', 'event' => 'connect', 'timestamp' => (string) now()->getTimestamp(), 'direction' => 'USER_INITIATED', 'session' => ['sdp_type' => 'offer', 'sdp' => "v=0\r\n"]]],
    ]]]]]]);
    $call = Call::withoutWorkspaceScope()->sole();
    expect($call->status)->toBe(Call::MISSED)->and($call->end_reason)->toBe('blocked')
        ->and($chat->fresh())->status->toBe('closed')->unread_count->toBe(0)->awaiting_since->toBeNull();
});

it('al unir dos perfiles, si uno estaba bloqueado sigue bloqueado', function () {
    ($this->say)('wamid.B20', 'Hola');
    $chat = $this->chatOf($this->wa);
    ($this->block)($chat);
    $this->travel(1)->hours();
    [$winner, $loser] = $this->in(function () use ($chat): array {
        $other = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'country' => 'CO']);
        Conversation::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'contact_id' => $other->id, 'status' => 'open', 'unread_count' => 2, 'last_message_at' => now()]);

        return [$other, Contact::query()->findOrFail($chat->contact_id)];
    });
    $this->in(fn () => app(MergeContacts::class)->handle($winner, $loser, 'manual'));
    expect($this->chatOf($this->wa))->isBlocked()->toBeTrue()->blocked_scope->toBe('provider')->status->toBe('closed')->unread_count->toBe(0)->contact_id->toBe($winner->id);
});

it('la lista de bloqueados y los permisos: cada quien ve los suyos y nadie toca los de otro negocio', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    ($this->say)('wamid.B13', 'Hola');
    $chat = $this->chatOf($this->wa);
    $chat->forceFill(['assignee_id' => $this->owner->id])->save();
    ($this->block)($chat);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/blocked")->assertOk()->json('data'))->toHaveCount(1)
        ->sequence(fn ($row) => $row->toMatchArray(['id' => $chat->publicId(), 'channel' => 'whatsapp', 'scope' => 'provider', 'by' => $this->owner->name]));
    expect($this->actingAs($agent)->getJson("{$this->api}/blocked")->assertOk()->json('data'))->toBe([]);
    $this->actingAs($agent)->deleteJson(($this->path)($chat))->assertNotFound();

    $stranger = $this->userWith2fa();
    $other = $this->workspaceFor($stranger);
    $this->actingAs($stranger)->postJson("/api/w/{$other->publicId()}/inbox/conversations/{$chat->publicId()}/block")->assertNotFound();
    $this->actingAs($stranger)->deleteJson("/api/w/{$other->publicId()}/inbox/conversations/{$chat->publicId()}/block")->assertNotFound();
    expect($this->actingAs($stranger)->getJson("/api/w/{$other->publicId()}/inbox/blocked")->assertOk()->json('data'))->toBe([])
        ->and($chat->fresh()->isBlocked())->toBeTrue();
});
