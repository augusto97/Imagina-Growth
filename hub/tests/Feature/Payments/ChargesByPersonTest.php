<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Cobros» (0.84.0, modulos.md M11): lo que hay que devolverle a quien canceló sale en «Por devolver»; un enlace que ya venció no
 * es algo que falte por cobrar, y se le cobra a una persona sin pasar por su chat.
 */

beforeEach(function () {
    $this->setUpMessaging();
    // Un jueves a las 10 de la mañana: dentro del horario legal de Colombia.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->base = "/api/w/{$this->ws->publicId()}";
    $this->api = "{$this->base}/payments/links";
    $this->made = [];
    Http::fake([
        'https://graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]),
        'https://api.mercadopago.com/checkout/preferences' => function (HttpRequest $r) {
            $this->made[] = $r->data();

            return Http::response(['id' => 'pref-'.count($this->made), 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id='.count($this->made)], 201);
        },
        'https://api.mercadopago.com/*' => fn () => Http::response(['results' => []]),
    ]);
    $this->gateway = ($this->in)(fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'name' => 'MP', 'mode' => 'production', 'currency' => 'COP',
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'APP_USR-token-del-negocio-1234567890'], 'external_id' => '1']));
    $this->link = fn (array $more = []) => ($this->in)(fn () => PaymentLink::query()->forceCreate($more + ['workspace_id' => $this->ws->id, 'payment_account_id' => $this->gateway->id, 'provider' => 'mercadopago',
        'contact_id' => $this->contact->id, 'kind' => 'payment', 'concept' => 'Asesoría', 'amount' => '80000.00', 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'inbox',
        'url' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=1', 'expires_at' => now()->addDays(2), 'created_at' => now()->subHours(5)]));
    $this->chat = fn (array $more = []) => ($this->in)(fn () => Conversation::query()->forceCreate($more + ['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'contact_id' => $this->contact->id,
        'status' => 'open', 'last_inbound_at' => now()->subHours(3), 'last_message_at' => now()->subHours(3), 'window_expires_at' => now()->addHours(21)]));
    $this->person = "{$this->base}/contacts/{$this->contact->publicId()}/payment-links";
});

it('dice si ya se cobró algo alguna vez, aunque en el periodo no haya nada: solo quien nunca cobró ve cómo empezar', function () {
    $any = fn (string $query = '') => $this->actingAs($this->owner)->getJson("{$this->api}?days=90{$query}")->assertOk()->json('any');
    expect($any())->toBeFalse();
    ($this->link)(['status' => 'paid', 'paid_at' => now()->subYears(2), 'paid_amount' => '80000.00', 'created_at' => now()->subYears(2)]);
    expect($any())->toBeTrue()->and($any('&q=nadie'))->toBeTrue();
    // Quien solo ve lo suyo todavía no ha cobrado nada.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    expect($this->actingAs($agent)->getJson($this->api)->assertOk()->json('any'))->toBeFalse();
});

it('lo pagado de una cita que se canceló sale en «Por devolver» con cada pago por donde entró, y sale de ahí al devolverlo', function () {
    [$appointment, $other] = ($this->in)(function () {
        $service = BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Consulta', 'slug' => 'consulta', 'duration_min' => 30, 'price' => 200000, 'active' => true]);
        $make = fn (string $status) => Appointment::query()->forceCreate(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $service->id, 'starts_at' => now()->addDays(4),
            'ends_at' => now()->addDays(4)->addMinutes(30), 'status' => 'cancelled', 'channel' => 'web', 'payment_status' => $status, 'price' => 60000, 'total' => 200000, 'balance_paid' => 40000, 'currency' => 'COP']);

        return [$make('refund_due'), $make('paid')];
    });
    $paid = ['created_via' => 'booking', 'status' => 'paid', 'paid_at' => now()->subDays(120), 'counts_in' => 'charge', 'created_at' => now()->subDays(121)];
    $deposit = ($this->link)($paid + ['booking_id' => $appointment->id, 'kind' => 'deposit', 'amount' => '60000.00', 'paid_amount' => '55000.00', 'refunded_amount' => '5000.00', 'provider_payment_id' => '9001']);
    $balance = ($this->link)($paid + ['balance_for' => $appointment->id, 'kind' => 'balance', 'amount' => '40000.00', 'paid_amount' => '40000.00', 'provider' => 'manual', 'payment_account_id' => null, 'url' => null]);
    ($this->link)(array_merge($paid, ['counts_in' => null]) + ['balance_for' => $appointment->id, 'kind' => 'balance', 'amount' => '40000.00', 'paid_amount' => '0.00', 'received_amount' => '40000.00', 'review_reason' => 'duplicate']);
    ($this->link)($paid + ['booking_id' => $other->id, 'amount' => '60000.00', 'paid_amount' => '60000.00']); // canceló fuera del plazo: no se devuelve
    ($this->in)(function () use ($appointment, $other, $deposit) {
        $appointment->forceFill(['payment_link_id' => $deposit->id])->save();
        $other->forceFill(['payment_link_id' => PaymentLink::query()->where('booking_id', $other->id)->value('id')])->save();
    });

    // Sin periodo: aunque lo pagaron hace cuatro meses, sigue por hacer.
    $page = $this->actingAs($this->owner)->getJson("{$this->api}?state=refund_due&days=30")->assertOk();
    expect(array_column($page->json('data'), 'id'))->toEqualCanonicalizing([$deposit->publicId(), $balance->publicId()])
        ->and($page->json('totals.refund_due'))->toBe(['count' => 2, 'amounts' => [['currency' => 'COP', 'amount' => '95000.00']]])
        ->and(collect($page->json('data'))->every(fn ($r) => $r['refund_due'] === true && $r['booking']['appointment_id'] === $appointment->publicId()))->toBeTrue();
    $all = collect($this->getJson("{$this->api}?state=paid&days=0")->assertOk()->json('data'));
    expect($all->where('refund_due', true)->pluck('id')->all())->toEqualCanonicalizing([$deposit->publicId(), $balance->publicId()])->and($all)->toHaveCount(4);

    expect($this->get("{$this->api}/export?state=refund_due")->assertOk()->streamedContent())->toContain('Por devolver');

    ($this->in)(fn () => $appointment->forceFill(['payment_status' => 'refunded'])->save());
    $this->getJson("{$this->api}?state=refund_due")->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('totals.refund_due.count', 0);
});

it('un enlace que ya venció no cuenta como pendiente mientras se revisa: sale en «Vencidos» y ya no se puede pagar ni anular', function () {
    $late = ($this->link)(['expires_at' => now()->subMinutes(20), 'created_by' => $this->owner->id]);
    $inProcess = ($this->link)(['expires_at' => now()->subMinutes(20), 'processing_at' => now()->subMinutes(25), 'amount' => '50000.00']);
    $open = ($this->link)(['amount' => '10000.00']);

    $page = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    expect(array_column($page->json('data'), 'id'))->toEqualCanonicalizing([$inProcess->publicId(), $open->publicId()])
        ->and($page->json('totals.pending'))->toBe(['count' => 2, 'amounts' => [['currency' => 'COP', 'amount' => '60000.00']]])
        ->and($page->json('totals.expired'))->toBe(['count' => 1, 'amounts' => [['currency' => 'COP', 'amount' => '80000.00']]]);
    $row = $this->getJson("{$this->api}?state=expired")->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($row)->toMatchArray(['id' => $late->publicId(), 'status' => 'expired', 'url' => null, 'can_cancel' => false, 'refund_due' => false]);
    $csv = $this->get("{$this->api}/export?state=expired")->assertOk()->streamedContent();
    expect($csv)->toContain('Vencido')->not->toContain('Pendiente');
});

it('desde «Cobros» se le cobra a una persona: dice si tiene chat, y sin chat el enlace queda para compartirlo', function () {
    $this->actingAs($this->owner)->getJson($this->person)->assertOk()->assertExactJson(['ready' => true, 'provider' => 'Mercado Pago', 'currency' => 'COP', 'links' => [], 'has_chat' => false]);
    $client = (string) Str::uuid();
    $body = ['kind' => 'deposit', 'concept' => 'Logo', 'amount' => 150000, 'hours' => 24, 'send' => true, 'client_id' => $client];
    $first = $this->postJson($this->person, $body)->assertCreated();
    expect($first->json('link'))->toMatchArray(['kind' => 'deposit', 'concept' => 'Logo', 'amount' => '150000.00', 'status' => 'pending'])
        ->and($first->json('link.url'))->toContain('mercadopago')->and($first->json('status'))->toBeNull()
        ->and($this->getJson($this->api)->json('data.0'))->toMatchArray(['id' => $first->json('link.id'), 'sent_by' => ['kind' => 'user', 'name' => $this->owner->name], 'origin' => 'inbox']);
    // Tocarlo dos veces es el mismo cobro.
    $this->postJson($this->person, $body)->assertCreated()->assertJsonPath('link.id', $first->json('link.id'));
    expect($this->made)->toHaveCount(1);

    $this->postJson($this->person, ['concept' => '', 'amount' => 0])->assertStatus(422)->assertJsonValidationErrors(['concept', 'amount']);
});

it('con chat, el enlace sale por ahí si se pide', function () {
    $chat = ($this->chat)();
    $this->actingAs($this->owner)->getJson($this->person)->assertOk()->assertJsonPath('has_chat', true);
    $sent = $this->postJson($this->person, ['concept' => 'Logo', 'amount' => 150000, 'send' => true, 'client_id' => (string) Str::uuid()])->assertCreated();
    expect($sent->json('status'))->toBe('queued')
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'out')->count()))->toBe(1)
        ->and(($this->in)(fn () => PaymentLink::query()->sole()->conversation_id))->toBe($chat->id);
    $this->postJson($this->person, ['concept' => 'Otro', 'amount' => 1000, 'send' => false])->assertCreated()->assertJsonMissingPath('status');
    expect(($this->in)(fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'out')->count()))->toBe(1);
});

it('un asesor solo le cobra a quien puede abrir, y quien no usa la bandeja no cobra', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $body = ['concept' => 'Logo', 'amount' => 1000];
    $this->actingAs($agent)->postJson($this->person, $body)->assertNotFound();
    $this->getJson($this->person)->assertNotFound();
    ($this->chat)(['assignee_id' => $agent->id]);
    $this->getJson($this->person)->assertOk()->assertJsonPath('has_chat', true);
    $this->postJson($this->person, $body)->assertCreated();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->postJson($this->person, $body)->assertForbidden();
    $this->getJson($this->person)->assertForbidden();
    expect(($this->in)(fn () => Contact::query()->count()))->toBe(1)->and($this->made)->toHaveCount(1);
});
