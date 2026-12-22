<?php

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MetaChatFixtures;

/*
 * Las lecturas y los borrados de Messenger e Instagram (0.80.0): el «visto» busca la misma cuenta a la que entran los
 * mensajes, y lo que alguien borra se quita del chat con sus archivos, como en WhatsApp.
 */

uses(MetaChatFixtures::class);

beforeEach(function () {
    $this->setUpMetaChat();
});

it('el visto de Messenger marca lo enviado aunque la misma página esté en otra cuenta desconectada', function () {
    $this->travel(-1)->days();
    $old = $this->workspaceFor($this->owner);
    app(CurrentWorkspace::class)->run($old, fn () => $this->socialAccount('messenger', '5551', ['workspace_id' => $old->id, 'status' => 'disconnected']));
    $this->travel(1)->days();

    $this->socialIn('messenger', ['message' => ['mid' => 'm_IN1', 'text' => 'Hola']]);
    $chat = $this->chatOf($this->messenger);
    $this->in(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $chat->contact_id, $this->messenger->channel, MessageKind::Service,
        'inbox', context: ['text' => 'Hola, ¿en qué te ayudo?'], idempotencyKey: 'k1', channelAccountId: $this->messenger->id)));
    $out = Message::withoutWorkspaceScope()->where('direction', 'out')->sole();
    expect($out->status)->toBe('sent');

    $this->travel(1)->minutes();
    $this->socialIn('messenger', ['read' => ['watermark' => now()->getTimestampMs()]]);
    expect($out->refresh()->status)->toBe('read')->and($out->read_at)->not->toBeNull();
});

it('lo que el cliente borra en Instagram se quita del chat, con todas sus fotos', function () {
    Storage::fake(InboxMedia::DISK);
    Queue::fake();
    $photo = fn (string $n) => ['type' => 'image', 'payload' => ['url' => 'https://cdn.test/'.$n.'.jpg']];
    $this->socialIn('instagram', ['message' => ['mid' => 'm_IN1', 'text' => 'Me interesa este', 'attachments' => [$photo('a'), $photo('b')]]]);
    $this->socialIn('instagram', ['message' => ['mid' => 'm_IN10', 'text' => 'Y otro mensaje']]);
    [$first, $second, $other] = [$this->stored('m_IN1'), $this->stored('m_IN1#2'), $this->stored('m_IN10')];
    $file = $this->in(fn () => MessageAttachment::query()->where('message_id', $first->id)->sole());
    Storage::disk(InboxMedia::DISK)->put('inbox/x/a.jpg', 'foto');
    $file->forceFill(['disk_path' => 'inbox/x/a.jpg'])->save();
    $chat = $this->chatOf($this->instagram);
    $unread = $chat->unread_count;
    Event::fake([InboxUpdated::class]);

    $this->socialIn('instagram', ['message' => ['mid' => 'm_IN1', 'is_deleted' => true]]);

    expect($first->refresh()->payload)->toMatchArray(['type' => 'image', 'revoked' => true])->not->toHaveKeys(['text', 'media'])
        ->and($second->refresh()->payload['revoked'])->toBeTrue()
        ->and($other->refresh()->payload)->toHaveKey('text', 'Y otro mensaje')->not->toHaveKey('revoked')
        ->and(MessageAttachment::withoutWorkspaceScope()->whereIn('message_id', [$first->id, $second->id])->count())->toBe(0)
        ->and(Storage::disk(InboxMedia::DISK)->exists('inbox/x/a.jpg'))->toBeFalse()
        ->and(Message::withoutWorkspaceScope()->where('direction', 'in')->count())->toBe(3)
        ->and($chat->refresh()->unread_count)->toBe($unread);
    Event::assertDispatched(InboxUpdated::class, fn (InboxUpdated $e) => $e->reason === 'edited' && $e->conversationId === $chat->publicId());
    $rows = $this->in(fn () => app(InboxQuery::class)->detail($chat))['messages'];
    expect($rows[0]['type'])->toBe('revoked')->and($rows[0]['text'])->toBeNull()->and($rows[0]['attachments'])->toBe([]);
});

it('lo que el negocio borra desde su app también se quita, y solo en la cuenta del aviso', function () {
    $this->socialIn('instagram', ['message' => ['mid' => 'm_IN1', 'text' => 'Hola']]);
    $echo = ['sender' => ['id' => '1784'], 'recipient' => ['id' => '9001']];
    $this->socialIn('instagram', $echo + ['message' => ['mid' => 'm_APP', 'text' => 'Ya te respondo', 'is_echo' => true]]);
    $sent = $this->stored('m_APP');
    expect($sent->payload['text'])->toBe('Ya te respondo');

    // El mismo ID en la página de Messenger no toca el de Instagram.
    $this->socialIn('messenger', ['message' => ['mid' => 'm_APP', 'is_deleted' => true]]);
    expect($sent->refresh()->payload)->not->toHaveKey('revoked');

    $this->socialIn('instagram', $echo + ['message' => ['mid' => 'm_APP', 'is_echo' => true, 'is_deleted' => true]]);
    expect($sent->refresh()->payload['revoked'])->toBeTrue()->and($sent->payload)->not->toHaveKey('text');
});
