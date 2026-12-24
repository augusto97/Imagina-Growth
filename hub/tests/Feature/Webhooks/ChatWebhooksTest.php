<?php

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Actions\ReversePaymentLink;
use App\Domain\Payments\Actions\SettlePaymentLink;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Webhooks\Actions\SendWebhook;
use App\Domain\Webhooks\Models\WebhookDelivery;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\SubscriptionIndex;
use App\Domain\Webhooks\Support\WebhookEvents;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

// Los avisos del chat y de los cobros por enlace (0.80.0, docs/api-publica.md §9): qué sale, a quién y con qué datos.
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->got = [];
    Http::fake(function (HttpRequest $r) {
        if (str_starts_with($r->url(), 'https://graph.test/')) {
            return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
        }
        if (str_starts_with($r->url(), 'https://hooks.')) {
            $this->got[] = ['to' => parse_url($r->url(), PHP_URL_HOST)] + json_decode($r->body(), true);

            return Http::response('ok');
        }

        return null; // ClickHouse, de verdad
    });
    $this->hook = function (string $host, array $events, bool $pii = false): WebhookSubscription {
        $sub = ($this->in)(fn () => WebhookSubscription::query()->create(['workspace_id' => $this->ws->id, 'name' => $host, 'url' => 'https://'.$host.'/x', 'events' => $events,
            'include_pii' => $pii, 'secret' => 'whsec_prueba', 'status' => 'active', 'consecutive_failures' => 0]));
        SubscriptionIndex::forget($this->ws->id);

        return $sub;
    };
    $this->write = function (string $text, string $id = 'wamid.W1', array $message = []): void {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
            'messages' => [$message + ['from' => '573001234567', 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
    };
    $this->chat = fn (): Conversation => ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->firstOrFail());
    $this->only = fn (string $event, ?string $to = null) => array_values(array_filter($this->got, fn (array $g) => $g['event'] === $event && ($to === null || $g['to'] === $to)));
});

it('un mensaje del cliente avisa sin su texto, y con datos personales activados lo lleva sin guardarlo', function () {
    ($this->hook)('hooks.simple.test', ['chat.*', 'whatsapp.inbound']);
    ($this->hook)('hooks.completo.test', ['chat.message_received', 'whatsapp.inbound'], true);
    ($this->write)('Hola, mi correo es luz@ejemplo.com');

    $message = ($this->in)(fn () => Message::query()->where('direction', 'in')->sole());
    [$simple] = ($this->only)('chat.message_received', 'hooks.simple.test');
    expect($simple['data'])->toBe(['message_id' => $message->publicId(), 'conversation_id' => ($this->chat)()->publicId(), 'channel' => 'whatsapp', 'type' => 'text', 'opted_out' => false])
        ->and($simple['contact_id'])->toBe($this->contact->publicId())->and($simple)->not->toHaveKey('contact');
    [$full] = ($this->only)('chat.message_received', 'hooks.completo.test');
    expect($full['data']['text'])->toBe('Hola, mi correo es luz@ejemplo.com')->and($full['contact']['phone'])->toBe('+573001234567')
        ->and(($this->only)('whatsapp.inbound', 'hooks.completo.test')[0]['data']['text'])->toBe('Hola, mi correo es luz@ejemplo.com')
        ->and(($this->only)('whatsapp.inbound', 'hooks.simple.test')[0]['data'])->not->toHaveKey('text')
        ->and(($this->only)('chat.opened', 'hooks.simple.test')[0]['data'])->toBe(['conversation_id' => ($this->chat)()->publicId(), 'channel' => 'whatsapp', 'by' => 'system']);
    // En lo guardado no queda el texto, y un reenvío después de que el cliente lo borró ya no lo lleva.
    foreach (WebhookDelivery::withoutWorkspaceScope()->get() as $d) {
        expect($d->payload)->not->toContain('luz@ejemplo.com')->and($d->contact_id)->toBe($this->contact->id);
    }
    ($this->in)(fn () => $message->forceFill(['payload' => ['revoked' => true] + $message->payload])->save());
    $row = WebhookDelivery::withoutWorkspaceScope()->where('event', 'chat.message_received')->get()->last();
    $row->forceFill(['status_code' => null, 'error' => null])->save();
    app(SendWebhook::class)->handle($row->id);
    expect(end($this->got)['data'])->not->toHaveKey('text');

    // Al borrar a la persona se van sus entregas, también las de estos avisos (no están en ClickHouse).
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact));
    expect(WebhookDelivery::withoutWorkspaceScope()->count())->toBe(0);
});

it('avisa cuando un chat se asigna, la IA lo pasa a una persona, se cierra y se vuelve a abrir', function () {
    ($this->write)('Hola');
    ($this->hook)('hooks.simple.test', ['chat.*']);
    $id = ($this->chat)()->publicId();
    ($this->in)(function () {
        app(AssignConversation::class)->assign(($this->chat)(), $this->owner->id, 'system');
        app(UpdateConversation::class)->handoff(($this->chat)(), 'needs_person', 'ai', 'Quiere hablar de Luz Pérez');
        app(UpdateConversation::class)->handoff(($this->chat)(), 'Es la mamá de Ana', $this->owner->id);
        app(UpdateConversation::class)->status(($this->chat)(), 'closed', $this->owner->id);
        app(UpdateConversation::class)->status(($this->chat)(), 'open', $this->owner->id);
        app(UpdateConversation::class)->labels(($this->chat)(), ['vip'], $this->owner->id); // esto no avisa
        app(UpdateConversation::class)->status(($this->chat)(), 'closed', $this->owner->id, outcome: 'expensive');
    });
    expect(array_map(fn (array $g) => [$g['event'], array_diff_key($g['data'], ['conversation_id' => 1, 'channel' => 1])], $this->got))->toBe([
        ['chat.assigned', ['by' => 'system', 'assigned_to' => $this->owner->publicId()]],
        ['chat.handoff', ['by' => 'ai', 'reason' => 'needs_person']],
        ['chat.handoff', ['by' => 'team']],
        ['chat.closed', ['by' => 'team', 'resolution_seconds' => 0, 'outcome' => null, 'outcome_name' => null]],
        ['chat.opened', ['by' => 'team']],
        // Cómo terminó (0.88.0), con el nombre que le tiene el negocio.
        ['chat.closed', ['by' => 'team', 'resolution_seconds' => 0, 'outcome' => 'expensive', 'outcome_name' => 'Muy caro']],
    ])->and($this->got[0]['data']['conversation_id'])->toBe($id);
});

it('los chats personales no salen por un webhook', function () {
    ($this->in)(fn () => $this->contact->forceFill(['relationship' => 'personal'])->save());
    ($this->hook)('hooks.completo.test', ['chat.*', 'whatsapp.inbound'], true);
    ($this->write)('¿Llegas a cenar?');
    expect(($this->only)('chat.message_received'))->toBe([])->and(($this->only)('chat.opened'))->toBe([])
        ->and(json_encode($this->got))->not->toContain('cenar');
});

it('avisa el pago de un enlace y su devolución, una vez cada uno; el concepto solo con datos personales', function () {
    ($this->write)('Hola');
    $this->got = [];
    ($this->hook)('hooks.simple.test', ['payment_link.*']);
    ($this->hook)('hooks.completo.test', ['payment_link.paid'], true);
    $link = ($this->in)(function () {
        $account = PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'name' => 'TIENDA', 'mode' => 'production', 'currency' => 'COP',
            'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'x'], 'external_id' => '1']);

        return PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'payment_account_id' => $account->id, 'provider' => 'mercadopago', 'contact_id' => $this->contact->id,
            'conversation_id' => ($this->chat)()->id, 'kind' => 'deposit', 'concept' => 'Anticipo de Ana', 'amount' => '50000.00', 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'inbox']);
    });
    $pay = fn (string $status, ?string $raw = null) => new GatewayPayment(id: '99', status: $status, amount: '50000.00', currency: 'COP', reference: $link->id, method: 'pse',
        paidAt: CarbonImmutable::now(), providerStatus: $raw);
    ($this->in)(function () use ($link, $pay) {
        app(SettlePaymentLink::class)->handle($link, $pay('approved'));
        app(SettlePaymentLink::class)->handle($link->refresh(), $pay('approved'));
        app(ReversePaymentLink::class)->handle($link->refresh(), $pay('refunded'));
    });
    expect(array_map(fn (array $g) => $g['event'], array_values(array_filter($this->got, fn ($g) => $g['to'] === 'hooks.simple.test'))))->toBe(['payment_link.paid', 'payment_link.refunded']);
    $paid = ($this->only)('payment_link.paid', 'hooks.simple.test')[0];
    expect($paid['data'])->toMatchArray(['payment_link_id' => $link->publicId(), 'kind' => 'deposit', 'amount' => '50000.00', 'paid_amount' => '50000.00', 'currency' => 'COP',
        'provider' => 'mercadopago', 'payment_method' => 'pse', 'conversation_id' => ($this->chat)()->publicId(), 'appointment_id' => null])
        ->and($paid['data'])->not->toHaveKey('concept')->and($paid['contact_id'])->toBe($this->contact->publicId())
        ->and(($this->only)('payment_link.paid', 'hooks.completo.test')[0]['data']['concept'])->toBe('Anticipo de Ana');
});

it('cada evento del catálogo existe en el contrato o lo genera el hub para los webhooks', function () {
    $contract = array_map(fn (string $f) => basename($f, '.json'), glob(resource_path('schemas/events/*.json')) ?: []);
    $unknown = array_values(array_diff(WebhookEvents::all(), $contract, WebhookEvents::SYNTHETIC, ['custom.*']));
    expect($unknown)->toBe([])->and(array_diff(WebhookEvents::SYNTHETIC, WebhookEvents::all(), ['webhook.ping']))->toBe([])
        ->and(WebhookEvents::isValidPattern('chat.*'))->toBeTrue()->and(WebhookEvents::isValidPattern('payment_link.paid'))->toBeTrue();
});
