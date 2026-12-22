<?php

use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\BillingUrls;
use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\IssueInvoice;
use App\Domain\Billing\Jobs\ProcessBillingEventJob;
use App\Domain\Billing\Mail\InvoiceMail;
use App\Domain\Billing\Mail\PaymentReceivedMail;
use App\Domain\Billing\Mail\PaymentReviewMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Payments\InvoicePayments;
use App\Domain\Billing\Payments\RoutePayment;
use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Billing\Subscriptions\SyncSubscription;
use App\Domain\Platform\Settings\PlatformSettings;
use App\Domain\Workspaces\Models\Account;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeBillingGateways;

/*
 * Pagar una factura de la plataforma en línea, los avisos de las pasarelas y su configuración (0.74.0, modulos.md M21).
 * Mercado Pago y PayPal son falsos (`FakeBillingGateways`).
 */

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    $this->travelTo('2027-03-10 15:00:00');
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->owner = $this->userWith2fa(['email' => 'duena@pinturas.co']);
    $this->ws = $this->workspaceFor($this->owner);
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'conversaciones', 'country' => 'CO', 'billing_status' => 'active']);
    $this->account = Account::query()->find($this->ws->account_id);
    $this->gw = FakeBillingGateways::install();
});

function payInvoice($test, string $currency = 'COP', float $total = 239000, bool $send = true): BillingInvoice
{
    $invoice = app(IssueInvoice::class)->handle($test->account, '2027-03', [['concept' => 'Plan Conversaciones', 'quantity' => 1, 'unit_price' => $total]], $currency, businesses: 1);
    if ($send) {
        app(InvoiceLifecycle::class)->send($invoice);
    }

    return $invoice->refresh();
}

function payPath(BillingInvoice $invoice, string $extra = ''): string
{
    return (string) parse_url(BillingUrls::invoice($invoice), PHP_URL_PATH).$extra;
}

it('muestra la página de pago con lo que cobra en su moneda, solo a quien tiene el enlace', function () {
    $cop = payInvoice($this);
    $this->get(payPath($cop))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee('COP 239.000')->assertSee('Pagar con Mercado Pago')->assertDontSee('Pagar con PayPal');
    $usd = payInvoice($this, 'USD', 59);
    $this->get(payPath($usd))->assertOk()->assertSee('Pagar con PayPal')->assertDontSee('Pagar con Mercado Pago');

    $this->get('/pagar/'.$cop->publicId().'/'.str_repeat('0', 32))->assertNotFound();
    $this->get(payPath(payInvoice($this, send: false)))->assertNotFound();
    // El correo y el panel llevan a la misma página.
    Mail::assertSent(InvoiceMail::class, fn ($m) => str_contains($m->render(), payPath($cop)));
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/billing")->assertOk()->assertJsonFragment(['payment_url' => BillingUrls::invoice($cop)]);

    // Sin pasarelas, queda el enlace propio de siempre.
    config(['igr-plans.gateways.mercadopago.access_token' => null, 'igr-plans.invoices.manual_payment_url' => 'https://pagos.imagina.cloud/?ref={number}']);
    app()->forgetScopedInstances();
    $manual = payInvoice($this);
    expect($manual->toPublicArray()['payment_url'])->toBe('https://pagos.imagina.cloud/?ref='.$manual->number);
    $this->get(payPath($manual))->assertOk()->assertSee('https://pagos.imagina.cloud/?ref='.$manual->number, false);
});

it('paga con Mercado Pago: en proceso primero, y pagada una sola vez aunque el aviso se repita', function () {
    $invoice = payInvoice($this);
    $this->post(payPath($invoice, '/mercadopago'))->assertRedirect('https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=1');
    $body = $this->gw->sent('POST', '/checkout/preferences')[0]['body'];
    expect($body['external_reference'])->toBe($invoice->publicId())->and($body['items'][0]['unit_price'])->toBe(239000)
        ->and($body['notification_url'])->toEndWith('/webhooks/cobros/mercadopago?source_news=webhooks')->and($body['back_urls']['success'])->toContain('?volver=mercadopago');

    // PSE: vuelve con el pago en proceso.
    $id = $this->gw->mpPay($invoice->publicId(), 239000, 'pending');
    $this->get(payPath($invoice).'?volver=mercadopago')->assertOk()->assertSee('Tu pago está en proceso');
    expect($invoice->refresh()->status)->toBe('sent');

    $this->gw->mpPay($invoice->publicId(), 239000, 'approved', $id);
    foreach (range(1, 2) as $_) {
        $this->postJson('/webhooks/cobros/mercadopago?data.id='.$id.'&type=payment', ['type' => 'payment', 'data' => ['id' => $id]], $this->gw->mpHeaders($id))->assertOk();
    }
    expect($invoice->refresh()->status)->toBe('paid')->and(BillingPayment::query()->where('kind', 'payment')->sole()->method)->toBe('pse');
    Mail::assertSent(PaymentReceivedMail::class, fn ($m) => $m->hasTo('duena@pinturas.co') && $m->provider === 'Mercado Pago');
    expect(Mail::sent(PaymentReceivedMail::class)->count())->toBe(1);
    $this->get(payPath($invoice))->assertOk()->assertSee('Esta factura está pagada');
    $this->post(payPath($invoice, '/mercadopago'))->assertStatus(422);

    // Otro pago de la misma factura queda por revisar; al devolverlo, la factura sigue pagada.
    $this->userWith2fa(['is_platform_admin' => true]);
    $twice = $this->gw->mpPay($invoice->publicId(), 239000, 'approved', '88002');
    (new ProcessBillingEventJob('mercadopago', 'payment', $twice))->handle(...payDeps());
    expect(BillingPayment::query()->where('external_id', '88002')->value('review'))->toBe('duplicate');
    Mail::assertSent(PaymentReviewMail::class);
    $this->gw->mpPay($invoice->publicId(), 239000, 'refunded', '88002');
    (new ProcessBillingEventJob('mercadopago', 'payment', $twice))->handle(...payDeps());
    expect($invoice->refresh()->status)->toBe('paid')->and(BillingPayment::query()->where('external_id', '88002')->value('reviewed_at'))->not->toBeNull();
    // Y si se devuelve el primero, la factura queda devuelta.
    $this->gw->mpPay($invoice->publicId(), 239000, 'refunded', $id);
    (new ProcessBillingEventJob('mercadopago', 'payment', $id))->handle(...payDeps());
    expect($invoice->refresh()->status)->toBe('refunded');
});

/** @return list<object> */
function payDeps(): array
{
    app()->forgetScopedInstances();

    return [app(BillingGateways::class), app(SyncSubscription::class), app(InvoicePayments::class), app(RoutePayment::class)];
}

it('no marca pagada una factura con otro valor u otra moneda', function () {
    $invoice = payInvoice($this);
    $this->post(payPath($invoice, '/mercadopago'))->assertRedirect();
    $this->gw->mpPay($invoice->publicId(), 1000);
    $this->get(payPath($invoice).'?volver=mercadopago')->assertOk();
    expect($invoice->refresh()->status)->toBe('sent')->and(BillingPayment::query()->where('kind', 'payment')->value('review'))->toBe('mismatch');
});

it('paga con PayPal: el hub cobra la orden que la persona aprobó', function () {
    $invoice = payInvoice($this, 'USD', 59);
    $this->post(payPath($invoice, '/paypal'))->assertRedirect();
    $order = BillingPayment::query()->sole()->external_id;
    // Volvió sin aprobar: no se cobra nada.
    $this->get(payPath($invoice).'?volver=paypal&cancelado=1')->assertOk()->assertSee('No se hizo ningún cobro');
    expect($this->gw->sent('POST', '/capture'))->toBe([]);
    $this->travel(10)->seconds();
    $this->gw->orders[$order]['status'] = 'APPROVED';
    $this->get(payPath($invoice).'?volver=paypal')->assertOk()->assertSee('Esta factura está pagada');
    expect($invoice->refresh()->status)->toBe('paid')->and(BillingPayment::query()->sole()->status)->toBe('approved')
        ->and($this->gw->sent('POST', '/capture'))->toHaveCount(1);
});

it('la revisión de cada hora confirma el pago aunque el aviso no llegue', function () {
    $invoice = payInvoice($this);
    $this->post(payPath($invoice, '/mercadopago'))->assertRedirect();
    $this->gw->mpPay($invoice->publicId(), 239000);
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    expect($invoice->refresh()->status)->toBe('paid');

    $left = payInvoice($this, 'USD', 10);
    $this->post(payPath($left, '/paypal'))->assertRedirect();
    $this->travel(5)->days(); // El enlace sirve tres días.
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    expect(BillingPayment::query()->where('invoice_id', $left->id)->value('status'))->toBe('abandoned');
});

it('solo atiende los avisos firmados y no trae nada por el aviso mismo', function () {
    Queue::fake();
    $this->postJson('/webhooks/cobros/mercadopago', ['type' => 'payment', 'data' => ['id' => '1']])->assertUnauthorized();
    $this->postJson('/webhooks/cobros/mercadopago?data.id=1&type=payment', ['type' => 'payment', 'data' => ['id' => '1']], $this->gw->mpHeaders('1', 'otra-clave'))->assertUnauthorized();
    $this->gw->verification = 'FAILURE';
    $event = ['event_type' => 'BILLING.SUBSCRIPTION.CANCELLED', 'resource' => ['id' => 'I-ABC123']];
    $this->postJson('/webhooks/cobros/paypal', $event, $this->gw->ppHeaders())->assertUnauthorized();
    Queue::assertNothingPushed();

    $this->gw->verification = 'SUCCESS';
    $this->postJson('/webhooks/cobros/paypal', $event, $this->gw->ppHeaders())->assertOk();
    $verify = collect($this->gw->sent('POST', 'verify-webhook-signature'))->last()['body'];
    expect($verify['webhook_id'])->toBe('8PT597110X687430L')->and($verify['webhook_event'])->toBe($event);
    $sale = ['event_type' => 'PAYMENT.SALE.COMPLETED', 'resource' => ['id' => '80X', 'billing_agreement_id' => 'I-ABC123']];
    $this->postJson('/webhooks/cobros/paypal', $sale, $this->gw->ppHeaders())->assertOk();
    $this->postJson('/webhooks/cobros/mercadopago?data.id=77&type=subscription_authorized_payment', ['type' => 'subscription_authorized_payment', 'data' => ['id' => '77']], $this->gw->mpHeaders('77'))->assertOk();
    $jobs = Queue::pushed(ProcessBillingEventJob::class)->map(fn ($j) => [$j->provider, $j->kind, $j->externalId])->all();
    expect($jobs)->toBe([['paypal', 'subscription', 'I-ABC123'], ['paypal', 'subscription', 'I-ABC123'], ['mercadopago', 'charge', '77']]);

    // Si PayPal no responde para revisar la firma, que lo repita.
    $this->gw->down = true;
    $this->postJson('/webhooks/cobros/paypal', $event, $this->gw->ppHeaders())->assertStatus(503);
    config(['igr-plans.gateways.paypal.client_id' => null]);
    app()->forgetScopedInstances();
    $this->postJson('/webhooks/cobros/paypal', $event, $this->gw->ppHeaders())->assertNotFound();
});

it('el aviso de un cobro pone al día su suscripción y el de otra venta se ignora', function () {
    $api = "/api/w/{$this->ws->publicId()}/billing/subscription";
    $this->actingAs($this->owner)->postJson($api, ['plan_id' => 'crecimiento', 'cycle' => 'monthly', 'provider' => 'mercadopago', 'amount' => 499000, 'payer_email' => 'paga@correo.co'])->assertCreated();
    $sub = BillingSubscription::query()->sole();
    $this->gw->mpAuthorize($sub->external_id);
    $charge = $this->gw->mpCharge($sub->external_id);
    $this->postJson('/webhooks/cobros/mercadopago?data.id='.$charge.'&type=subscription_authorized_payment', ['type' => 'subscription_authorized_payment', 'data' => ['id' => $charge]], $this->gw->mpHeaders($charge))->assertOk();
    expect($sub->refresh()->status)->toBe('active')->and($this->account->refresh()->plan_id)->toBe('crecimiento')
        ->and(BillingInvoice::query()->sole()->status)->toBe('paid');

    // La misma cuenta de Mercado Pago vende otras cosas.
    $this->gw->mpPay('pedido-de-otra-tienda', 50000, id: '99001');
    $this->postJson('/webhooks/cobros/mercadopago?data.id=99001&type=payment', ['type' => 'payment', 'data' => ['id' => '99001']], $this->gw->mpHeaders('99001'))->assertOk();
    expect(BillingPayment::query()->count())->toBe(1);
});

it('la plataforma guarda las llaves, las prueba y activa los avisos de PayPal', function () {
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    config(['igr-plans.gateways.mercadopago.access_token' => null, 'igr-plans.gateways.paypal.webhook_id' => null]);
    app()->forgetScopedInstances();
    $this->actingAs($admin)->postJson('/api/platform/settings/payments/test', ['provider' => 'mercadopago'])->assertUnprocessable()->assertJsonPath('reason', 'not_configured');

    $res = $this->actingAs($admin)->putJson('/api/platform/settings/payments', ['values' => [
        'mercadopago_access_token' => FakeBillingGateways::MP_TOKEN, 'paypal_mode' => 'live', 'paypal_client_id' => FakeBillingGateways::PP_CLIENT, 'paypal_client_secret' => FakeBillingGateways::PP_SECRET,
    ]])->assertOk();
    // Los secretos no vuelven.
    expect($res->getContent())->not->toContain(FakeBillingGateways::MP_TOKEN)->not->toContain(FakeBillingGateways::PP_SECRET);
    app()->forgetScopedInstances();
    $this->actingAs($admin)->postJson('/api/platform/settings/payments/test', ['provider' => 'mercadopago'])->assertOk()->assertJson(['ok' => true, 'name' => 'IMAGINAGROWTH', 'currency' => 'COP', 'test' => false]);
    $this->actingAs($admin)->postJson('/api/platform/settings/payments/paypal-webhook')->assertOk();
    expect(app(PlatformSettings::class)->values()['payments.paypal_webhook_id'])->toBe('5GP028458E2496506')
        ->and($this->gw->webhooks[0]['url'])->toEndWith('/webhooks/cobros/paypal')->and(count($this->gw->webhooks[0]['event_types']))->toBeGreaterThan(10);
    // Otra vez usa el mismo, y al cambiar de aplicación el id deja de servir.
    $this->actingAs($admin)->postJson('/api/platform/settings/payments/paypal-webhook')->assertOk();
    expect($this->gw->webhooks)->toHaveCount(1);
    $this->actingAs($admin)->putJson('/api/platform/settings/payments', ['values' => ['paypal_client_id' => 'OtraAplicacionDePayPal_00001']])->assertOk();
    expect(app(PlatformSettings::class)->values()['payments.paypal_webhook_id'] ?? null)->toBeNull();
    $this->actingAs($this->owner)->postJson('/api/platform/settings/payments/test', ['provider' => 'paypal'])->assertForbidden();
});

it('la plataforma ve los cobros automáticos, los pagos por revisar y puede cancelar uno', function () {
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $sub = BillingSubscription::query()->create(['account_id' => $this->account->id, 'workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'external_id' => '2c93x', 'status' => 'active',
        'plan_id' => 'conversaciones', 'cycle' => 'monthly', 'months' => 1, 'currency' => 'COP', 'amount' => '239000', 'businesses' => 1, 'extras' => 0, 'lines' => [['concept' => 'Plan Conversaciones', 'quantity' => 1, 'unit_price' => '239000.00']],
        'activated_at' => now()->subDays(5), 'last_charge_at' => now()->subDays(5), 'next_charge_at' => now()->addDays(25), 'last_synced_at' => now()->subDays(4)]);
    $this->gw->preapprovals['2c93x'] = ['id' => '2c93x', 'status' => 'authorized', 'auto_recurring' => ['transaction_amount' => 239000, 'currency_id' => 'COP']];
    $payment = BillingPayment::query()->create(['account_id' => $this->account->id, 'provider' => 'mercadopago', 'kind' => 'payment', 'external_id' => '1', 'status' => 'approved', 'amount' => '239000', 'currency' => 'COP', 'review' => 'duplicate']);

    $this->actingAs($this->owner)->getJson('/api/platform/subscriptions')->assertForbidden();
    $this->actingAs($admin)->getJson('/api/platform/subscriptions')->assertOk()->assertJsonPath('subscriptions.0.account', $this->account->name)
        ->assertJsonPath('subscriptions.0.plan', 'Conversaciones')->assertJsonPath('review.0.review', 'duplicate')->assertJsonPath('gateways.0.label', 'Mercado Pago');
    $overview = collect($this->actingAs($admin)->getJson('/api/platform/overview')->assertOk()->json('accounts'))->firstWhere('id', $this->account->publicId());
    expect($overview['subscription']['amount'])->toBe('239000.00');
    $keys = fn () => collect(app(InstallationDoctor::class)->run()['checks'] ?? app(InstallationDoctor::class)->run())->map(fn ($c) => is_array($c) ? $c['key'] : $c->key);
    expect($keys())->toContain('payments.stale')->toContain('payments.review')->toContain('payments.mercadopago');

    $this->actingAs($admin)->postJson('/api/platform/payments/'.$payment->publicId().'/reviewed')->assertOk();
    $this->actingAs($admin)->postJson('/api/platform/subscriptions/'.$sub->publicId().'/sync')->assertOk()->assertJsonPath('status', 'active');
    $this->actingAs($admin)->postJson('/api/platform/subscriptions/'.$sub->publicId().'/cancel')->assertOk()->assertJsonPath('status', 'cancelled');
    expect($this->gw->preapprovals['2c93x']['status'])->toBe('cancelled')->and($this->account->refresh()->plan_id)->toBe('conversaciones');
});

it('si algo falla a mitad de aplicar un pago no queda anotado, y la próxima revisión marca la factura', function () {
    $invoice = payInvoice($this);
    $this->post(payPath($invoice, '/mercadopago'))->assertRedirect();
    $this->gw->mpPay($invoice->publicId(), 239000);
    $broken = true;
    BillingInvoice::updating(function (BillingInvoice $row) use (&$broken): void {
        if ($broken && $row->status === 'paid') {
            throw new RuntimeException('se cayó la base');
        }
    });
    expect(fn () => app(InvoicePayments::class)->refresh($invoice))->toThrow(RuntimeException::class);
    expect($invoice->refresh()->status)->toBe('sent')->and(BillingPayment::query()->where('kind', 'payment')->count())->toBe(0);

    $broken = false;
    app(InvoicePayments::class)->refresh($invoice);
    expect($invoice->refresh()->status)->toBe('paid');
    Mail::assertSent(PaymentReceivedMail::class, 1);
});
