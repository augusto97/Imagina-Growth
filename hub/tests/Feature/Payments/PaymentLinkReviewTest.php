<?php

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Payments\Actions\SettlePaymentLink;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Jobs\CloseAccountLinks;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * La revisión de los enlaces de cobro (0.84.0): un pago cuyo aviso no llegó se encuentra aunque el enlace dure 30 días
 * (K3), una pasarela que no responde no frena a la otra (K37) y anular mientras entra el pago no pierde la venta (K4).
 * Las pasarelas son de mentiras.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->calls = [];
    $this->paidAt = [];   // enlace de Wompi → transacción aprobada
    $this->mpFound = [];  // referencia → pagos en Mercado Pago
    $this->down = [];     // pasarelas que no responden
    $this->onCancel = null;
    Http::fake(function (HttpRequest $r) {
        $host = (string) parse_url($r->url(), PHP_URL_HOST);
        if (! in_array($host, ['production.wompi.co', 'api.mercadopago.com'], true)) {
            return null;
        }
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $this->calls[] = [$host, $r->method(), $path, (string) ($r->header('Authorization')[0] ?? '')];
        if (isset($this->down[$host])) {
            return $this->down[$host] === 'red' ? Http::failedConnection() : Http::response(['message' => 'internal_error'], (int) $this->down[$host]);
        }
        if (in_array($r->method(), ['PATCH', 'PUT'], true)) {
            $this->onCancel?->__invoke();

            return Http::response(['data' => ['active' => false], 'id' => 'ok']);
        }

        return match (true) {
            $path === '/v1/transactions' => Http::response(['data' => ($query['status'] ?? '') === 'APPROVED' ? array_values($this->paidAt) : []]),
            $path === '/v1/payments/search' => Http::response(['results' => $this->mpFound[$query['external_reference'] ?? ''] ?? []]),
            default => Http::response([], 404),
        };
    });
    $account = fn (string $provider, array $config, array $more = []) => ($this->in)(fn () => PaymentAccount::query()->create($more + ['workspace_id' => $this->ws->id, 'provider' => $provider, 'name' => $provider,
        'mode' => 'production', 'currency' => 'COP', 'country' => 'CO', 'is_default' => $provider === 'wompi', 'status' => 'active', 'external_id' => $provider, 'config' => $config]));
    $this->wompi = $account('wompi', ['public_key' => 'pub_prod_AbCdEf1234567890', 'private_key' => 'prv_prod_ZyXwVu9876543210', 'events_secret' => 'prod_events_Secr3tEvents99']);
    $this->mp = $account('mercadopago', ['access_token' => 'APP_USR-1234567890123456-121010-abcdef0123456789abcdef0123456789-123456']);
    $this->link = fn (PaymentAccount $account, string $external, int $hours, array $more = []) => ($this->in)(fn () => PaymentLink::query()->create($more + ['workspace_id' => $this->ws->id, 'payment_account_id' => $account->id,
        'provider' => $account->provider, 'contact_id' => $this->contact->id, 'kind' => 'payment', 'concept' => 'Diseño del logo', 'amount' => '150000.00', 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'inbox',
        'created_by' => $this->owner->id, 'external_id' => $external, 'url' => "https://checkout.wompi.co/l/{$external}", 'expires_at' => now()->addHours($hours)]));
    $this->pays = function (PaymentLink $link): void {
        $this->paidAt[$link->external_id] = ['id' => 'tx-'.$link->external_id, 'status' => 'APPROVED', 'amount_in_cents' => 15000000, 'currency' => 'COP', 'payment_method_type' => 'NEQUI',
            'created_at' => now()->toIso8601ZuluString(), 'finalized_at' => now()->toIso8601ZuluString(), 'payment_link_id' => $link->external_id];
    };
    // Las vueltas de `igr:payments:check` durante ese tiempo (una cada diez minutos).
    $this->rounds = function (int $minutes): void {
        for ($i = 0; $i < intdiv($minutes, 10); $i++) {
            $this->travel(10)->minutes();
            $this->artisan('igr:payments:check')->assertSuccessful();
        }
    };
    $this->asked = fn (string $host) => count(array_filter($this->calls, fn (array $c) => $c[0] === $host));
});

it('encuentra el pago de un enlace de 30 días aunque lo paguen el día 10 y no llegue el aviso', function () {
    $link = ($this->link)($this->wompi, 'L30', 720);
    $this->travel(10)->days();
    ($this->pays)($link);
    ($this->rounds)(60);
    expect($link->fresh()->status)->toBe('paid')->and($link->fresh()->paid_amount)->toBe('150000.00');
});

it('después del séptimo día pregunta menos veces, y el último día lo busca antes de darlo por vencido', function () {
    $link = ($this->link)($this->wompi, 'L30', 720);
    $this->travel(8)->days();
    ($this->rounds)(24 * 60);
    expect(($this->asked)('production.wompi.co'))->toBeGreaterThan(3)->toBeLessThan(7);
    // Lo pagan cinco minutos antes de vencer: la revisión de después de vencer lo encuentra.
    $this->travelTo($link->expires_at->copy()->subMinutes(5));
    ($this->pays)($link);
    ($this->rounds)(70);
    expect($link->fresh()->status)->toBe('paid');
});

it('lo sigue buscando un día después de vencer: un pago que quedó en proceso y se aprobó luego', function () {
    $link = ($this->link)($this->wompi, 'L1', 24);
    ($this->rounds)(26 * 60);
    expect($link->fresh()->status)->toBe('expired');
    ($this->pays)($link);
    ($this->rounds)(12 * 60);
    expect($link->fresh()->status)->toBe('paid');
    // Pasado ese día ya no se pregunta más.
    $old = ($this->link)($this->wompi, 'L2', 1);
    $this->travel(4)->days();
    $this->artisan('igr:payments:check')->assertSuccessful();
    $before = ($this->asked)('production.wompi.co');
    ($this->rounds)(12 * 60);
    expect($old->fresh()->status)->toBe('expired')->and(($this->asked)('production.wompi.co'))->toBe($before);
});

it('una pasarela que no responde se pregunta una vez por vuelta y no frena a la otra', function (string $failure) {
    foreach (range(1, 12) as $i) {
        ($this->link)($this->mp, "M{$i}", 72);
    }
    $wompi = array_map(fn (int $i) => ($this->link)($this->wompi, "W{$i}", 72), range(1, 5));
    ($this->pays)($wompi[4]);
    $this->down = ['api.mercadopago.com' => $failure];
    $this->travel(15)->minutes();
    $this->artisan('igr:payments:check', ['--limit' => 5])->assertSuccessful();
    expect(($this->asked)('api.mercadopago.com'))->toBe(1)->and($wompi[4]->fresh()->status)->toBe('paid');
    // Al volver se revisan todos los que faltaban, sin esperar la hora que les tocaría.
    $this->down = [];
    ($this->rounds)(30);
    expect(($this->in)(fn () => PaymentLink::query()->where('provider', 'mercadopago')->whereNull('checked_at')->count()))->toBe(0);
})->with(['red', '503']);

it('una cuenta con las llaves malas no gasta una consulta por enlace', function () {
    foreach (range(1, 4) as $i) {
        ($this->link)($this->mp, "M{$i}", 72);
    }
    $this->down = ['api.mercadopago.com' => '401'];
    $this->travel(15)->minutes();
    $this->artisan('igr:payments:check')->assertSuccessful();
    expect(($this->asked)('api.mercadopago.com'))->toBe(1);
});

it('si el pago entra mientras se anula, el cobro queda pagado y suma', function () {
    $link = ($this->link)($this->wompi, 'L9', 48);
    // El aviso de la pasarela llega en otro proceso mientras el hub espera a que ella cierre el enlace.
    $this->onCancel = fn () => ($this->in)(fn () => app(SettlePaymentLink::class)->handle(PaymentLink::query()->findOrFail($link->id),
        new GatewayPayment('tx-9', 'approved', '150000.00', 'COP', 'NEQUI', now()->toImmutable())));
    $this->actingAs($this->owner)->postJson("{$this->api}/payments/links/{$link->publicId()}/cancel")->assertOk()->assertJsonPath('link.status', 'paid');
    $row = DB::table('payment_links')->where('id', $link->id)->first();
    expect($row->status)->toBe('paid')->and($row->paid_amount)->toBe('150000.00')->and($row->counts_in)->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'payments.link_cancelled')->count())->toBe(0);
    $this->onCancel = null;
    $this->actingAs($this->owner)->postJson("{$this->api}/payments/links/{$link->publicId()}/cancel")->assertUnprocessable();

    // Sin pago de por medio se anula como siempre.
    $other = ($this->link)($this->wompi, 'L10', 48);
    $this->actingAs($this->owner)->postJson("{$this->api}/payments/links/{$other->publicId()}/cancel")->assertOk()->assertJsonPath('link.status', 'cancelled');
    expect(DB::table('audit_logs')->where('action', 'payments.link_cancelled')->count())->toBe(1);
});

it('repetir «Cobrar» con el mismo identificador es el mismo cobro: un enlace y un mensaje', function () {
    $this->makes = 0;
    Http::swap(new Factory);
    Http::fake(function (HttpRequest $r) {
        if (str_starts_with($r->url(), 'https://graph.test/')) {
            return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
        }
        if ($r->method() === 'POST' && str_ends_with($r->url(), '/v1/payment_links')) {
            $this->makes++;

            return Http::response(['data' => ['id' => 'WL'.$this->makes, 'merchant_public_key' => 'pub_prod_AbCdEf1234567890']], 201);
        }

        return str_contains($r->url(), 'wompi.co') ? Http::response(['data' => []]) : null;
    });
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['id' => 'wamid.PLR1', 'type' => 'text', 'text' => ['body' => 'Hola, quiero pagar'], 'from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()]],
    ]]]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body);
    $chat = ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->latest('created_at')->firstOrFail());
    $charge = fn (string $url, array $more = []) => $this->actingAs($this->owner)->postJson("{$this->api}/{$url}/payment-links", $more + ['kind' => 'payment', 'concept' => 'Diseño del logo', 'amount' => 150000, 'hours' => 48]);
    $sent = fn () => ($this->in)(fn () => Message::query()->where('direction', 'out')->where('conversation_id', $chat->id)->count());

    $id = (string) Str::uuid();
    $first = $charge("inbox/conversations/{$chat->publicId()}", ['client_id' => $id])->assertCreated();
    $again = $charge("inbox/conversations/{$chat->publicId()}", ['client_id' => $id])->assertOk();
    expect($again->json('link.id'))->toBe($first->json('link.id'))->and($this->makes)->toBe(1)->and($sent())->toBe(1)
        ->and(($this->in)(fn () => PaymentLink::query()->count()))->toBe(1);
    // Otro identificador es otro cobro (el segundo de verdad).
    $charge("inbox/conversations/{$chat->publicId()}", ['client_id' => (string) Str::uuid()])->assertCreated();
    expect($this->makes)->toBe(2)->and($sent())->toBe(2);

    // Desde el lead, sin mandarlo, también.
    $lead = ($this->in)(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'contact_id' => $this->contact->id,
        'stage' => Pipelines::firstOpen(Pipelines::default($this->ws->id)), 'origin' => 'whatsapp', 'score' => 40, 'temperature' => 'warm', 'score_reasons' => [], 'source' => [], 'last_activity_at' => now(), 'owner_id' => $this->owner->id]));
    $id = (string) Str::uuid();
    $one = $charge("leads/{$lead->publicId()}", ['client_id' => $id, 'send' => false])->assertCreated()->json('link.id');
    expect($charge("leads/{$lead->publicId()}", ['client_id' => $id, 'send' => false])->assertSuccessful()->json('link.id'))->toBe($one)->and($this->makes)->toBe(3);

    // Si la pasarela no lo creó, repetirlo lo vuelve a intentar.
    $id = (string) Str::uuid();
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['error' => ['type' => 'X']], 500)]);
    $charge("leads/{$lead->publicId()}", ['client_id' => $id, 'send' => false])->assertUnprocessable();
    expect(($this->in)(fn () => PaymentLink::query()->where('client_id', $id)->count()))->toBe(0);
});

it('desconectar la pasarela cierra allá todos los enlaces pendientes, no solo los primeros 50', function () {
    foreach (range(1, 55) as $i) {
        ($this->link)($this->wompi, "C{$i}", 72, ['amount' => '50000.00']);
    }
    $kept = ($this->link)($this->mp, 'M1', 72);
    $closed = fn () => count(array_unique(array_column(array_filter($this->calls, fn (array $c) => $c[1] === 'PATCH'), 2)));
    $this->actingAs($this->owner)->deleteJson("{$this->api}/payments/accounts/{$this->wompi->publicId()}")->assertOk();
    expect($closed())->toBe(55)->and(($this->in)(fn () => PaymentLink::query()->where('provider', 'wompi')->where('status', 'cancelled')->count()))->toBe(55)
        ->and($kept->fresh()->status)->toBe('pending')->and(($this->in)(fn () => PaymentAccount::query()->count()))->toBe(1);
});

it('si la pasarela no responde al desconectarla, se intenta más tarde; si nunca responde, el equipo se entera', function () {
    foreach (range(1, 3) as $i) {
        ($this->link)($this->wompi, "D{$i}", 72);
    }
    Queue::fake([CloseAccountLinks::class]);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/payments/accounts/{$this->wompi->publicId()}")->assertOk();
    Queue::assertPushed(CloseAccountLinks::class, 1);
    $job = Queue::pushed(CloseAccountLinks::class)[0];
    // Viaja cifrado: lleva las llaves de una cuenta que ya no está.
    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class);
    $notices = fn () => ($this->in)(fn () => Notice::query()->where('kind', 'payment.links_open')->count());

    $this->down = ['production.wompi.co' => 'red'];
    $before = count($this->calls);
    $job->withFakeQueueInteractions();
    ($this->in)(fn () => app()->call([$job, 'handle']));
    $job->assertReleased();
    expect(count($this->calls) - $before)->toBe(1)->and($notices())->toBe(0);

    $job->job->attempts = $job->tries;
    ($this->in)(fn () => app()->call([$job, 'handle']));
    expect($notices())->toBe(1);
    // Uno que se alcanzó a pagar no se toca, y al volver se cierran los demás.
    DB::table('payment_links')->where('external_id', 'D2')->update(['status' => 'paid']);
    $this->down = [];
    $this->calls = [];
    ($this->in)(fn () => app()->call([$job, 'handle']));
    expect(array_column($this->calls, 2))->toBe(['/v1/payment_links/D1', '/v1/payment_links/D3']);
});
