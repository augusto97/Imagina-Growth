<?php

require_once __DIR__.'/../Leads/LeadsHelpers.php';

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Measurement\AdChats\ChatConversions;
use App\Domain\Measurement\Conversions\Platforms\MetaMessagingTarget;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdChatArrival;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Payments\Actions\SettlePaymentLink;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Ingest\Events\EventIngested;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * Las ventas y los leads de los chats que llegan de un anuncio de clic a WhatsApp se le cuentan a Meta (0.75.0, modulos.md
 * M06): por el conjunto de datos del número y con su `ctwa_clid`, una sola vez, sin repetir lo que ya cuenta la web.
 */

beforeEach(function () {
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    FakeMessageDispatcher::install();
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
    $this->contact = leadsContact($this, ['phone' => '+573001234567']);
    $this->api = "/api/w/{$this->ws->publicId()}/measurement/whatsapp-ads";
});

function ccMeta($test, DestinationMode $mode = DestinationMode::ServerOnly, ?array $events = null): AdDestination
{
    return leadsRun($test, fn () => AdDestination::query()->create([
        'workspace_id' => $test->ws->id, 'platform' => Platform::Meta, 'name' => 'Meta', 'config' => ['dataset_id' => '123456789012345', 'access_token' => 'EAAB-web'],
        'mode' => $mode, 'status' => 'active', 'events_enabled' => $events,
    ]));
}

/** La persona escribió por un anuncio de clic a WhatsApp a un número del proveedor dado. */
function ccArrival($test, int $daysAgo = 1, string $provider = 'meta_cloud'): ChannelAccount
{
    return leadsRun($test, function () use ($test, $daysAgo, $provider) {
        $account = ChannelAccount::query()->create(['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => $provider, 'display_name' => 'WA', 'status' => 'active',
            'external_id' => '1111', 'config' => ['waba_id' => '987654321', 'phone_number_id' => '1111', 'access_token' => 'EAAB-numero', MetaMessagingTarget::DATASET_KEY => '555000111222']]);
        $message = Message::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $account->id, 'channel' => 'whatsapp',
            'provider' => $provider, 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => 'Hola', 'ctwa_clid' => 'ARAkLk-clid']]);
        AdChatArrival::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'message_id' => $message->id, 'channel' => 'whatsapp',
            'platform' => 'meta', 'source_type' => 'ad', 'ad_id' => '120200000000', 'has_click_id' => true, 'arrived_at' => now()->subDays($daysAgo)]);

        return $account;
    });
}

/**
 * Un pedido pagado en vivo, como lo publica la ingesta.
 *
 * @param  array<string, mixed>  $order
 */
function ccOrder($test, string $via, array $order = [], array $context = ['consent' => ['marketing' => true]], string $id = '501'): void
{
    $eventId = (string) Str::uuid7();
    event(new EventIngested($test->ws->id, $test->site->id, 'order.paid', $eventId, $test->contact->id, [
        'event_id' => $eventId, 'event' => 'order.paid', 'occurred_at' => now()->toIso8601String(),
        'source' => ['type' => 'server', 'platform' => 'woocommerce', 'site_id' => $test->site->publicId()],
        'identity' => ['email' => $test->contact->email],
        'context' => $context,
        'properties' => ['order' => $order + ['order_id' => $id, 'status' => 'processing', 'created_via' => $via, 'currency' => 'COP', 'items' => [],
            'totals' => ['subtotal' => '185000', 'discount' => '0', 'shipping' => '0', 'tax' => '0', 'total' => '185000.00', 'refunded' => '0'],
            'payment_method' => ['id' => 'wompi', 'title' => 'Wompi', 'is_offline' => false]]],
    ]));
}

/** @return Collection<int, array<string, mixed>> lo que recibió Meta: el evento con `_to` = web o chat */
function ccSent(): Collection
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($r) => str_ends_with($r->url(), '/events') && str_contains($r->url(), 'graph.facebook.com'))
        ->flatMap(fn ($r) => array_map(fn ($e) => $e + ['_to' => str_contains($r->url(), '/555000111222/') ? 'chat' : 'web', '_auth' => $r->header('Authorization')[0] ?? null], (array) ($r['data'] ?? [])))->values();
}

it('un pedido del enlace de pago del chat de un anuncio sale como Purchase por el número, una vez y sin repetirse por la web', function () {
    ccMeta($this);
    ccArrival($this);

    ccOrder($this, 'imagina-growth');

    $event = ccSent()->sole();
    expect($event)->toMatchArray(['_to' => 'chat', '_auth' => 'Bearer EAAB-numero', 'event_name' => 'Purchase', 'action_source' => 'business_messaging', 'messaging_channel' => 'whatsapp'])
        ->and($event['user_data'])->toMatchArray(['ctwa_clid' => 'ARAkLk-clid', 'whatsapp_business_account_id' => '987654321'])
        ->and($event['custom_data'])->toMatchArray(['value' => 185000, 'currency' => 'COP', 'order_id' => '501']);

    // El mismo pedido otra vez (pasó de pagado a en espera y volvió, con otro evento): no se cuenta dos veces.
    ccOrder($this, 'imagina-growth');
    expect(ccSent())->toHaveCount(1);
});

it('un pedido que se creó a mano en la tienda también, aunque el pedido no traiga el consentimiento del navegador', function () {
    ccMeta($this);
    ccArrival($this);

    ccOrder($this, 'admin', context: []);

    expect(ccSent()->sole())->toMatchArray(['_to' => 'chat', 'event_name' => 'Purchase']);
});

it('lo que se compra en el sitio lo cuenta la web, aunque la persona haya llegado por el chat', function () {
    ccMeta($this);
    ccArrival($this);

    ccOrder($this, 'checkout');

    expect(ccSent()->sole())->toMatchArray(['_to' => 'web', 'event_name' => 'Purchase']);
});

it('con el píxel en el sitio, un enlace de pago en línea se queda en la web y una transferencia sale por el chat', function () {
    ccMeta($this, DestinationMode::Full);
    ccArrival($this);

    ccOrder($this, 'imagina-growth');
    expect(ccSent()->sole()['_to'])->toBe('web');

    // Con transferencia la página de gracias todavía no lo da por pagado: el píxel no avisó.
    ccOrder($this, 'imagina-growth', ['payment_method' => ['id' => 'bacs', 'is_offline' => true]], id: '502');
    expect(ccSent())->toHaveCount(2)->and(ccSent()->last())->toMatchArray(['_to' => 'chat'])
        ->and(ccSent()->last()['custom_data']['order_id'])->toBe('502');
});

it('sin anuncio en el plazo, con un número no oficial o sin el permiso de anuncios, no sale por el chat', function () {
    ccMeta($this);
    ccArrival($this, daysAgo: ChatConversions::PURCHASE_DAYS + 1);
    ccOrder($this, 'imagina-growth');
    expect(ccSent()->pluck('_to')->all())->toBe(['web']);

    leadsRun($this, fn () => AdChatArrival::query()->update(['arrived_at' => now()->subDays(20)]));
    leadsRun($this, fn () => ChannelAccount::query()->update(['provider' => 'imagina_whats']));
    ccOrder($this, 'imagina-growth', id: '502');
    expect(ccSent()->pluck('_to')->all())->toBe(['web', 'web']);

    // La persona quitó el permiso de anuncios.
    leadsRun($this, fn () => ChannelAccount::query()->update(['provider' => 'meta_cloud']));
    DB::table('contact_consents')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel' => 'ads', 'purpose' => 'marketing', 'status' => 'revoked', 'source' => 'manual']);
    ccOrder($this, 'imagina-growth', context: [], id: '503');
    expect(ccSent())->toHaveCount(2);
});

it('el lead que nace en el chat del anuncio sale como LeadSubmitted; el de un formulario no', function () {
    ccMeta($this);
    ccArrival($this);
    $capture = fn (string $origin, string $ref) => leadsRun($this, fn () => app(LeadIntake::class)->capture(new LeadIntakeInput(
        workspaceId: $this->ws->id, contactId: $this->contact->id, origin: $origin, originRef: $ref, source: ['channel' => $origin])));

    $capture('form', 'f1');
    expect(ccSent())->toHaveCount(0);
    leadsRun($this, fn () => Lead::query()->delete());

    $capture('whatsapp', 'c1');
    $capture('whatsapp', 'c1');
    expect(ccSent()->sole())->toMatchArray(['_to' => 'chat', 'event_name' => 'LeadSubmitted', 'action_source' => 'business_messaging'])
        ->and(ccSent()->sole())->not->toHaveKey('custom_data');
});

it('un lead ganado con valor sale por el chat y no también por el destino de Meta', function () {
    ccMeta($this);
    ccArrival($this);
    $lead = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'stage' => 'qualified', 'origin' => 'whatsapp',
        'score' => 30, 'temperature' => 'warm', 'score_reasons' => [], 'last_activity_at' => now()]));
    leadsRun($this, fn () => $lead->forceFill(['qualified_conversion_at' => now()])->save());

    leadsRun($this, fn () => app(ChangeLeadStage::class)->handle($this->ws, $lead, 'won', 'user', null, '1200000'));

    $event = ccSent()->sole();
    expect($event)->toMatchArray(['_to' => 'chat', 'event_name' => 'Purchase'])->and($event['custom_data'])->toMatchArray(['value' => 1200000, 'currency' => 'COP'])
        ->and(leadsActivities($this, $lead)->firstWhere('kind', 'conversion')->data)->toMatchArray(['status' => 'queued', 'platforms' => ['meta']]);
});

it('un cobro del chat sin lead sale una vez; si gana un lead, sale con el lead', function () {
    ccMeta($this);
    ccArrival($this);
    $pay = function (?Lead $lead, string $tx) {
        $link = leadsRun($this, fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'payment_account_id' => (string) Str::ulid(), 'provider' => 'wompi', 'contact_id' => $this->contact->id,
            'lead_id' => $lead?->id, 'kind' => 'payment', 'concept' => 'Asesoría', 'amount' => '90000.00', 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'inbox']));
        $payment = new GatewayPayment(id: $tx, status: 'approved', amount: '90000.00', currency: 'COP', method: 'NEQUI', paidAt: CarbonImmutable::now());
        leadsRun($this, fn () => app(SettlePaymentLink::class)->handle($link, $payment));
        leadsRun($this, fn () => app(SettlePaymentLink::class)->handle($link, $payment));

        return $link->refresh();
    };

    expect($pay(null, 'tx-1')->counts_in)->toBe('charge')
        ->and(ccSent()->sole())->toMatchArray(['_to' => 'chat', 'event_name' => 'Purchase'])
        ->and(ccSent()->sole()['custom_data'])->toMatchArray(['value' => 90000, 'currency' => 'COP']);

    $lead = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'stage' => 'new', 'origin' => 'whatsapp',
        'score' => 30, 'temperature' => 'warm', 'score_reasons' => [], 'last_activity_at' => now()]));
    expect($pay($lead, 'tx-2')->counts_in)->toBe('lead')
        ->and(ccSent()->where('event_name', 'Purchase'))->toHaveCount(2);
});

it('una cita que se reservó con un anticipo es una sola compra: el pago de lo que faltaba no manda otra', function () {
    ccMeta($this);
    ccArrival($this);
    foreach ([true, false] as $i => $withLead) {
        $sent = ccSent()->where('event_name', 'Purchase')->count();
        [$deposit, $balance] = leadsRun($this, function () use ($i, $withLead) {
            $lead = $withLead ? Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'stage' => 'new', 'origin' => 'booking', 'score' => 30, 'temperature' => 'warm', 'score_reasons' => [], 'last_activity_at' => now()]) : null;
            $link = fn (array $extra) => PaymentLink::query()->create($extra + ['workspace_id' => $this->ws->id, 'payment_account_id' => (string) Str::ulid(), 'provider' => 'wompi', 'contact_id' => $this->contact->id,
                'concept' => 'Asesoría', 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'booking']);
            $deposit = $link(['kind' => 'deposit', 'amount' => '24000.00', 'booking_id' => (string) Str::ulid(), 'lead_id' => $lead?->id]);
            $a = Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => (string) Str::ulid(), 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
                'status' => 'confirmed', 'channel' => 'page', 'manage_token' => str_repeat((string) $i, 40), 'payment_status' => 'paid', 'price' => '24000', 'total' => '80000', 'currency' => 'COP', 'payment_link_id' => $deposit->id]);
            $a->forceFill(['balance_due' => '56000'])->save();

            return [$deposit, $link(['kind' => 'balance', 'amount' => '56000.00', 'balance_for' => $a->id])];
        });
        foreach ([$deposit, $balance] as $n => $link) {
            leadsRun($this, fn () => app(SettlePaymentLink::class)->handle($link, new GatewayPayment(id: "tx-{$i}-{$n}", status: 'approved', amount: (string) $link->amount, currency: 'COP', method: 'NEQUI', paidAt: CarbonImmutable::now())));
        }
        expect([$deposit->refresh()->counts_in, $balance->refresh()->counts_in])->toBe($withLead ? ['lead', 'lead'] : ['charge', 'charge'])
            ->and(ccSent()->where('event_name', 'Purchase'))->toHaveCount($sent + 1)
            ->and(ccSent()->where('event_name', 'Purchase')->last()['custom_data']['value'])->toEqual(24000);
    }
});

it('el interruptor de Medición manda, y la tarjeta muestra el último aviso y el error', function () {
    // Sin un destino de Meta y sin tocar el interruptor no se le manda nada a Meta.
    ccArrival($this);
    ccOrder($this, 'imagina-growth');
    expect(ccSent())->toHaveCount(0);
    $this->actingAs($this->owner)->getJson($this->api)->assertOk()
        ->assertJson(['available' => true, 'enabled' => false, 'missing_permission' => false, 'last_delivered_at' => null, 'last_error' => null]);

    // Encendido a mano sale aunque no haya un destino del sitio.
    $this->putJson($this->api, ['enabled' => true])->assertOk()->assertJson(['enabled' => true]);
    ccOrder($this, 'imagina-growth', id: '502');
    expect(ccSent())->toHaveCount(1);
    $this->getJson($this->api)->assertOk()->assertJson(['last_event' => 'Purchase', 'delivered_30d' => 1, 'last_error' => null]);

    // Meta niega el permiso: el error queda en la tarjeta.
    Http::swap(new Factory(app('events')));
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => '(#200) Requires whatsapp_business_manage_events permission', 'code' => 200]], 403)]);
    $this->travel(5)->seconds();
    ccOrder($this, 'imagina-growth', id: '503');
    expect($this->getJson($this->api)->assertOk()->json('last_error'))->toContain('whatsapp_business_manage_events');

    // Apagado a mano no sale por el chat aunque haya un destino de Meta: la venta vuelve a la web.
    $this->putJson($this->api, ['enabled' => false])->assertOk()->assertJson(['enabled' => false]);
    ccMeta($this);
    Http::swap(new Factory(app('events')));
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
    ccOrder($this, 'imagina-growth', id: '504');
    expect(ccSent()->sole()['_to'])->toBe('web')
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'measurement.whatsapp_ads_updated')->count())->toBe(2);

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->putJson($this->api, ['enabled' => true])->assertForbidden();
});
