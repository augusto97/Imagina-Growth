<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Webhooks\Models\WebhookDelivery;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\WebhookText;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../Feature/Api/ApiHelpers.php';
require_once __DIR__.'/../Feature/Bookings/BookingFixtures.php';

/*
 * API y webhooks (0.80.0, hub/CLAUDE.md §4): el token de un negocio no lee ni responde los chats de otro, no agenda con sus
 * clientes ni sus servicios, no ve ni crea cobros suyos, y un webhook nunca lleva el texto de un mensaje ajeno ni se reenvía
 * desde otro negocio.
 */

beforeEach(function () {
    apiEntitlements();
    Http::fake(['*' => Http::response(['ok' => true])]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $made = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $wa = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "400{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $wa->id, 'status' => 'open',
                'last_message_at' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]);
            $message = Message::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'conversation_id' => $chat->id, 'channel' => 'whatsapp', 'channel_account_id' => $wa->id,
                'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbound', 'status' => 'read', 'payload' => ['text' => "Secreto de {$k}"], 'queued_at' => now()]);
            $account = PaymentAccount::query()->create(['workspace_id' => $ws->id, 'provider' => PaymentAccount::MERCADO_PAGO, 'mode' => 'production', 'currency' => 'COP',
                'is_default' => true, 'status' => 'active', 'config' => ['access_token' => "APP_USR-{$k}"]]);
            $link = PaymentLink::query()->create(['workspace_id' => $ws->id, 'payment_account_id' => $account->id, 'provider' => PaymentAccount::MERCADO_PAGO, 'contact_id' => $contact->id,
                'conversation_id' => $chat->id, 'kind' => 'payment', 'concept' => "Servicio {$k}", 'amount' => '100000', 'currency' => 'COP', 'status' => 'pending',
                'url' => "https://mp.test/{$k}", 'external_id' => "pref-{$k}", 'expires_at' => now()->addDays(3), 'created_via' => 'inbox']);
            $service = bookingService($ws);
            $visit = Appointment::query()->create(['workspace_id' => $ws->id, 'service_id' => $service->id, 'contact_id' => $contact->id, 'status' => 'booked', 'channel' => 'manual',
                'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
            $hook = WebhookSubscription::query()->create(['workspace_id' => $ws->id, 'name' => 'Make', 'url' => "https://hooks.{$k}.test/x", 'events' => ['chat.*'],
                'include_pii' => true, 'secret' => 'whsec_prueba', 'status' => 'active', 'consecutive_failures' => 0]);

            return compact('contact', 'chat', 'message', 'link', 'service', 'visit', 'hook');
        });
        [$token] = apiToken($ws, ['conversations:read', 'conversations:write', 'appointments:read', 'appointments:write', 'payments:read', 'payments:write']);
        $this->{$k} = (object) ($made + compact('owner', 'ws', 'token'));
    }
});

it('el token de un negocio solo ve sus chats, sus citas y sus cobros', function () {
    foreach (['conversations' => 'chat', 'appointments' => 'visit', 'payment-links' => 'link', 'booking-services' => 'service'] as $path => $what) {
        $ids = $this->getJson("/api/v1/{$path}", apiHeaders($this->b->token))->assertOk()->json('data.*.id');
        expect($ids)->toBe([$this->b->{$what}->publicId()]);
    }
    foreach (["conversations/{$this->a->chat->publicId()}", "conversations/{$this->a->chat->publicId()}/messages", "conversations/{$this->a->chat->publicId()}/templates",
        "appointments/{$this->a->visit->publicId()}", "payment-links/{$this->a->link->publicId()}", "booking-services/{$this->a->service->publicId()}/slots?date=2027-01-15"] as $path) {
        $this->getJson("/api/v1/{$path}", apiHeaders($this->b->token))->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }
});

it('no responde, agenda, mueve, cancela ni cobra en lo de otro negocio', function () {
    $post = fn (string $path, array $body) => $this->postJson("/api/v1/{$path}", $body, apiHeaders($this->b->token));
    $post("conversations/{$this->a->chat->publicId()}/messages", ['text' => 'Hola'])->assertNotFound();
    $post("appointments/{$this->a->visit->publicId()}/reschedule", ['start' => now()->addDays(2)->toIso8601String()])->assertNotFound();
    $post("appointments/{$this->a->visit->publicId()}/cancel", [])->assertNotFound();
    $visit = ['start' => now()->addDays(2)->toIso8601String()];
    $post('appointments', $visit + ['contact_id' => $this->a->contact->publicId(), 'service_id' => $this->b->service->publicId()])->assertUnprocessable();
    $post('appointments', $visit + ['contact_id' => $this->b->contact->publicId(), 'service_id' => $this->a->service->publicId()])->assertUnprocessable();
    $charge = ['concept' => 'X', 'amount' => 1000];
    $post('payment-links', $charge + ['contact_id' => $this->a->contact->publicId()])->assertUnprocessable();
    $post('payment-links', $charge + ['conversation_id' => $this->a->chat->publicId(), 'send' => true])->assertUnprocessable();

    Http::assertNothingSent();
    expect(Message::withoutWorkspaceScope()->where('direction', 'out')->count())->toBe(0)
        ->and(PaymentLink::withoutWorkspaceScope()->count())->toBe(2)
        ->and(Appointment::withoutWorkspaceScope()->where('status', 'booked')->count())->toBe(2);
});

it('un webhook no lleva el texto de un mensaje de otro negocio ni se reenvía desde otro', function () {
    $delivery = fn (object $of) => (new WebhookDelivery)->forceFill(['workspace_id' => $this->b->ws->id, 'subscription_id' => $this->b->hook->id, 'event' => 'chat.message_received',
        'payload' => json_encode(['id' => 'x', 'data' => ['message_id' => $of->message->publicId()]])]);
    expect(WebhookText::fill($this->b->hook, $delivery($this->a)))->not->toContain('Secreto')
        ->and(WebhookText::fill($this->b->hook, $delivery($this->b)))->toContain('Secreto de b');

    $body = ['since' => now()->subDay()->toIso8601String()];
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->b->ws->publicId()}/webhooks/{$this->a->hook->publicId()}/replay-failed", $body)->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->a->ws->publicId()}/webhooks/{$this->a->hook->publicId()}/replay-failed", $body)->assertNotFound();
});
