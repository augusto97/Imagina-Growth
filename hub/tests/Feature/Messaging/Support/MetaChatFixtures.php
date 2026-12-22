<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * El chat por Meta (0.80.0): un número de WhatsApp oficial (1111), una página de Messenger (5551) y una cuenta de Instagram
 * (1784), avisos firmados como los manda Meta y una API de Graph de mentira que anota lo que se le pide.
 *
 * @property ChannelAccount $messenger
 * @property ChannelAccount $instagram
 * @property list<array{method: string, path: string, body: array<string, mixed>|null}> $graph
 * @property callable|null $onGraph responde un pedido en lugar de la respuesta de siempre
 */
trait MetaChatFixtures
{
    use MessagingFixtures;

    public function setUpMetaChat(): void
    {
        $this->setUpMessaging();
        $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
        [$this->messenger, $this->instagram] = $this->in(fn () => [
            $this->socialAccount('messenger', '5551'),
            $this->socialAccount('instagram', '1784'),
        ]);
        $this->graph = [];
        $this->onGraph = null;
        Http::fake(['graph.test/*' => function (HttpRequest $r) {
            $path = (string) preg_replace('#^/v[\d.]+/#', '/', (string) parse_url($r->url(), PHP_URL_PATH));
            $body = $r->method() === 'GET' ? null : json_decode($r->body(), true);
            $this->graph[] = ['method' => $r->method(), 'path' => $path, 'body' => $body];
            $custom = $this->onGraph !== null ? ($this->onGraph)($path, $r->method(), $body) : null;
            if ($custom !== null) {
                return $custom;
            }
            $n = count($this->graph);

            return match (true) {
                isset($body['sender_action']) => Http::response(['recipient_id' => (string) ($body['recipient']['id'] ?? '')]),
                ($body['status'] ?? null) === 'read' => Http::response(['success' => true]),
                str_ends_with($path, '/1111/messages') => Http::response(['messages' => [['id' => 'wamid.OUT'.$n]]]),
                str_ends_with($path, '/messages') => Http::response(['recipient_id' => (string) ($body['recipient']['id'] ?? '1'), 'message_id' => 'm_OUT'.$n]),
                str_ends_with($path, '/block_users') => Http::response(['messaging_product' => 'whatsapp', 'block_users' => ['added_users' => [['input' => '+573001234567', 'wa_id' => '573001234567']]]]),
                str_ends_with($path, '/moderate_conversations') => Http::response(['success' => true]),
                default => Http::response(['name' => 'Camila Ríos', 'first_name' => 'Luisa', 'last_name' => 'Gómez', 'id' => '1']),
            };
        }]);
    }

    /** @param array<string, mixed> $extra */
    public function socialAccount(string $channel, string $externalId, array $extra = []): ChannelAccount
    {
        return ChannelAccount::query()->create($extra + ['workspace_id' => $this->ws->id, 'channel' => $channel, 'provider' => 'meta_'.$channel,
            'display_name' => $channel === 'instagram' ? '@mi.negocio' : 'Mi negocio', 'status' => 'active', 'is_default' => true, 'external_id' => $externalId,
            'config' => ['page_id' => '5551', 'page_access_token' => 'EAAP-token-de-la-pagina'] + ($channel === 'instagram' ? ['ig_user_id' => $externalId] : [])]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function in(callable $fn): mixed
    {
        return app(CurrentWorkspace::class)->run($this->ws, $fn);
    }

    /** @param array<string, mixed> $payload */
    public function metaPost(array $payload): TestResponse
    {
        $body = (string) json_encode($payload);

        return $this->call('POST', '/webhooks/meta', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
        ], $body)->assertOk();
    }

    /**
     * Un mensaje del cliente por WhatsApp: `$message` es lo propio de su tipo.
     *
     * @param  array<string, mixed>  $message
     */
    public function waIn(string $id, array $message): ?Message
    {
        $this->metaPost(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
            'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
            'messages' => [$message + ['from' => '573001234567', 'id' => $id, 'timestamp' => (string) now()->getTimestamp()]],
        ]]]]]]);

        return $this->stored($id);
    }

    /**
     * Un evento de Messenger o Instagram (`entry[].messaging[]`), de parte del cliente si no dice otra cosa.
     *
     * @param  array<string, mixed>  $event
     */
    public function socialIn(string $channel, array $event, string $customer = '9001', string $field = 'messaging'): void
    {
        $owner = $channel === 'instagram' ? '1784' : '5551';
        $this->metaPost(['object' => $channel === 'instagram' ? 'instagram' : 'page', 'entry' => [['id' => $owner, 'time' => now()->getTimestampMs(), $field => [
            $event + ['sender' => ['id' => $customer], 'recipient' => ['id' => $owner], 'timestamp' => now()->getTimestampMs()],
        ]]]]);
    }

    public function stored(string $providerMessageId): ?Message
    {
        return Message::withoutWorkspaceScope()->where('provider_message_id', $providerMessageId)->first();
    }

    public function chatOf(ChannelAccount $account): Conversation
    {
        return Conversation::withoutWorkspaceScope()->where('channel_account_id', $account->id)->sole();
    }

    /**
     * Lo que se le pidió a Meta en esa ruta (el final de la dirección).
     *
     * @return list<array<string, mixed>|null>
     */
    public function graphBodies(string $path): array
    {
        return array_values(array_map(fn (array $c) => $c['body'], array_filter($this->graph, fn (array $c) => str_ends_with($c['path'], $path))));
    }
}
