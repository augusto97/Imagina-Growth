<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Payments\Jobs\TellShortPayment;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use App\Ingest\Events\EventIngested;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Cobro sin WooCommerce (0.51.0, modulos.md M11 y M18): el negocio conecta Mercado Pago (Access Token) o Wompi (tres
 * llaves y la URL de eventos), cobra un pago o un anticipo desde el chat o el lead, y al pagarse —la pasarela avisa y el
 * hub vuelve a consultar el pago con la llave del negocio— el lead se gana con lo pagado (el anticipo y el saldo suman) o,
 * sin lead, el cobro cuenta en las ventas desde conversaciones. Las pasarelas son falsas (Http::fake).
 */

const PY_MP_TOKEN = 'APP_USR-1234567890123456-121010-abcdef0123456789abcdef0123456789-123456';
const PY_PUBLIC = 'pub_prod_AbCdEf1234567890';
const PY_PRIVATE = 'prv_prod_ZyXwVu9876543210';
const PY_EVENTS = 'prod_events_Secr3tEvents99';

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->gw = [];
    $this->mpMe = [['id' => 123456, 'nickname' => 'PINTURASLA14', 'site_id' => 'MCO'], 200];
    $this->mpPreference = null;
    $this->mpPayments = [];
    $this->mpSearch = [];
    $this->mpDown = false;
    $this->mpRevoked = false;
    $this->wompiPrivateOk = true;
    $this->wompiTx = [];
    // De qué comercio dice Wompi que es un enlace nuevo y, si se pone, la respuesta con error al crearlo (0.69.9).
    $this->wompiMerchant = PY_PUBLIC;
    $this->wompiLinkError = null;
    Http::fake(fn (HttpRequest $r) => pyRoute($this, $r));
    pyInbound($this, 'wamid.PY1', 'Hola, ¿cuánto es el anticipo del logo?');
    $this->chat = ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->latest('created_at')->firstOrFail());
    // Cada prueba decide si la persona tiene un lead.
    ($this->in)(fn () => Lead::query()->where('contact_id', $this->contact->id)->delete());
});

/** Las pasarelas y WhatsApp de mentiras; cada llamada a una pasarela queda en `$test->gw`. */
function pyRoute($test, HttpRequest $r)
{
    $url = $r->url();
    if (str_starts_with($url, 'https://graph.test/')) {
        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
    }
    if (! str_starts_with($url, 'https://api.mercadopago.com/') && ! str_starts_with($url, 'https://production.wompi.co/')) {
        return null; // ClickHouse y lo demás, de verdad.
    }
    $test->gw[] = ['method' => $r->method(), 'url' => $url, 'body' => $r->data(), 'auth' => $r->header('Authorization')[0] ?? null,
        'public' => $r->header('x-merchant-public-key')[0] ?? null, 'idempotency' => $r->header('X-Idempotency-Key')[0] ?? null];
    if (str_starts_with($url, 'https://api.mercadopago.com/')) {
        if ($test->mpDown) {
            return Http::failedConnection();
        }
        if ($test->mpRevoked) {
            return Http::response(['message' => 'unauthorized'], 401);
        }
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match (true) {
            $path === '/users/me' => Http::response(...$test->mpMe),
            $path === '/checkout/preferences' && $r->method() === 'POST' => Http::response(...($test->mpPreference ?? [[
                'id' => '123456-pref-'.count($test->gw), 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=123456-pref-'.count($test->gw),
            ], 201])),
            str_starts_with($path, '/checkout/preferences/') => Http::response(['id' => 'ok'], 200),
            $path === '/v1/payments/search' => Http::response(['results' => $test->mpSearch]),
            // Un pago de otro vendedor: Mercado Pago no deja verlo con esta llave (0.67.0, C5).
            str_starts_with($path, '/v1/payments/ajeno') => Http::response(['message' => 'forbidden'], 403),
            str_starts_with($path, '/v1/payments/') => isset($test->mpPayments[substr($path, 13)])
                ? Http::response($test->mpPayments[substr($path, 13)]) : Http::response(['message' => 'not found'], 404),
            default => Http::response([], 404),
        };
    }
    if (str_starts_with($url, 'https://production.wompi.co/v1/')) {
        $path = substr((string) parse_url($url, PHP_URL_PATH), 3);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $private = $test->wompiPrivateOk && ($r->header('Authorization')[0] ?? '') === 'Bearer '.PY_PRIVATE;

        return match (true) {
            $path === '/merchants/info' => ($r->header('x-merchant-public-key')[0] ?? null) === PY_PUBLIC
                ? Http::response(['data' => ['id' => 4321, 'name' => 'Pinturas La 14 SAS', 'accepted_currencies' => ['COP']]])
                : Http::response(['error' => ['type' => 'NOT_FOUND_ERROR']], 404),
            // La búsqueda pide la llave privada (401 con una mala); por referencia al azar no trae nada y por fechas, las
            // transacciones con ese estado (0.69.9).
            $path === '/transactions' => ! $private
                ? Http::response(['error' => ['type' => 'INVALID_ACCESS_TOKEN', 'reason' => 'Se esperaba una llave privada']], 401)
                : Http::response(['data' => isset($query['reference']) ? [] : array_values(array_filter($test->wompiTx,
                    fn (array $tx) => ! isset($query['status']) || ($tx['status'] ?? null) === $query['status']))]),
            $path === '/payment_links' => $test->wompiLinkError !== null ? Http::response(...$test->wompiLinkError)
                : Http::response(['data' => ['id' => 'WLnk'.count($test->gw), 'merchant_public_key' => $test->wompiMerchant]], 201),
            str_starts_with($path, '/payment_links/') && $r->method() === 'PATCH' => Http::response(['data' => ['id' => substr($path, 15), 'active' => false]]),
            // Una transacción por ID no pide llave: una que no existe es 404 con cualquiera.
            str_starts_with($path, '/transactions/') => isset($test->wompiTx[substr($path, 14)])
                ? Http::response(['data' => $test->wompiTx[substr($path, 14)]]) : Http::response(['error' => ['type' => 'NOT_FOUND_ERROR']], 404),
            default => Http::response([], 404),
        };
    }

    return null;
}

function pyInbound($test, string $id, string $text)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['id' => $id, 'type' => 'text', 'text' => ['body' => $text], 'from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

/** Una cuenta conectada sin pasar por la pasarela. */
function pyAccount($test, string $provider = PaymentAccount::MERCADO_PAGO, bool $default = true): PaymentAccount
{
    return ($test->in)(fn () => PaymentAccount::query()->create([
        'workspace_id' => $test->ws->id, 'provider' => $provider, 'name' => $provider === 'wompi' ? 'Pinturas La 14 SAS' : 'PINTURASLA14',
        'mode' => 'production', 'currency' => 'COP', 'country' => 'CO', 'is_default' => $default, 'status' => 'active',
        'config' => $provider === 'wompi' ? ['public_key' => PY_PUBLIC, 'private_key' => PY_PRIVATE, 'events_secret' => PY_EVENTS] : ['access_token' => PY_MP_TOKEN],
        'external_id' => $provider === 'wompi' ? '4321' : '123456',
    ]));
}

function pyLead($test, ?Contact $contact = null): Lead
{
    return ($test->in)(function () use ($test, $contact) {
        $pipeline = Pipelines::default($test->ws->id);

        return Lead::query()->create(['workspace_id' => $test->ws->id, 'pipeline_id' => $pipeline->id, 'contact_id' => ($contact ?? $test->contact)->id,
            'stage' => Pipelines::firstOpen($pipeline), 'origin' => 'whatsapp', 'score' => 40, 'temperature' => 'warm', 'score_reasons' => [],
            'source' => ['channel' => 'whatsapp'], 'last_activity_at' => now(), 'owner_id' => $test->owner->id]);
    });
}

/** @param array<string, mixed> $body */
function pyCharge($test, array $body = [], $user = null)
{
    return $test->actingAs($user ?? $test->owner)->postJson("{$test->api}/inbox/conversations/{$test->chat->publicId()}/payment-links", $body + [
        'kind' => 'deposit', 'concept' => 'Diseño del logo', 'amount' => 150000, 'hours' => 48, 'client_id' => (string) Str::uuid(),
    ]);
}

function pyLink($test, string $id): PaymentLink
{
    return ($test->in)(fn () => PaymentLink::findByPublicId($id) ?? throw new RuntimeException('sin enlace'));
}

/** @param array<string, mixed> $extra */
function pyMpPayment($test, string $id, PaymentLink $link, array $extra = []): void
{
    $test->mpPayments[$id] = $extra + [
        'id' => (int) $id, 'status' => 'approved', 'transaction_amount' => (float) $link->amount, 'currency_id' => 'COP',
        'payment_type_id' => 'bank_transfer', 'payment_method_id' => 'pse', 'date_approved' => '2026-12-10T10:30:00.000-05:00',
        'external_reference' => $link->publicId(),
    ];
}

function pyMpWebhook($test, PaymentAccount $account, string $paymentId)
{
    return $test->postJson("/webhooks/pagos/mercadopago/{$account->publicId()}?data.id={$paymentId}&type=payment", ['type' => 'payment', 'action' => 'payment.updated', 'data' => ['id' => $paymentId]]);
}

/** Un evento de Wompi firmado con el secreto de eventos (o con otro, para probar el rechazo). */
function pyWompiEvent($test, PaymentAccount $account, string $txId, string $linkId, int $cents, string $secret = PY_EVENTS, string $event = 'transaction.updated', string $status = 'APPROVED')
{
    $tx = ['id' => $txId, 'status' => $status, 'amount_in_cents' => $cents, 'payment_link_id' => $linkId];
    $timestamp = 1765380600;
    $checksum = hash('sha256', $txId.$status.$cents.$timestamp.$secret);

    return $test->postJson("/webhooks/pagos/wompi/{$account->publicId()}", [
        'event' => $event, 'data' => ['transaction' => $tx], 'environment' => 'prod', 'sent_at' => '2026-12-10T15:30:00.000Z',
        'timestamp' => $timestamp, 'signature' => ['properties' => ['transaction.id', 'transaction.status', 'transaction.amount_in_cents'], 'checksum' => $checksum],
    ]);
}

it('conecta Mercado Pago con el Access Token: revisa la cuenta, guarda la llave cifrada y nunca la devuelve', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", ['provider' => 'mercadopago', 'access_token' => ' '.PY_MP_TOKEN.' '])
        ->assertCreated();

    expect($res->json('data.accounts'))->toHaveCount(1)
        ->and($res->json('data.accounts.0'))->toMatchArray(['provider' => 'mercadopago', 'provider_label' => 'Mercado Pago', 'name' => 'PINTURASLA14',
            'mode' => 'production', 'currency' => 'COP', 'is_default' => true, 'status' => 'active', 'webhook_url' => null])
        ->and($res->json('data.stats'))->toMatchArray(['days' => 30, 'paid' => 0, 'pending' => 0])
        ->and($res->getContent())->not->toContain(PY_MP_TOKEN)
        ->and($this->gw[0])->toMatchArray(['method' => 'GET', 'url' => 'https://api.mercadopago.com/users/me', 'auth' => 'Bearer '.PY_MP_TOKEN]);

    $raw = DB::table('payment_accounts')->where('workspace_id', $this->ws->id)->value('config');
    expect($raw)->not->toContain(PY_MP_TOKEN)
        ->and(($this->in)(fn () => PaymentAccount::query()->sole()->credential('access_token')))->toBe(PY_MP_TOKEN)
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'payments.account_connected')->count()))->toBe(1)
        ->and(app(WorkspaceFeatures::class)->for($this->ws->fresh())['connections']['payments'])->toBeTrue();

    $this->actingAs($this->owner)->getJson("{$this->api}/payments/accounts")->assertOk()->assertJsonPath('data.accounts.0.provider', 'mercadopago');
    // Volver a pegarlo actualiza la misma cuenta.
    $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", ['provider' => 'mercadopago', 'access_token' => PY_MP_TOKEN])->assertOk();
    expect(($this->in)(fn () => PaymentAccount::query()->count()))->toBe(1);
});

it('rechaza un Access Token que no es de Mercado Pago, uno que Mercado Pago no acepta y una cuenta de otra moneda', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", ['provider' => 'mercadopago', 'access_token' => 'clave-cualquiera'])
        ->assertStatus(422)->assertJsonValidationErrors('access_token');
    expect($this->gw)->toBe([]);

    $this->mpMe = [['message' => 'invalid access token'], 401];
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", ['provider' => 'mercadopago', 'access_token' => PY_MP_TOKEN])
        ->assertStatus(422);
    expect($res->json('errors.access_token.0'))->toContain('no aceptó el Access Token');

    $this->mpMe = [['id' => 99, 'nickname' => 'TIENDAMX', 'site_id' => 'MLM'], 200];
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", ['provider' => 'mercadopago', 'access_token' => PY_MP_TOKEN])
        ->assertStatus(422);
    expect($res->json('errors.provider.0'))->toContain('MXN')->toContain('COP')
        ->and(($this->in)(fn () => PaymentAccount::query()->count()))->toBe(0);

    $this->mpDown = true;
    $this->mpMe = [['id' => 123456, 'site_id' => 'MCO'], 200];
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", ['provider' => 'mercadopago', 'access_token' => PY_MP_TOKEN])->assertStatus(422);
    expect($res->json('errors.access_token.0'))->toContain('no respondió');
});

it('conecta Wompi con sus tres llaves y da la URL de eventos para pegar en Wompi', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", [
        'provider' => 'wompi', 'public_key' => PY_PUBLIC, 'private_key' => PY_PRIVATE, 'events_secret' => PY_EVENTS,
    ])->assertCreated();
    $account = ($this->in)(fn () => PaymentAccount::query()->sole());

    expect($res->json('data.accounts.0'))->toMatchArray(['provider' => 'wompi', 'name' => 'Pinturas La 14 SAS', 'mode' => 'production', 'currency' => 'COP',
        'webhook_url' => "https://go.test/webhooks/pagos/wompi/{$account->publicId()}"])
        ->and($res->getContent())->not->toContain(PY_PRIVATE)->not->toContain(PY_EVENTS)
        ->and($this->gw[0])->toMatchArray(['url' => 'https://production.wompi.co/v1/merchants/info', 'public' => PY_PUBLIC, 'auth' => null])
        // 0.69.9: la llave privada se prueba con la búsqueda de transacciones (401 con una mala) y un enlace de prueba,
        // desactivado enseguida, dice de qué comercio es.
        ->and($this->gw[1]['url'])->toStartWith('https://production.wompi.co/v1/transactions?reference=igr-check-')
        ->and($this->gw[1]['auth'])->toBe('Bearer '.PY_PRIVATE)
        ->and($this->gw[2])->toMatchArray(['method' => 'POST', 'url' => 'https://production.wompi.co/v1/payment_links', 'auth' => 'Bearer '.PY_PRIVATE])
        ->and($this->gw[2]['body'])->not->toHaveKey('amount_in_cents')
        ->and($this->gw[3])->toMatchArray(['method' => 'PATCH', 'url' => 'https://production.wompi.co/v1/payment_links/WLnk3', 'body' => ['active' => false]])
        ->and($account->credential('events_secret'))->toBe(PY_EVENTS)
        ->and($account->external_id)->toBe('4321');
});

it('rechaza llaves de Wompi de otro ambiente, mal copiadas o que Wompi no acepta', function () {
    $post = fn (array $keys) => $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", $keys + [
        'provider' => 'wompi', 'public_key' => PY_PUBLIC, 'private_key' => PY_PRIVATE, 'events_secret' => PY_EVENTS,
    ]);

    expect($post(['private_key' => 'prv_test_ZyXwVu9876543210'])->assertStatus(422)->json('errors.public_key.0'))->toContain('mismo ambiente')
        ->and($post(['events_secret' => 'test_events_Secr3tEvents99'])->assertStatus(422)->json('errors.public_key.0'))->toContain('prod_events_')
        ->and($post(['public_key' => 'llave'])->assertStatus(422)->json('errors.public_key.0'))->toContain('pub_prod_');
    expect($this->gw)->toBe([]);

    expect($post(['public_key' => 'pub_prod_OtraLlave12345678'])->assertStatus(422)->json('errors.public_key.0'))->toContain('no reconoce');
    $this->wompiPrivateOk = false;
    expect($post([])->assertStatus(422)->json('errors.public_key.0'))->toContain('no aceptó las llaves')
        ->and(($this->in)(fn () => PaymentAccount::query()->count()))->toBe(0);
    $post(['events_secret' => null])->assertStatus(422)->assertJsonValidationErrors('events_secret');
});

it('elige con cuál cobrar, desconecta anulando los enlaces pendientes y solo quien administra conecta', function () {
    $mp = pyAccount($this);
    $wompi = pyAccount($this, 'wompi', false);
    $pending = ($this->in)(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'payment_account_id' => $wompi->id, 'provider' => 'wompi',
        'contact_id' => $this->contact->id, 'kind' => 'payment', 'concept' => 'Asesoría', 'amount' => '90000', 'currency' => 'COP', 'status' => 'pending',
        'url' => 'https://checkout.wompi.co/l/x', 'expires_at' => now()->addDay(), 'created_via' => 'inbox']));

    $res = $this->actingAs($this->owner)->patchJson("{$this->api}/payments/accounts/{$wompi->publicId()}", ['is_default' => true])->assertOk();
    expect(collect($res->json('data.accounts'))->firstWhere('provider', 'wompi')['is_default'])->toBeTrue()
        ->and(collect($res->json('data.accounts'))->firstWhere('provider', 'mercadopago')['is_default'])->toBeFalse()
        ->and($res->json('data.stats.pending'))->toBe(1);

    $res = $this->actingAs($this->owner)->deleteJson("{$this->api}/payments/accounts/{$wompi->publicId()}")->assertOk();
    expect($res->json('data.accounts'))->toHaveCount(1)
        ->and($res->json('data.accounts.0.is_default'))->toBeTrue()
        ->and(DB::table('payment_links')->where('id', $pending->id)->value('status'))->toBe('cancelled')
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'payments.account_disconnected')->count()))->toBe(1);

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->postJson("{$this->api}/payments/accounts", ['provider' => 'mercadopago', 'access_token' => PY_MP_TOKEN])->assertForbidden();
    $this->actingAs($agent)->deleteJson("{$this->api}/payments/accounts/{$mp->publicId()}")->assertForbidden();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/payments/accounts/pya_".str_repeat('0', 26))->assertNotFound();
});

it('«Cobrar» en el chat crea la preferencia de Mercado Pago y manda el enlace por WhatsApp', function () {
    $account = pyAccount($this);
    $lead = pyLead($this);
    $res = pyCharge($this)->assertCreated();
    $link = pyLink($this, (string) $res->json('link.id'));
    $preference = collect($this->gw)->firstWhere('url', 'https://api.mercadopago.com/checkout/preferences');

    expect($res->json('status'))->toBe('queued')
        ->and($res->json('link'))->toMatchArray(['kind' => 'deposit', 'concept' => 'Diseño del logo', 'amount' => '150000.00', 'currency' => 'COP',
            'provider' => 'mercadopago', 'provider_label' => 'Mercado Pago', 'status' => 'pending'])
        ->and($res->json('link.url'))->toStartWith('https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=')
        ->and($res->json('links'))->toHaveCount(1)
        ->and($preference['body'])->toMatchArray(['external_reference' => $link->publicId(),
            'notification_url' => "https://go.test/webhooks/pagos/mercadopago/{$account->publicId()}", 'expires' => true])
        ->and($preference['body']['items'][0])->toMatchArray(['title' => 'Diseño del logo', 'quantity' => 1, 'unit_price' => 150000, 'currency_id' => 'COP'])
        ->and($preference['idempotency'])->toBe($link->publicId())
        ->and($preference['auth'])->toBe('Bearer '.PY_MP_TOKEN)
        ->and($link->lead_id)->toBe($lead->id)
        ->and($link->conversation_id)->toBe($this->chat->id)
        ->and($link->created_via)->toBe('inbox')
        ->and($link->expires_at?->toIso8601String())->toBe(now()->addHours(48)->toIso8601String());

    $message = ($this->in)(fn () => Message::query()->where('conversation_id', $this->chat->id)->where('direction', 'out')->sole());
    expect($link->message_id)->toBe($message->id)
        ->and($message->payload['sell'])->toBe(['kind' => 'charge', 'link' => $link->id])
        ->and((string) $message->payload['text'])->toContain('Aquí puedes pagar el anticipo de Diseño del logo ($150.000)')
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'payments.link_created')->count()))->toBe(1);

    // La burbuja del chat dice en qué va el enlace (SellStatus).
    $show = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}")->assertOk();
    $bubble = collect($show->json('messages'))->firstWhere('direction', 'out');
    expect($bubble['sell'])->toMatchArray(['kind' => 'charge', 'status' => 'sent']);

    // El perfil del chat trae «Cobrar» listo y el enlace.
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/panel")->assertOk();
    expect($panel->json('charges'))->toMatchArray(['ready' => true, 'provider' => 'Mercado Pago', 'currency' => 'COP'])
        ->and($panel->json('charges.links.0.id'))->toBe($link->publicId());
});

it('el aviso de Mercado Pago se consulta con la llave del negocio, gana el lead con el anticipo y el saldo suma', function () {
    $account = pyAccount($this);
    $lead = pyLead($this);
    $deposit = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));
    pyMpPayment($this, '9001', $deposit);

    pyMpWebhook($this, $account, '9001')->assertOk();
    $deposit->refresh();
    $lead->refresh();
    $consulted = collect($this->gw)->firstWhere('url', 'https://api.mercadopago.com/v1/payments/9001');

    expect($consulted['auth'])->toBe('Bearer '.PY_MP_TOKEN)
        ->and($deposit->status)->toBe('paid')
        ->and((string) $deposit->paid_amount)->toBe('150000.00')
        ->and($deposit->payment_method)->toBe('pse')
        ->and($deposit->provider_payment_id)->toBe('9001')
        ->and($deposit->counts_in)->toBe('lead')
        ->and($lead->stage)->toBe('won')
        ->and((string) $lead->value_ws)->toBe('150000.00')
        ->and($account->fresh()?->last_event_at)->not->toBeNull();

    $event = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'payment_link')->sole());
    expect($event->data)->toMatchArray(['status' => 'paid', 'amount' => '150000.00', 'kind' => 'deposit', 'provider' => 'Mercado Pago', 'method' => 'PSE'])
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', $this->chat->id)->where('direction', 'out')->get()
            ->filter(fn (Message $m) => str_contains((string) ($m->payload['text'] ?? ''), 'Recibimos tu anticipo de $150.000'))->count()))->toBe(1)
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'payments.link_paid')->count()))->toBe(1);

    // Mercado Pago repite el aviso: no pasa nada dos veces.
    pyMpWebhook($this, $account, '9001')->assertOk();
    expect(($this->in)(fn () => ConversationEvent::query()->where('kind', 'payment_link')->count()))->toBe(1);

    // La historia del chat lo dice y la burbuja queda pagada.
    $show = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}")->assertOk();
    expect(collect($show->json('events'))->firstWhere('kind', 'payment_link')['data'])->toMatchArray(['status' => 'paid', 'amount' => '150000.00', 'method' => 'PSE', 'concept' => 'Diseño del logo'])
        ->and(collect($show->json('messages'))->first(fn ($m) => ($m['sell']['kind'] ?? null) === 'charge')['sell']['status'])->toBe('paid');

    // El saldo: el lead ya está ganado y el enlace nuevo suma en el mismo lead.
    $balance = pyLink($this, (string) pyCharge($this, ['kind' => 'payment', 'concept' => 'Saldo del logo', 'amount' => 350000])->assertCreated()->json('link.id'));
    expect($balance->lead_id)->toBe($lead->id);
    pyMpPayment($this, '9002', $balance, ['payment_type_id' => 'credit_card', 'payment_method_id' => 'visa']);
    pyMpWebhook($this, $account, '9002')->assertOk();
    $lead->refresh();
    expect($balance->fresh()?->counts_in)->toBe('lead')
        ->and($lead->stage)->toBe('won')
        ->and((string) $lead->value_ws)->toBe('500000.00');

    // Una venta desde conversaciones: el lead que se ganó al pagar un enlace del chat.
    $money = app(MoneyGenerated::class)->fromConversations($this->ws, CarbonImmutable::parse('2026-12-01', 'America/Bogota'), CarbonImmutable::parse('2027-01-01', 'America/Bogota'));
    expect($money['leads']['revenue'])->toBe('500000.00');
});

it('un cobro pagado después de ganar el lead a mano cuenta en ese lead y no aparte; otra venta sí va aparte (0.76.0)', function () {
    $account = pyAccount($this);
    $lead = pyLead($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$lead->publicId()}/stage", ['stage' => 'won', 'value' => 500000])->assertOk();

    // Una compra chica no es esa venta: va aparte y el lead no cambia.
    $other = pyLink($this, (string) pyCharge($this, ['kind' => 'payment', 'concept' => 'Tarjetas', 'amount' => 80000])->assertCreated()->json('link.id'));
    pyMpPayment($this, '9101', $other);
    pyMpWebhook($this, $account, '9101')->assertOk();
    expect($other->fresh()?->counts_in)->toBe('charge')->and($other->fresh()?->lead_id)->toBeNull();

    // El anticipo de esa venta: el valor sigue siendo el que puso el equipo.
    $deposit = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));
    expect($deposit->lead_id)->toBeNull();
    pyMpPayment($this, '9102', $deposit);
    pyMpWebhook($this, $account, '9102')->assertOk();
    expect($deposit->fresh()?->counts_in)->toBe('lead')
        ->and($deposit->fresh()?->lead_id)->toBe($lead->id)
        ->and($deposit->fresh()?->paid_at?->toIso8601String())->toBe('2026-12-10T15:30:00+00:00')
        ->and((string) $lead->fresh()?->value_ws)->toBe('500000.00');

    $money = app(MoneyGenerated::class)->fromConversations($this->ws, CarbonImmutable::parse('2026-12-01', 'America/Bogota'), CarbonImmutable::parse('2027-01-01', 'America/Bogota'));
    expect($money['store_total'])->toBe('580000.00');
});

it('un aviso que no cuadra no cuenta: otro enlace, otra moneda, sin aprobar, inexistente o de otra cuenta', function () {
    $account = pyAccount($this);
    $link = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));

    pyMpPayment($this, '1', $link, ['external_reference' => 'pyl_'.str_repeat('Z', 26)]);
    pyMpPayment($this, '2', $link, ['currency_id' => 'USD']);
    pyMpPayment($this, '3', $link, ['status' => 'in_process']);
    pyMpPayment($this, '4', $link, ['external_reference' => 'pedido-77']);
    foreach (['1', '2', '3', '4', '404'] as $id) {
        pyMpWebhook($this, $account, $id)->assertOk();
    }
    $this->postJson("/webhooks/pagos/mercadopago/{$account->publicId()}?type=merchant_order&id=5", [])->assertOk();
    expect($link->fresh()?->status)->toBe('pending');

    // Si Mercado Pago no responde al consultarlo, se le pide que reintente.
    $this->mpDown = true;
    pyMpWebhook($this, $account, '9001')->assertStatus(503);
    $this->mpDown = false;

    // Otra cuenta, otra pasarela o una cuenta que no existe.
    $this->postJson("/webhooks/pagos/wompi/{$account->publicId()}", ['event' => 'transaction.updated'])->assertNotFound();
    $this->postJson('/webhooks/pagos/mercadopago/pya_'.str_repeat('0', 26).'?data.id=1&type=payment', [])->assertNotFound();
    expect($link->fresh()?->status)->toBe('pending');

    // Una llave revocada marca la cuenta con el error y deja de reintentar.
    $this->mpRevoked = true;
    pyMpWebhook($this, $account, '9009')->assertOk();
    expect($account->fresh()?->status)->toBe('error')
        ->and($account->fresh()?->last_error)->toContain('Access Token');
});

it('el aviso de Wompi se revisa con el secreto de eventos y la transacción se consulta otra vez', function () {
    pyAccount($this, 'mercadopago');
    $wompi = pyAccount($this, 'wompi', false);
    $res = pyCharge($this, ['kind' => 'payment', 'concept' => 'Asesoría de color', 'amount' => 90000, 'account_id' => $wompi->publicId()])->assertCreated();
    $link = pyLink($this, (string) $res->json('link.id'));
    $created = collect($this->gw)->firstWhere('url', 'https://production.wompi.co/v1/payment_links');

    expect($created['auth'])->toBe('Bearer '.PY_PRIVATE)
        ->and($created['body'])->toMatchArray(['single_use' => true, 'currency' => 'COP', 'amount_in_cents' => 9000000, 'sku' => $link->publicId(), 'name' => 'Asesoría de color'])
        ->and($link->url)->toBe('https://checkout.wompi.co/l/'.$link->external_id)
        ->and($link->provider)->toBe('wompi')
        ->and($link->lead_id)->toBeNull();

    $this->wompiTx['tx-1'] = ['id' => 'tx-1', 'status' => 'APPROVED', 'amount_in_cents' => 9000000, 'currency' => 'COP', 'payment_method_type' => 'NEQUI',
        'finalized_at' => '2026-12-10T15:31:00.000Z', 'payment_link_id' => $link->external_id];
    $this->wompiTx['tx-2'] = ['id' => 'tx-2', 'status' => 'APPROVED', 'amount_in_cents' => 9000000, 'currency' => 'COP', 'payment_link_id' => 'otro-enlace'];
    $before = count($this->gw);

    // Firma con otro secreto u otro evento: no se consulta nada (0.67.0: la firma mala responde 401 y no anota el aviso).
    pyWompiEvent($this, $wompi, 'tx-1', (string) $link->external_id, 9000000, 'prod_events_OtroSecreto123')->assertUnauthorized();
    expect($wompi->fresh()?->last_event_at)->toBeNull();
    pyWompiEvent($this, $wompi, 'tx-1', (string) $link->external_id, 9000000, PY_EVENTS, 'nequi_token.updated')->assertOk();
    expect(count($this->gw))->toBe($before)->and($link->fresh()?->status)->toBe('pending');

    // Una transacción de otro enlace no cuenta.
    pyWompiEvent($this, $wompi, 'tx-2', 'otro-enlace', 9000000)->assertOk();
    expect($link->fresh()?->status)->toBe('pending');

    pyWompiEvent($this, $wompi, 'tx-1', (string) $link->external_id, 9000000)->assertOk();
    $link->refresh();
    expect(collect($this->gw)->last()['url'])->toBe('https://production.wompi.co/v1/transactions/tx-1')
        ->and($link->status)->toBe('paid')
        ->and($link->payment_method)->toBe('NEQUI')
        ->and($link->counts_in)->toBe('charge')
        ->and($wompi->fresh()?->last_event_at)->not->toBeNull();

    // Sin lead, el cobro es una venta desde la conversación (el equipo).
    $sales = app(MoneyGenerated::class)->listSales($this->ws, CarbonImmutable::parse('2026-12-01', 'America/Bogota'), CarbonImmutable::parse('2027-01-01', 'America/Bogota'), 'conversations');
    $sale = collect($sales['rows'])->firstWhere('kind', 'charge');
    expect($sale)->toMatchArray(['id' => $link->id, 'amount' => '90000.00', 'by' => 'team', 'module' => 'inbox', 'message' => $link->message_id]);

    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/panel")->assertOk();
    expect($panel->json('charges.links.0'))->toMatchArray(['status' => 'paid', 'paid_amount' => '90000.00', 'payment_method' => 'Nequi', 'url' => null]);
});

it('desde el lead se cobra sin chat (para copiar el enlace) o se manda por el chat', function () {
    pyAccount($this);
    $bea = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Bea', 'country' => 'CO',
        'email' => 'bea@ejemplo.com', 'email_bidx' => BlindIndex::email($this->ws->id, 'bea@ejemplo.com')]));
    $beaLead = pyLead($this, $bea);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$beaLead->publicId()}/payment-links", [
        'kind' => 'deposit', 'concept' => 'Anticipo de la boda', 'amount' => 500000, 'hours' => 168,
    ])->assertCreated();
    expect($res->json('link'))->toMatchArray(['kind' => 'deposit', 'status' => 'pending', 'amount' => '500000.00'])
        ->and($res->json('link.url'))->toStartWith('https://')
        ->and($res->json('links'))->toHaveCount(1)
        ->and($res->json('status'))->toBeNull()
        ->and(pyLink($this, (string) $res->json('link.id'))->lead_id)->toBe($beaLead->id)
        ->and(pyLink($this, (string) $res->json('link.id'))->created_via)->toBe('lead');

    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/leads/{$beaLead->publicId()}")->assertOk();
    expect($detail->json('charges'))->toMatchArray(['ready' => true, 'provider' => 'Mercado Pago'])
        ->and($detail->json('charges.links.0.concept'))->toBe('Anticipo de la boda');

    // Con chat: «Crear y mandar».
    $anaLead = pyLead($this);
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$anaLead->publicId()}/payment-links", [
        'concept' => 'Diseño del logo', 'amount' => 150000, 'send' => true, 'client_id' => (string) Str::uuid(),
    ])->assertCreated();
    expect($res->json('status'))->toBe('queued')
        ->and(pyLink($this, (string) $res->json('link.id'))->conversation_id)->toBe($this->chat->id);
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$anaLead->publicId()}/payment-links", ['concept' => 'X', 'amount' => 1, 'send' => true])
        ->assertStatus(422)->assertJsonValidationErrors('client_id');

    // Un agente solo cobra en sus leads.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->postJson("{$this->api}/leads/{$beaLead->publicId()}/payment-links", ['concept' => 'X', 'amount' => 1000])->assertNotFound();
});

it('sin pasarela «Cobrar» dice dónde conectarla; si la pasarela falla no queda nada; un enlace se anula', function () {
    $res = pyCharge($this)->assertStatus(422);
    expect($res->json('errors.account.0'))->toContain('Conexiones → Cobros');
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/panel")->assertOk();
    expect($panel->json('charges'))->toMatchArray(['ready' => false, 'links' => []]);

    $account = pyAccount($this);
    pyCharge($this, ['amount' => 0])->assertStatus(422)->assertJsonValidationErrors('amount');
    pyCharge($this, ['concept' => ''])->assertStatus(422)->assertJsonValidationErrors('concept');

    $this->mpPreference = [['message' => 'invalid token'], 401];
    $res = pyCharge($this)->assertStatus(422);
    expect($res->json('errors.amount.0'))->toContain('Mercado Pago no creó el enlace')
        ->and(($this->in)(fn () => PaymentLink::query()->count()))->toBe(0)
        ->and($account->fresh()?->status)->toBe('error');
    $res = pyCharge($this)->assertStatus(422);
    expect($res->json('errors.account.0'))->toContain('Conecta Mercado Pago o Wompi');

    ($this->in)(fn () => $account->refresh()->forceFill(['status' => 'active', 'last_error' => null])->save());
    $this->mpPreference = null;
    $link = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->postJson("{$this->api}/payments/links/{$link->publicId()}/cancel")->assertNotFound();
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/payments/links/{$link->publicId()}/cancel")->assertOk();
    expect($res->json('link.status'))->toBe('cancelled')
        ->and($res->json('link.url'))->toBeNull()
        ->and(collect($this->gw)->last())->toMatchArray(['method' => 'PUT', 'url' => 'https://api.mercadopago.com/checkout/preferences/'.$link->external_id])
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'payments.link_cancelled')->count()))->toBe(1);
    $this->actingAs($this->owner)->postJson("{$this->api}/payments/links/{$link->publicId()}/cancel")->assertStatus(422);

    // Un enlace anulado ya no se manda por el chat.
    expect(fn () => ($this->in)(fn () => app(SendInboxMessage::class)->handle($this->chat->fresh(), [
        'type' => 'charge', 'payment_link_id' => $link->publicId(), 'client_id' => (string) Str::uuid(),
    ], $this->owner->id)))->toThrow(InvalidArgumentException::class);

    // Si lo pagan igual (Mercado Pago no lo cerró a tiempo), el pago se registra.
    pyMpPayment($this, '7001', $link);
    pyMpWebhook($this, $account, '7001')->assertOk();
    expect($link->fresh()?->status)->toBe('paid');
});

it('busca en Mercado Pago el pago de un enlace sin aviso y vence los enlaces sin pagar', function () {
    $account = pyAccount($this);
    $paid = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));
    $old = pyLink($this, (string) pyCharge($this, ['concept' => 'Fotos', 'amount' => 80000, 'hours' => 1])->assertCreated()->json('link.id'));
    $wompi = pyAccount($this, 'wompi', false);
    $wl = pyLink($this, (string) pyCharge($this, ['concept' => 'Video', 'amount' => 70000, 'account_id' => $wompi->publicId()])->assertCreated()->json('link.id'));
    $this->mpSearch = [
        ['id' => 5, 'status' => 'rejected', 'transaction_amount' => 150000, 'currency_id' => 'COP', 'external_reference' => $paid->publicId()],
        ['id' => 6, 'status' => 'approved', 'transaction_amount' => 150000, 'currency_id' => 'COP', 'payment_type_id' => 'account_money',
            'date_approved' => '2026-12-10T10:40:00.000-05:00', 'external_reference' => $paid->publicId()],
    ];
    $this->travel(3)->hours();

    $this->artisan('igr:payments:check')->assertSuccessful();
    $search = collect($this->gw)->first(fn ($c) => str_starts_with($c['url'], 'https://api.mercadopago.com/v1/payments/search'));
    // 0.69.9: el de Wompi también se busca (sus transacciones aprobadas por fechas); sin pago, sigue pendiente.
    $wompiSearch = collect($this->gw)->first(fn ($c) => str_starts_with($c['url'], 'https://production.wompi.co/v1/transactions?'));
    expect($search['url'])->toContain('external_reference='.$paid->publicId())
        ->and($paid->fresh()?->status)->toBe('paid')
        ->and($paid->fresh()?->payment_method)->toBe('account_money')
        ->and($old->fresh()?->status)->toBe('expired')
        ->and($wl->fresh()?->status)->toBe('pending')
        ->and($wompiSearch['url'])->toContain('status=APPROVED')->toContain('from_date=')
        ->and($wompiSearch['auth'])->toBe('Bearer '.PY_PRIVATE);

    // La siguiente vuelta no vuelve a consultar lo que ya se revisó hace menos de una hora.
    $before = count($this->gw);
    $this->artisan('igr:payments:check')->assertSuccessful();
    expect(count($this->gw))->toBe($before);
});

it('exportar, borrar y unir personas llevan sus cobros; lo pagado sigue contando sin la persona', function () {
    $account = pyAccount($this);
    $paid = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));
    pyMpPayment($this, '8001', $paid);
    pyMpWebhook($this, $account, '8001')->assertOk();
    $pending = pyLink($this, (string) pyCharge($this, ['concept' => 'Fotos', 'amount' => 80000])->assertCreated()->json('link.id'));

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact->fresh()));
    expect($export['payment_links'])->toHaveCount(2)
        ->and($export['payment_links'][0])->toMatchArray(['provider' => 'mercadopago', 'concept' => 'Diseño del logo', 'status' => 'paid'])
        ->and($export['payment_links'][0])->not->toHaveKey('url');

    // Unir: los enlaces de Bea pasan a Ana.
    $bea = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Bea', 'country' => 'CO']));
    $beas = ($this->in)(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'payment_account_id' => $account->id, 'provider' => 'mercadopago',
        'contact_id' => $bea->id, 'kind' => 'payment', 'concept' => 'Retrato', 'amount' => '60000', 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'lead']));
    ($this->in)(fn () => app(MergeContacts::class)->handle($this->contact->fresh(), $bea, 'manual'));
    expect($beas->fresh()?->contact_id)->toBe($this->contact->id);

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->fresh()));
    $rows = DB::table('payment_links')->where('workspace_id', $this->ws->id)->get()->keyBy('id');
    expect($rows[$paid->id]->contact_id)->toBeNull()
        ->and($rows[$paid->id]->concept)->toBe('—')
        ->and($rows[$paid->id]->status)->toBe('paid')
        ->and($rows[$paid->id]->url)->toBeNull()
        ->and($rows[$pending->id]->status)->toBe('cancelled')
        ->and($rows[$beas->id]->status)->toBe('cancelled');

    // La venta queda (como un pedido de una persona borrada).
    $money = app(MoneyGenerated::class)->bySource($this->ws, CarbonImmutable::parse('2026-12-01', 'America/Bogota'), CarbonImmutable::parse('2027-01-01', 'America/Bogota'));
    expect($money['total'])->toBe('150000.00');
});

it('la historia del chat muestra lo que pasó con un pedido desde el chat (0.48.0)', function () {
    ($this->in)(fn () => ConversationEvent::record($this->ws->id, $this->chat->id, 'order_action', 'user', ['kind' => 'create', 'status' => 'done', 'number' => '1055']));

    $show = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}")->assertOk();
    expect(collect($show->json('events'))->firstWhere('kind', 'order_action')['data'])->toMatchArray(['status' => 'done', 'number' => '1055']);
});

it('un aviso falso de Mercado Pago no apaga la cuenta ni gasta la llave con el mismo ID; solo una llave revocada la marca (0.67.0, C5/B17)', function () {
    $account = pyAccount($this);

    // Un ID de pago de otro vendedor: Mercado Pago responde 403, pero la llave sirve (`/users/me`): la cuenta sigue.
    pyMpWebhook($this, $account, 'ajeno-1')->assertOk();
    expect($account->fresh()?->status)->toBe('active')->and($account->fresh()?->last_event_at)->toBeNull()
        ->and(collect($this->gw)->where('url', 'https://api.mercadopago.com/users/me'))->toHaveCount(1);
    // Otra vez en los 10 minutos siguientes: no se vuelve a revisar la llave.
    pyMpWebhook($this, $account, 'ajeno-2')->assertOk();
    expect(collect($this->gw)->where('url', 'https://api.mercadopago.com/users/me'))->toHaveCount(1);

    // Un ID que no existe se consulta una sola vez en 10 minutos.
    pyMpWebhook($this, $account, '777')->assertOk();
    pyMpWebhook($this, $account, '777')->assertOk();
    expect(collect($this->gw)->where('url', 'https://api.mercadopago.com/v1/payments/777'))->toHaveCount(1)
        ->and($account->fresh()?->last_event_at)->toBeNull();
});

it('con la clave secreta de webhooks, Mercado Pago solo acepta el aviso con x-signature buena (0.67.0, C5/B17)', function () {
    $secret = 'mp-webhook-secret-0123456789abcdef';
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", ['provider' => 'mercadopago', 'access_token' => PY_MP_TOKEN, 'webhook_secret' => $secret])->assertCreated();
    expect($res->json('data.accounts.0.signed_notices'))->toBeTrue()->and($res->getContent())->not->toContain($secret);
    $account = ($this->in)(fn () => PaymentAccount::query()->sole());
    $link = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));
    pyMpPayment($this, '9100', $link);
    $before = count($this->gw);
    $url = "/webhooks/pagos/mercadopago/{$account->publicId()}?data.id=9100&type=payment";
    $signed = fn (string $key, string $ts = '1765380600') => ['x-signature' => 'ts='.$ts.',v1='.hash_hmac('sha256', 'id:9100;request-id:req-1;ts:'.$ts.';', $key), 'x-request-id' => 'req-1'];

    $this->postJson($url, ['type' => 'payment', 'data' => ['id' => '9100']])->assertUnauthorized();
    $this->withHeaders($signed('otra-clave-0123456789'))->postJson($url, ['type' => 'payment', 'data' => ['id' => '9100']])->assertUnauthorized();
    expect(count($this->gw))->toBe($before)->and($link->fresh()?->status)->toBe('pending');

    $this->withHeaders($signed($secret))->postJson($url, ['type' => 'payment', 'data' => ['id' => '9100']])->assertOk();
    expect($link->fresh()?->status)->toBe('paid');

    // Sin la clave (la que tenía antes), cualquier aviso pasa a consultarse, como hasta ahora.
    $plain = $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", ['provider' => 'mercadopago', 'access_token' => PY_MP_TOKEN])->assertOk();
    expect($plain->json('data.accounts.0.signed_notices'))->toBeFalse();
});

it('los avisos de pago con firma mala cuentan por red y los buenos tienen tope por cuenta (0.67.0, C2/C5)', function () {
    config(['igr-hooks.bad_per_minute' => 3, 'igr-hooks.per_minute.payments' => 2]);
    $account = pyAccount($this);
    $wompi = pyAccount($this, 'wompi', false);
    for ($i = 0; $i < 3; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])->postJson('/webhooks/pagos/mercadopago/pya_'.str_repeat('0', 26).'?data.id=1&type=payment', [])->assertNotFound();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])->postJson("/webhooks/pagos/wompi/{$wompi->publicId()}", ['event' => 'transaction.updated'])->assertStatus(429)->assertHeader('Retry-After');

    pyMpWebhook($this, $account, '1')->assertOk();
    pyMpWebhook($this, $account, '2')->assertOk();
    pyMpWebhook($this, $account, '3')->assertStatus(429)->assertHeader('Retry-After');
    expect($account->fresh()?->status)->toBe('active');
});

it('un pago aprobado por menos que el enlace no lo marca pagado ni gana el lead; queda una vez en la auditoría (0.67.0, C7)', function () {
    $account = pyAccount($this);
    $lead = pyLead($this);
    $link = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));
    pyMpPayment($this, '9300', $link, ['transaction_amount' => 75000]);

    pyMpWebhook($this, $account, '9300')->assertOk();
    pyMpWebhook($this, $account, '9300')->assertOk();
    $this->artisan('igr:payments:check')->assertSuccessful();
    expect($link->fresh()?->status)->toBe('pending')->and($lead->fresh()?->stage)->not->toBe('won')
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'payments.amount_mismatch')->count())->toBe(1);

    // Con el redondeo de la pasarela (hasta 1 peso menos) sí cuenta.
    pyMpPayment($this, '9301', $link, ['transaction_amount' => 149999.5]);
    pyMpWebhook($this, $account, '9301')->assertOk();
    expect($link->fresh()?->status)->toBe('paid');
});

it('un pago por menos le avisa a quien creó el enlace y queda en el chat; al completarse o devolverse deja de estar por revisar (0.81.0)', function () {
    $account = pyAccount($this);
    $seller = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $link = pyLink($this, (string) pyCharge($this, user: $seller)->assertCreated()->json('link.id'));
    // Lo lleva otra persona: el aviso les llega a las dos.
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $this->owner->id])->save());
    pyMpPayment($this, '9310', $link, ['transaction_amount' => 100000]);
    pyMpWebhook($this, $account, '9310')->assertOk();
    pyMpWebhook($this, $account, '9310')->assertOk();

    $notices = ($this->in)(fn () => Notice::query()->where('kind', 'payment.short')->get());
    expect($notices->pluck('user_id')->sort()->values()->all())->toBe(collect([$seller->id, $this->owner->id])->sort()->values()->all())
        ->and($notices[0]->title)->toContain('pagó menos')->toContain('100.000')->toContain('150.000')
        ->and($notices[0]->body)->toContain('Faltan')->toContain('50.000')->toContain('Diseño del logo')
        ->and($notices[0]->url)->toContain('/bandeja/'.$this->chat->publicId());
    $events = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'payment_link')->get());
    expect($events)->toHaveCount(1)->and($events[0]->data)->toMatchArray(['status' => 'short', 'amount' => '100000.00', 'expected' => '150000.00', 'currency' => 'COP']);
    // La línea del chat dice cuánto era (0.85.0): sin esto se leía «$100.000 de $0».
    $line = collect($this->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}")->assertOk()->json('events'))->firstWhere('kind', 'payment_link');
    expect($line['data'])->toMatchArray(['status' => 'short', 'amount' => '100000.00', 'expected' => '150000.00']);
    expect($link->fresh())->status->toBe('pending')->review_reason->toBe('short')->received_amount->toBe('100000.00');

    // Se vence sin completarse: sigue por revisar y no se le dice que no pagó.
    $sent = [];
    Event::listen(function (EventIngested $e) use (&$sent) {
        $sent[] = $e->event;
    });
    $this->travel(3)->days();
    $this->mpSearch = [$this->mpPayments['9310']];
    $this->artisan('igr:payments:check')->assertSuccessful();
    expect($link->fresh())->status->toBe('expired')->review_reason->toBe('short')
        ->and($sent)->not->toContain('payment_link.expired');

    // El negocio lo devuelve en la pasarela: ya no hay nada que revisar.
    pyMpPayment($this, '9310', $link, ['transaction_amount' => 100000, 'status' => 'refunded']);
    $this->mpSearch = [$this->mpPayments['9310']];
    pyMpWebhook($this, $account, '9310')->assertOk();
    expect($link->fresh())->status->toBe('expired')->review_reason->toBeNull()->received_amount->toBeNull();

    // Otro cobro al que después le llega lo que faltaba: queda pagado con la suma y sin nada por revisar.
    pyInbound($this, 'wamid.PY2', 'Sigo interesado');
    $other = pyLink($this, (string) pyCharge($this, ['concept' => 'Tarjetas'])->assertCreated()->json('link.id'));
    pyMpPayment($this, '9311', $other, ['transaction_amount' => 100000]);
    $this->mpSearch = [$this->mpPayments['9311']];
    pyMpWebhook($this, $account, '9311')->assertOk();
    expect($other->fresh()?->review_reason)->toBe('short');
    pyMpPayment($this, '9312', $other, ['transaction_amount' => 50000]);
    $this->mpSearch = [$this->mpPayments['9311'], $this->mpPayments['9312']];
    pyMpWebhook($this, $account, '9312')->assertOk();
    expect($other->fresh())->status->toBe('paid')->paid_amount->toBe('150000.00')->review_reason->toBeNull()->received_amount->toBeNull();
});

it('con dos medios de pago no avisa «pagó menos»: espera a la otra parte (0.81.0)', function () {
    $account = pyAccount($this);
    $link = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));
    Queue::fake([TellShortPayment::class]);
    pyMpPayment($this, '9320', $link, ['transaction_amount' => 100000]);
    $this->mpSearch = [$this->mpPayments['9320']];
    pyMpWebhook($this, $account, '9320')->assertOk();
    pyMpPayment($this, '9321', $link, ['transaction_amount' => 50000]);
    $this->mpSearch = [$this->mpPayments['9320'], $this->mpPayments['9321']];
    pyMpWebhook($this, $account, '9321')->assertOk();

    $jobs = Queue::pushed(TellShortPayment::class);
    expect($jobs)->toHaveCount(1)->and($jobs[0]->delay)->not->toBeNull();
    ($this->in)(fn () => app()->call([$jobs[0], 'handle']));
    expect($link->fresh()?->status)->toBe('paid')
        ->and(($this->in)(fn () => Notice::query()->where('kind', 'payment.short')->count()))->toBe(0)
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'payment_link')->get()->pluck('data.status')->all()))->not->toContain('short');
});

it('solo ofrece las pasarelas que cobran en la moneda del negocio y dice cuándo no hay ninguna (0.81.0)', function (string $currency, array $providers) {
    $this->ws->forceFill(['currency' => $currency])->save();
    $this->actingAs($this->owner)->getJson("{$this->api}/payments/accounts")->assertOk()->assertJsonPath('data.providers', $providers);
    $error = (string) pyCharge($this)->assertStatus(422)->json('errors.account.0');
    expect($error)->toContain($providers === [] ? 'Todavía no hay una pasarela que cobre en '.$currency : 'Conecta Mercado Pago')
        ->and(str_contains($error, 'Wompi'))->toBe(in_array('wompi', $providers, true));
})->with([['COP', ['mercadopago', 'wompi']], ['MXN', ['mercadopago']], ['USD', []], ['VES', []]]);

/*
 * Revisión de las pasarelas con su documentación (0.69.9).
 */

it('Wompi: la llave privada se prueba con la búsqueda de transacciones y un aviso firmado que no se puede consultar se reintenta (503)', function () {
    // Una llave privada que Wompi no acepta: la búsqueda responde 401 (consultar una transacción por ID no pide llave).
    $this->wompiPrivateOk = false;
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", [
        'provider' => 'wompi', 'public_key' => PY_PUBLIC, 'private_key' => PY_PRIVATE, 'events_secret' => PY_EVENTS,
    ])->assertStatus(422);
    expect($res->json('errors.public_key.0'))->toContain('no aceptó las llaves')
        ->and(collect($this->gw)->last()['url'])->toStartWith('https://production.wompi.co/v1/transactions?reference=igr-check-')
        ->and(collect($this->gw)->filter(fn ($c) => str_contains($c['url'], '/transactions/igr-check')))->toHaveCount(0);
    $this->wompiPrivateOk = true;

    pyAccount($this, 'mercadopago');
    $wompi = pyAccount($this, 'wompi', false);
    $link = pyLink($this, (string) pyCharge($this, ['kind' => 'payment', 'concept' => 'Asesoría', 'amount' => 90000, 'account_id' => $wompi->publicId()])->assertCreated()->json('link.id'));

    // El evento es de Wompi (checksum bueno) pero la transacción todavía no se ve: 503 para que Wompi lo repita; la llave
    // se revisa y sirve, así que la cuenta sigue activa.
    pyWompiEvent($this, $wompi, 'tx-9', (string) $link->external_id, 9000000)->assertStatus(503);
    expect($link->fresh()?->status)->toBe('pending')
        ->and($wompi->fresh()?->status)->toBe('active')
        ->and(collect($this->gw)->last()['url'])->toStartWith('https://production.wompi.co/v1/transactions?reference=igr-check-');

    // Si el aviso no vuelve, la revisión de cada 10 minutos lo encuentra entre las aprobadas del enlace.
    $this->wompiTx = [
        'tx-7' => ['id' => 'tx-7', 'status' => 'APPROVED', 'amount_in_cents' => 9000000, 'currency' => 'COP', 'payment_link_id' => 'otro-enlace'],
        'tx-8' => ['id' => 'tx-8', 'status' => 'DECLINED', 'amount_in_cents' => 9000000, 'currency' => 'COP', 'payment_link_id' => $link->external_id],
        'tx-9' => ['id' => 'tx-9', 'status' => 'APPROVED', 'amount_in_cents' => 9000000, 'currency' => 'COP', 'payment_method_type' => 'PSE',
            'finalized_at' => '2026-12-10T15:31:00.000Z', 'payment_link_id' => $link->external_id],
    ];
    $this->artisan('igr:payments:check')->assertSuccessful();
    $search = collect($this->gw)->first(fn ($c) => str_starts_with($c['url'], 'https://production.wompi.co/v1/transactions?from_date='));
    parse_str((string) parse_url($search['url'], PHP_URL_QUERY), $query);
    expect($query)->toMatchArray(['from_date' => '2026-12-09', 'until_date' => '2026-12-11', 'status' => 'APPROVED', 'page' => '1', 'page_size' => '50'])
        ->and($search['auth'])->toBe('Bearer '.PY_PRIVATE)
        ->and($link->fresh()?->status)->toBe('paid')
        ->and($link->fresh()?->provider_payment_id)->toBe('tx-9');

    // Con la llave privada cambiada en Wompi: el aviso de otro pago responde 503 y la revisión de la llave marca la cuenta.
    $other = pyLink($this, (string) pyCharge($this, ['kind' => 'payment', 'concept' => 'Visita', 'amount' => 50000, 'account_id' => $wompi->publicId()])->assertCreated()->json('link.id'));
    $this->travel(11)->minutes();
    $this->wompiPrivateOk = false;
    pyWompiEvent($this, $wompi, 'tx-404', (string) $other->external_id, 5000000)->assertStatus(503);
    expect($wompi->fresh()?->status)->toBe('error')
        ->and($wompi->fresh()?->last_error)->toContain('no aceptó las llaves')
        ->and($other->fresh()?->status)->toBe('pending');
});

it('anular, desconectar la cuenta y borrar a la persona desactivan el enlace en la pasarela sin frenarse si no responde', function () {
    $mp = pyAccount($this);
    $wompi = pyAccount($this, 'wompi', false);
    $charge = fn (string $concept, ?PaymentAccount $account = null) => pyLink($this, (string) pyCharge($this, ['kind' => 'payment', 'concept' => $concept, 'amount' => 60000]
        + ($account !== null ? ['account_id' => $account->publicId()] : []))->assertCreated()->json('link.id'));

    // «Anular» en Wompi: PATCH con active = false (antes no se llamaba a Wompi y el enlace seguía pagable).
    $first = $charge('Retrato', $wompi);
    $this->actingAs($this->owner)->postJson("{$this->api}/payments/links/{$first->publicId()}/cancel")->assertOk();
    expect(collect($this->gw)->last())->toMatchArray(['method' => 'PATCH', 'url' => 'https://production.wompi.co/v1/payment_links/'.$first->external_id,
        'body' => ['active' => false], 'auth' => 'Bearer '.PY_PRIVATE]);

    // Desconectar Wompi desactiva sus enlaces pendientes allá antes de borrar la cuenta.
    $second = $charge('Fotos', $wompi);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/payments/accounts/{$wompi->publicId()}")->assertOk();
    expect(collect($this->gw)->where('method', 'PATCH')->pluck('url')->all())->toContain('https://production.wompi.co/v1/payment_links/'.$second->external_id)
        ->and($second->fresh()?->status)->toBe('cancelled');

    // Borrar a la persona con Mercado Pago caído: se intenta una vez (deja de intentar con esa cuenta) y se borra igual.
    $third = $charge('Video');
    $fourth = $charge('Álbum');
    $this->mpDown = true;
    $before = count($this->gw);
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->fresh()));
    $tries = collect(array_slice($this->gw, $before))->where('method', 'PUT');
    expect($tries)->toHaveCount(1)
        ->and($tries->first()['url'])->toBeIn(['https://api.mercadopago.com/checkout/preferences/'.$third->external_id, 'https://api.mercadopago.com/checkout/preferences/'.$fourth->external_id])
        ->and(DB::table('payment_links')->whereIn('id', [$third->id, $fourth->id])->pluck('status')->unique()->all())->toBe(['cancelled'])
        ->and(DB::table('payment_links')->where('id', $third->id)->value('contact_id'))->toBeNull();

    // Si igual lo pagan, el pago de una persona borrada se registra (antes: TypeError al buscar su lead).
    $this->mpDown = false;
    pyMpPayment($this, '7700', $third);
    pyMpWebhook($this, $mp, '7700')->assertOk();
    expect($third->fresh()?->status)->toBe('paid')
        ->and($third->fresh()?->counts_in)->toBe('charge')
        ->and($third->fresh()?->lead_id)->toBeNull();
});

it('con la clave secreta, la copia IPN de Mercado Pago responde 200 sin consultar ni contar como firma mala', function () {
    config(['igr-hooks.bad_per_minute' => 1]);
    $secret = 'mp-webhook-secret-0123456789abcdef';
    $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", ['provider' => 'mercadopago', 'access_token' => PY_MP_TOKEN, 'webhook_secret' => $secret])->assertCreated();
    $account = ($this->in)(fn () => PaymentAccount::query()->sole());
    $link = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));
    pyMpPayment($this, '9200', $link);
    $before = count($this->gw);

    foreach (['payment', 'payment', 'merchant_order'] as $topic) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->postJson("/webhooks/pagos/mercadopago/{$account->publicId()}?topic={$topic}&id=9200", ['resource' => '9200', 'topic' => $topic])->assertOk();
    }
    expect(count($this->gw))->toBe($before)->and($link->fresh()?->status)->toBe('pending');

    // El Webhook sin firma sigue rechazado; con la firma, se consulta y cuenta.
    $url = "/webhooks/pagos/mercadopago/{$account->publicId()}?data.id=9200&type=payment";
    $this->postJson($url, ['type' => 'payment', 'data' => ['id' => '9200']])->assertUnauthorized();
    $this->withHeaders(['x-signature' => 'ts=1765380600,v1='.hash_hmac('sha256', 'id:9200;request-id:req-2;ts:1765380600;', $secret), 'x-request-id' => 'req-2'])
        ->postJson($url, ['type' => 'payment', 'data' => ['id' => '9200']])->assertOk();
    expect($link->fresh()?->status)->toBe('paid');
});

it('un reembolso de Mercado Pago deshace el cobro: el lead baja de valor o vuelve a abrirse y deja de contar como venta', function () {
    $account = pyAccount($this);
    $lead = pyLead($this);
    $opened = $lead->stage;
    $deposit = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));
    pyMpPayment($this, '9001', $deposit);
    pyMpWebhook($this, $account, '9001')->assertOk();
    $balance = pyLink($this, (string) pyCharge($this, ['kind' => 'payment', 'concept' => 'Saldo del logo', 'amount' => 350000])->assertCreated()->json('link.id'));
    pyMpPayment($this, '9002', $balance);
    pyMpWebhook($this, $account, '9002')->assertOk();
    expect((string) $lead->fresh()?->value_ws)->toBe('500000.00');

    // Devuelven el saldo: el lead sigue ganado con lo que queda pagado.
    pyMpPayment($this, '9002', $balance, ['status' => 'refunded']);
    pyMpWebhook($this, $account, '9002')->assertOk();
    $lead->refresh();
    expect($balance->fresh()?->status)->toBe('refunded')
        ->and((string) $balance->fresh()?->paid_amount)->toBe('350000.00')
        ->and($lead->stage)->toBe('won')
        ->and((string) $lead->value_ws)->toBe('150000.00');

    // Contracargo del anticipo: el lead vuelve a la etapa abierta de antes y ya no es una venta.
    pyMpPayment($this, '9001', $deposit, ['status' => 'charged_back']);
    pyMpWebhook($this, $account, '9001')->assertOk();
    pyMpWebhook($this, $account, '9001')->assertOk();
    $lead->refresh();
    $money = app(MoneyGenerated::class)->fromConversations($this->ws, CarbonImmutable::parse('2026-12-01', 'America/Bogota'), CarbonImmutable::parse('2027-01-01', 'America/Bogota'));
    $audits = ($this->in)(fn () => AuditLog::query()->where('action', 'payments.link_refunded')->orderBy('id')->get());
    expect($deposit->fresh()?->status)->toBe('refunded')
        ->and($lead->stage)->toBe($opened)
        ->and($lead->won_at)->toBeNull()
        ->and($money['leads']['revenue'])->toBe('0.00')
        ->and($audits)->toHaveCount(2)
        ->and($audits[1]->changes)->toMatchArray(['reason' => 'charged_back', 'counts_in' => 'lead', 'lead_reopened' => true]);

    // La historia del chat lo dice (una vez por enlace) y el perfil lo muestra devuelto.
    $events = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'payment_link')->get());
    expect($events->filter(fn ($e) => ($e->data['status'] ?? null) === 'refunded'))->toHaveCount(2);
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/panel")->assertOk();
    expect(collect($panel->json('charges.links'))->pluck('status')->unique()->all())->toBe(['refunded']);

    // Un aviso viejo del pago aprobado no lo vuelve a marcar pagado.
    pyMpPayment($this, '9001', $deposit);
    pyMpWebhook($this, $account, '9001')->assertOk();
    expect($deposit->fresh()?->status)->toBe('refunded');
});

it('devolver un pago repetido no deshace el enlace; una transacción anulada de Wompi sí', function () {
    $account = pyAccount($this);
    $link = pyLink($this, (string) pyCharge($this, ['kind' => 'payment'])->assertCreated()->json('link.id'));
    pyMpPayment($this, '9500', $link);
    pyMpWebhook($this, $account, '9500')->assertOk();
    // La persona pagó dos veces; el negocio devuelve la segunda.
    pyMpPayment($this, '9501', $link, ['status' => 'refunded']);
    $this->mpSearch = [$this->mpPayments['9500'], $this->mpPayments['9501']];
    pyMpWebhook($this, $account, '9501')->assertOk();
    expect($link->fresh()?->status)->toBe('paid')
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'payments.link_refunded')->count()))->toBe(0);

    // Wompi: la transacción con tarjeta se anula (VOIDED) y el cobro sin lead deja de contar.
    $wompi = pyAccount($this, 'wompi', false);
    $wl = pyLink($this, (string) pyCharge($this, ['kind' => 'payment', 'concept' => 'Asesoría', 'amount' => 90000, 'account_id' => $wompi->publicId()])->assertCreated()->json('link.id'));
    $this->wompiTx['tx-1'] = ['id' => 'tx-1', 'status' => 'APPROVED', 'amount_in_cents' => 9000000, 'currency' => 'COP', 'payment_method_type' => 'CARD',
        'finalized_at' => '2026-12-10T15:31:00.000Z', 'payment_link_id' => $wl->external_id];
    pyWompiEvent($this, $wompi, 'tx-1', (string) $wl->external_id, 9000000)->assertOk();
    expect($wl->fresh()?->status)->toBe('paid')->and($wl->fresh()?->counts_in)->toBe('charge');

    $this->wompiTx['tx-1']['status'] = 'VOIDED';
    pyWompiEvent($this, $wompi, 'tx-1', (string) $wl->external_id, 9000000, PY_EVENTS, 'transaction.updated', 'VOIDED')->assertOk();
    $sales = app(MoneyGenerated::class)->listSales($this->ws, CarbonImmutable::parse('2026-12-01', 'America/Bogota'), CarbonImmutable::parse('2027-01-01', 'America/Bogota'), 'conversations');
    expect($wl->fresh()?->status)->toBe('refunded')
        ->and(collect($sales['rows'])->where('kind', 'charge')->pluck('id')->all())->toBe([$link->id])
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'payments.link_refunded')->sole()->changes))->toMatchArray(['provider' => 'wompi', 'reason' => 'voided']);
});

it('un pago con dos medios de Mercado Pago suma sus partes antes de decidir si el enlace está pagado', function () {
    $account = pyAccount($this);
    $lead = pyLead($this);
    $link = pyLink($this, (string) pyCharge($this)->assertCreated()->json('link.id'));
    pyMpPayment($this, '9601', $link, ['transaction_amount' => 100000, 'payment_type_id' => 'credit_card', 'payment_method_id' => 'visa']);
    pyMpPayment($this, '9602', $link, ['transaction_amount' => 50000, 'payment_type_id' => 'account_money']);

    // Llega la primera parte y la búsqueda todavía no trae la otra: no alcanza.
    $this->mpSearch = [$this->mpPayments['9601']];
    pyMpWebhook($this, $account, '9601')->assertOk();
    expect($link->fresh()?->status)->toBe('pending');

    // Con la segunda, las dos suman el enlace.
    $this->mpSearch = [$this->mpPayments['9602'], $this->mpPayments['9601']];
    pyMpWebhook($this, $account, '9602')->assertOk();
    $search = collect($this->gw)->last(fn ($c) => str_starts_with($c['url'], 'https://api.mercadopago.com/v1/payments/search'));
    expect($link->fresh()?->status)->toBe('paid')
        ->and((string) $link->fresh()?->paid_amount)->toBe('150000.00')
        ->and($search['url'])->toContain('external_reference='.$link->publicId())->toContain('limit=50')
        ->and($lead->fresh()?->stage)->toBe('won')
        ->and((string) $lead->fresh()?->value_ws)->toBe('150000.00');
});

it('Wompi: la llave privada de otro comercio se rechaza al conectar y al crear un enlace', function () {
    $this->wompiMerchant = 'pub_prod_OtroComercio999';
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/payments/accounts", [
        'provider' => 'wompi', 'public_key' => PY_PUBLIC, 'private_key' => PY_PRIVATE, 'events_secret' => PY_EVENTS,
    ])->assertStatus(422);
    expect($res->json('errors.private_key.0'))->toContain('otro comercio de Wompi')
        ->and(collect($this->gw)->last())->toMatchArray(['method' => 'PATCH', 'body' => ['active' => false]])
        ->and(($this->in)(fn () => PaymentAccount::query()->count()))->toBe(0);

    // Una cuenta que ya estaba conectada: el enlace de verdad se desactiva y la cuenta queda para revisar.
    pyAccount($this, 'mercadopago');
    $wompi = pyAccount($this, 'wompi', false);
    $res = pyCharge($this, ['kind' => 'payment', 'concept' => 'Asesoría', 'amount' => 90000, 'account_id' => $wompi->publicId()])->assertStatus(422);
    expect($res->json('errors.amount.0'))->toContain('otro comercio de Wompi')
        ->and(collect($this->gw)->last())->toMatchArray(['method' => 'PATCH', 'body' => ['active' => false]])
        ->and($wompi->fresh()?->status)->toBe('error')
        ->and(($this->in)(fn () => PaymentLink::query()->count()))->toBe(0);
});

it('Wompi: un 422 dice qué campo falló (error.messages), no solo el tipo de error', function () {
    pyAccount($this, 'mercadopago');
    $wompi = pyAccount($this, 'wompi', false);
    $this->wompiLinkError = [['error' => ['type' => 'INPUT_VALIDATION_ERROR', 'messages' => [
        'amount_in_cents' => ['Debe ser mayor a 0'], 'sku' => ['Es muy largo', 'Solo letras y números'],
    ]]], 422];

    $res = pyCharge($this, ['kind' => 'payment', 'concept' => 'Asesoría', 'amount' => 90000, 'account_id' => $wompi->publicId()])->assertStatus(422);
    expect($res->json('errors.amount.0'))->toContain('monto: Debe ser mayor a 0; referencia: Es muy largo, Solo letras y números')
        ->not->toContain('INPUT_VALIDATION_ERROR')
        ->and($wompi->fresh()?->status)->toBe('active');
});
