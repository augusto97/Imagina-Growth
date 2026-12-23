<?php

use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Tasks\StartChatTask;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SocialIdentity;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/../Agent/ChatBookingFixtures.php';

/*
 * Ayudas de las pruebas de las acciones del chat de punta a punta (0.79.0): la acción que inicia el asesor y lo que escribe la
 * persona por el camino real (`InboundHandler` y sus oyentes). Llevan el prefijo `cta`; el chat y los servicios son los de
 * `ChatBookingFixtures`.
 */

/** @param array<string, mixed> $input */
function ctaStart($test, string $kind = 'booking', array $input = [], ?Conversation $chat = null, ?User $user = null): ChatTask
{
    return ($test->in)(fn () => app(StartChatTask::class)->handle($test->ws, ($chat ?? $test->chat)->refresh(), $kind, $input, $user ?? $test->owner));
}

/** La persona escribe (o toca `$button`) por el canal de ese chat. */
function ctaSays($test, ?string $text, ?Conversation $chat = null, ?string $button = null, string $type = 'text', ?string $media = null): Message
{
    $chat ??= $test->chat;

    return ($test->in)(function () use ($test, $text, $chat, $button, $type, $media): Message {
        $account = ChannelAccount::query()->findOrFail($chat->channel_account_id);
        $in = new InboundMessage(from: $account->channel->isSocial() ? '9009001' : '+573001234567', providerMessageId: 'in.'.Str::random(14), type: $button !== null ? 'interactive' : $type,
            at: CarbonImmutable::now(), text: $text, buttonPayload: $button, profileName: 'Ana', mediaId: $media, mediaMime: $media !== null ? 'image/jpeg' : null);
        $message = $account->channel->value === 'web'
            ? app(InboundHandler::class)->handleWeb($account, $test->contact->fresh(), $in, null, null)
            : app(InboundHandler::class)->handle($account, $in);
        // Dos mensajes en el mismo milisegundo no existen: el reloj de la prueba está quieto y los ID llevan la hora.
        $test->travel(2)->seconds();

        return $message ?? throw new RuntimeException('El mensaje no entró');
    });
}

/** Otro canal para la misma persona, con su chat abierto. */
function ctaChat($test, string $channel, string $provider): Conversation
{
    Http::fake(['whats.test/*' => function (HttpRequest $request) use ($test) {
        $test->graph[] = json_decode($request->body(), true);

        return Http::response(['data' => ['id' => 'iw-'.Str::random(8), 'status' => 'queued']], 201);
    }]);
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test']);
    $account = ($test->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $test->ws->id, 'channel' => $channel, 'provider' => $provider, 'display_name' => $channel,
        'status' => 'active', 'external_id' => '99', 'identity' => $channel === 'whatsapp' ? '+573105550000' : '99',
        'config' => ['access_token' => 'token-de-prueba', 'page_access_token' => 'token-de-prueba', 'page_id' => '99', 'ig_user_id' => '99', 'api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '99']]));
    if ($account->channel->isSocial()) {
        ($test->in)(fn () => ContactIdentity::query()->insertOrIgnore(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id,
            'type' => SocialIdentity::type($account->channel), 'value' => SocialIdentity::value($account, '9009001'), 'first_seen_at' => now(), 'last_seen_at' => now()]));
    }

    return cbrChat($test, $account, ['opened_at' => now()]);
}

/** @return list<string> los textos que salieron en ese chat, en orden */
function ctaSent($test, ?Conversation $chat = null): array
{
    return ($test->in)(fn () => Message::query()->where('direction', 'out')->where('conversation_id', ($chat ?? $test->chat)->id)->orderBy('id')->get()
        ->map(fn (Message $m) => (string) (((array) $m->payload)['text'] ?? ''))->all());
}

function ctaTask($test, ?Conversation $chat = null): ?ChatTask
{
    return ($test->in)(fn () => ChatTask::query()->where('conversation_id', ($chat ?? $test->chat)->id)->orderByDesc('id')->first());
}

/** @return list<string> */
function ctaNotes($test): array
{
    return ($test->in)(fn () => ConversationNote::query()->where('conversation_id', $test->chat->id)->orderBy('id')->pluck('body')->all());
}

/** @return list<array<string, mixed>> los eventos de la acción en la historia del chat */
function ctaEvents($test): array
{
    return ($test->in)(fn () => ConversationEvent::query()->where('conversation_id', $test->chat->id)->where('kind', 'chat_task')->orderBy('id')->get()
        ->map(fn (ConversationEvent $e) => ['actor' => $e->actor] + (array) $e->data)->all());
}

/** @return list<array{kind: string, title: string, body: string|null}> los avisos que le llegaron a alguien */
function ctaNotices($test, ?User $user = null): array
{
    return ($test->in)(fn () => Notice::query()->where('user_id', ($user ?? $test->owner)->id)->orderBy('id')->get()
        ->map(fn (Notice $n) => ['kind' => $n->kind, 'title' => $n->title, 'body' => $n->body])->all());
}
