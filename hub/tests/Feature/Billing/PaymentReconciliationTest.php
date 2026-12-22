<?php

use App\Domain\Billing\Gateways\BillingUrls;
use App\Domain\Billing\Gateways\RejectedKeys;
use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\IssueInvoice;
use App\Domain\Billing\Mail\CollectionsAlertMail;
use App\Domain\Billing\Mail\PaymentReceivedMail;
use App\Domain\Billing\Mail\PaymentReviewMail;
use App\Domain\Billing\Mail\SubscriptionMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Payments\RejectionText;
use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Billing\Subscriptions\SyncSubscription;
use App\Domain\Workspaces\Models\Account;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeBillingGateways;

/*
 * Lo que se corrigió al revisar los cobros con Mercado Pago (0.74.1, modulos.md M21): cobros que no llegaban a la factura,
 * devoluciones que no se veían, pagos aprobados que cambiaban sin razón y avisos que faltaban.
 */

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    config(['igr-plans.default_plan' => 'diagnostico']);
    $this->travelTo('2027-03-10 15:00:00');
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->userWith2fa(['is_platform_admin' => true, 'email' => 'admin@plataforma.co']);
    $this->owner = $this->userWith2fa(['email' => 'duena@pinturas.co']);
    $this->ws = $this->workspaceFor($this->owner);
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => null, 'country' => 'CO', 'billing_status' => 'active']);
    $this->account = Account::query()->find($this->ws->account_id);
    $this->gw = FakeBillingGateways::install();
});

function recSub($test, string $provider = 'mercadopago'): BillingSubscription
{
    app()->forgetScopedInstances();
    $id = $test->actingAs($test->owner)->postJson("/api/w/{$test->ws->publicId()}/billing/subscription", [
        'plan_id' => 'conversaciones', 'cycle' => 'monthly', 'provider' => $provider, 'amount' => $provider === 'paypal' ? 59 : 239000, 'payer_email' => 'paga@correo.co',
    ])->assertCreated()->json('id');
    $sub = BillingSubscription::findByPublicId($id);
    $provider === 'paypal' ? $test->gw->ppApprove($sub->external_id) : $test->gw->mpAuthorize($sub->external_id);

    return recSync($sub);
}

function recSync(BillingSubscription $sub): BillingSubscription
{
    app()->forgetScopedInstances();

    return app(SyncSubscription::class)->handle($sub);
}

function recInvoice($test, string $currency = 'COP', float $total = 239000): BillingInvoice
{
    $invoice = app(IssueInvoice::class)->handle($test->account, '2027-03', [['concept' => 'Plan Conversaciones', 'quantity' => 1, 'unit_price' => $total]], $currency, businesses: 1);
    app(InvoiceLifecycle::class)->send($invoice);

    return $invoice->refresh();
}

function recPath(BillingInvoice $invoice, string $extra = ''): string
{
    return (string) parse_url(BillingUrls::invoice($invoice), PHP_URL_PATH).$extra;
}

/** El aviso firmado, como lo manda Mercado Pago. */
function recNotice($test, string $type, string $id): void
{
    app()->forgetScopedInstances();
    $test->postJson('/webhooks/cobros/mercadopago?data.id='.$id.'&type='.$type, ['type' => $type, 'data' => ['id' => $id]], $test->gw->mpHeaders($id))->assertOk();
}

/** La revisión de cada hora. */
function recReview($test): void
{
    app()->forgetScopedInstances();
    $test->artisan('igr:billing:subscriptions')->assertSuccessful();
}

it('anota los cobros aunque Mercado Pago rechace la búsqueda por páginas', function () {
    $sub = recSub($this);
    $this->gw->installmentsFail = 'paged';
    $charge = $this->gw->mpCharge($sub->external_id);
    recSync($sub);
    expect(BillingInvoice::query()->sole()->status)->toBe('paid')->and(BillingPayment::query()->sole()->external_id)->toBe($charge);
});

it('si no entrega las cuotas usa los pagos, y no cuenta dos veces el mismo cobro cuando las cuotas vuelven', function () {
    $sub = recSub($this);
    $this->gw->installmentsFail = 'always';
    $charge = $this->gw->mpCharge($sub->external_id);
    $payment = $this->gw->mpPaymentOf($charge);
    recSync($sub);
    expect(BillingInvoice::query()->sole()->status)->toBe('paid')->and(BillingPayment::query()->sole()->external_id)->toBe($payment);

    // La cuota aparece: es el mismo dinero, y queda con su id.
    $this->gw->installmentsFail = null;
    recSync($sub);
    expect(BillingPayment::query()->sole()->external_id)->toBe($charge)->and(BillingInvoice::query()->sole()->charge_id)->toBe($charge);
    // Y si la búsqueda vuelve a fallar tampoco se repite.
    $this->gw->installmentsFail = 'always';
    recSync($sub);
    expect(BillingPayment::query()->count())->toBe(1)->and(BillingInvoice::query()->count())->toBe(1);
    Mail::assertSent(PaymentReceivedMail::class, 1);
});

it('si no entrega las cuotas, el aviso de un cobro rechazado igual deja la factura por pagar', function () {
    $sub = recSub($this);
    $this->gw->installmentsFail = 'always';
    $charge = $this->gw->mpCharge($sub->external_id, 'rejected', retrying: true, detail: 'cc_rejected_insufficient_amount');
    recNotice($this, 'subscription_authorized_payment', $charge);
    expect($sub->refresh()->status)->toBe('past_due')->and(BillingInvoice::query()->sole()->status)->toBe('sent');
    // El reintento entra con otro pago de la misma cuota.
    $this->gw->mpCharge($sub->external_id, id: $charge);
    recNotice($this, 'payment', $this->gw->mpPaymentOf($charge));
    expect($sub->refresh()->status)->toBe('active')->and(BillingInvoice::query()->sole()->status)->toBe('paid');
});

it('lee todas las páginas de cobros aunque traigan menos de lo que se pidió', function () {
    $sub = recSub($this);
    foreach (range(1, 14) as $i) {
        $this->gw->mpCharge($sub->external_id, 'rejected', id: (string) (6_000_000_100 + $i));
    }
    $this->gw->mpCharge($sub->external_id, id: '6000000200');
    recSync($sub);
    expect(BillingPayment::query()->where('external_id', '6000000200')->value('status'))->toBe('approved');
});

it('un pago aprobado solo lo cambia una devolución', function () {
    $invoice = recInvoice($this);
    $id = $this->gw->mpPay($invoice->publicId(), 239000);
    recNotice($this, 'payment', $id);
    expect($invoice->refresh()->status)->toBe('paid');
    foreach (['in_mediation', 'rejected', 'pending'] as $status) {
        $this->gw->mpPay($invoice->publicId(), 239000, $status, $id);
        recNotice($this, 'payment', $id);
        expect(BillingPayment::query()->where('external_id', $id)->value('status'))->toBe('approved')->and($invoice->refresh()->status)->toBe('paid');
    }
    $this->gw->mpRefund($id);
    recNotice($this, 'payment', $id);
    expect($invoice->refresh()->status)->toBe('refunded');
    // Un aviso viejo que dice «aprobado» no la vuelve a pagar.
    $this->gw->mpPay($invoice->publicId(), 239000, 'approved', $id);
    recNotice($this, 'payment', $id);
    expect($invoice->refresh()->status)->toBe('refunded')->and(BillingPayment::query()->where('external_id', $id)->value('status'))->toBe('reversed');
    Mail::assertSent(PaymentReceivedMail::class, 1);
});

it('una devolución de una parte deja la factura pagada y avisa una vez por cada devolución', function () {
    $invoice = recInvoice($this);
    $id = $this->gw->mpPay($invoice->publicId(), 239000);
    recNotice($this, 'payment', $id);
    $this->gw->mpRefund($id, 50000);
    foreach (range(1, 2) as $_) {
        recNotice($this, 'payment', $id);
    }
    $payment = BillingPayment::query()->where('external_id', $id)->sole();
    expect($invoice->refresh()->status)->toBe('paid')->and($payment->review)->toBe('partial')->and($payment->toPublicArray()['refunded'])->toBe('50000.00');
    Mail::assertSent(PaymentReviewMail::class, 1);
    // Devuelven el resto: ya no está pagada.
    $this->gw->mpRefund($id, 239000);
    recNotice($this, 'payment', $id);
    expect($invoice->refresh()->status)->toBe('refunded')->and($payment->refresh()->review)->toBe('reversed');
});

it('ve la devolución de un cobro de hace meses en el pago, aunque la cuota no la muestre', function () {
    $sub = recSub($this);
    $charge = $this->gw->mpCharge($sub->external_id);
    recSync($sub);
    $payment = $this->gw->mpPaymentOf($charge);
    $this->travel(100)->days();
    $this->gw->mpRefund($payment, 40000);
    recNotice($this, 'payment', $payment);
    expect(BillingPayment::query()->sole()->review)->toBe('partial')->and(BillingInvoice::query()->sole()->status)->toBe('paid');
    $this->gw->mpRefund($payment);
    recNotice($this, 'payment', $payment);
    expect(BillingPayment::query()->sole()->status)->toBe('reversed')->and(BillingInvoice::query()->sole()->status)->toBe('refunded');
});

it('atiende los contracargos', function () {
    $invoice = recInvoice($this);
    $id = $this->gw->mpPay($invoice->publicId(), 239000);
    recNotice($this, 'payment', $id);
    $this->gw->mpRefund($id, status: 'charged_back');
    $this->gw->chargebacks['217000087654321000'] = [(int) $id];
    recNotice($this, 'topic_chargebacks_wh', '217000087654321000');
    expect($invoice->refresh()->status)->toBe('refunded')->and(BillingPayment::query()->where('external_id', $id)->value('review'))->toBe('reversed');
    Mail::assertSent(PaymentReviewMail::class, fn ($m) => $m->hasTo('admin@plataforma.co'));
});

it('si devuelven el primero de dos pagos, la factura sigue pagada con el otro', function () {
    $invoice = recInvoice($this);
    $first = $this->gw->mpPay($invoice->publicId(), 239000, id: '88001');
    recNotice($this, 'payment', $first);
    $second = $this->gw->mpPay($invoice->publicId(), 239000, id: '88002');
    recNotice($this, 'payment', $second);
    expect(BillingPayment::query()->where('external_id', $second)->value('review'))->toBe('duplicate');
    $this->gw->mpRefund($first);
    recNotice($this, 'payment', $first);
    expect($invoice->refresh()->status)->toBe('paid')->and(BillingPayment::query()->where('external_id', $second)->value('review'))->toBeNull();
    $this->gw->mpRefund($second);
    recNotice($this, 'payment', $second);
    expect($invoice->refresh()->status)->toBe('refunded');
});

it('la revisión de la cuenta encuentra devoluciones y pagos sin aviso, y no se repite antes de tiempo', function () {
    $sub = recSub($this);
    $charge = $this->gw->mpCharge($sub->external_id);
    recSync($sub);
    $invoice = recInvoice($this);
    recReview($this);
    $searches = fn () => count(array_filter($this->gw->sent('GET', '/v1/payments/search'), fn (array $r) => str_contains($r['url'], 'date_last_updated')));
    $before = $searches();
    recReview($this);
    expect($searches())->toBe($before);

    // Dos ventas de otra cosa, un pago por un enlace que nadie está mirando y la devolución de un cobro viejo.
    $this->travel(60)->days();
    $this->gw->mpPay('pedido-1', 1000, id: '70001');
    $this->gw->mpPay('pedido-2', 1000, id: '70002');
    $this->gw->mpPay($invoice->publicId(), 239000, id: '70003');
    $this->gw->mpRefund($this->gw->mpPaymentOf($charge));
    recReview($this);
    expect($invoice->refresh()->status)->toBe('paid')
        ->and(BillingInvoice::query()->where('subscription_id', $sub->id)->orderBy('id')->value('status'))->toBe('refunded')
        ->and(BillingPayment::query()->whereIn('external_id', ['70001', '70002'])->count())->toBe(0);
});

it('en PayPal vuelve a mirar los pagos sueltos por si se devolvieron', function () {
    $invoice = recInvoice($this, 'USD', 59);
    $this->post(recPath($invoice, '/paypal'))->assertRedirect();
    $order = BillingPayment::query()->sole()->external_id;
    $this->gw->orders[$order]['status'] = 'APPROVED';
    $this->get(recPath($invoice).'?volver=paypal')->assertOk();
    expect($invoice->refresh()->status)->toBe('paid');
    recReview($this);
    $this->travel(30)->days();
    $this->gw->orders[$order]['purchase_units'][0]['payments']['captures'][0]['status'] = 'REFUNDED';
    recReview($this);
    expect($invoice->refresh()->status)->toBe('refunded');
});

it('el enlace de pago vence, y se cierra cuando la factura ya se pagó o hay uno más nuevo', function () {
    $invoice = recInvoice($this);
    $this->post(recPath($invoice, '/mercadopago'))->assertRedirect();
    $preference = array_values($this->gw->preferences)[0];
    expect($preference['expires'])->toBeTrue()->and($preference['expiration_date_to'])->toStartWith('2027-03-13')
        ->and($preference['notification_url'])->toContain('?source_news=webhooks')->and(mb_strlen($preference['statement_descriptor']))->toBeLessThanOrEqual(13);
    $this->travel(1)->hours();
    $this->post(recPath($invoice, '/mercadopago'))->assertRedirect();
    $rows = BillingPayment::query()->orderBy('id')->pluck('status', 'external_id');
    expect($rows->values()->all())->toBe(['abandoned', 'started'])->and($this->gw->preferences[$rows->keys()[0]]['expiration_date_to'])->toStartWith('2027-03-10T16:00');

    // La marcan pagada a mano (una transferencia).
    app(InvoiceLifecycle::class)->markPaid($invoice->refresh());
    expect(BillingPayment::query()->pluck('status')->unique()->all())->toBe(['abandoned'])->and($this->gw->sent('PUT', '/checkout/preferences/'))->toHaveCount(2);
});

it('avisa cuando una suscripción activa no trae el cobro que le tocaba', function () {
    $sub = recSub($this);
    $this->gw->mpCharge($sub->external_id);
    recSync($sub);
    // El 10 de abril tocaba otro cobro y Mercado Pago no dijo nada.
    $this->travelTo('2027-04-14 15:00:00');
    recReview($this);
    expect($sub->refresh()->missing_since)->toBeNull();
    $this->travelTo('2027-04-16 15:00:00');
    recReview($this);
    recReview($this);
    expect($sub->refresh()->missing_since->format('Y-m-d'))->toBe('2027-04-10');
    Mail::assertSent(CollectionsAlertMail::class, 1);
    Mail::assertSent(CollectionsAlertMail::class, fn ($m) => $m->kind === 'missing' && $m->accounts === [$this->account->name] && str_contains($m->render(), $this->account->name));
    $keys = fn () => array_column(array_map(fn ($c) => $c->toArray(), app(InstallationDoctor::class)->run()), 'key');
    expect($keys())->toContain('payments.missing');

    $this->gw->mpCharge($sub->external_id);
    recReview($this);
    expect($sub->refresh()->missing_since)->toBeNull()->and($keys())->not->toContain('payments.missing');
});

it('avisa cuando la pasarela deja de aceptar las llaves, una vez al día', function () {
    $sub = recSub($this);
    $this->gw->revoked = true;
    recReview($this);
    recReview($this);
    expect(RejectedKeys::is('mercadopago'))->toBeTrue()->and($sub->refresh()->status)->toBe('active');
    Mail::assertSent(CollectionsAlertMail::class, 1);
    Mail::assertSent(CollectionsAlertMail::class, fn ($m) => $m->kind === 'keys' && $m->hasTo('admin@plataforma.co') && str_contains($m->render(), 'Mercado Pago'));
    $check = collect(app(InstallationDoctor::class)->run())->map(fn ($c) => $c->toArray())->firstWhere('key', 'payments.mercadopago');
    expect($check['status'])->toBe('error')->and($check['title'])->toContain('no acepta las llaves');
    // Guardan las llaves buenas.
    $this->gw->revoked = false;
    recReview($this);
    expect(RejectedKeys::is('mercadopago'))->toBeFalse();
});

it('dice por qué el banco no aprobó el pago', function () {
    $sub = recSub($this);
    $this->gw->mpCharge($sub->external_id, 'rejected', detail: 'cc_rejected_insufficient_amount');
    $sub = recSync($sub);
    expect($sub->status)->toBe('past_due')->and($sub->toPublicArray()['failed_reason'])->toBe('no tenía cupo o saldo suficiente');
    Mail::assertSent(SubscriptionMail::class, fn ($m) => $m->kind === 'failed' && str_contains($m->render(), 'no tenía cupo o saldo suficiente'));

    $invoice = recInvoice($this);
    $this->post(recPath($invoice, '/mercadopago'))->assertRedirect();
    $id = $this->gw->mpPay($invoice->publicId(), 239000, 'rejected');
    $this->gw->mpPayments[$id]['status_detail'] = 'cc_rejected_call_for_authorize';
    $this->get(recPath($invoice).'?volver=mercadopago')->assertOk()->assertSee('El pago no pasó')->assertSee('autorices el pago')->assertDontSee('Todavía no vemos el pago');
    // Nunca se le habla de fraude a quien paga.
    expect(RejectionText::for('cc_rejected_high_risk'))->toBe('no pasó la revisión de seguridad')->and(RejectionText::for('cc_rejected_otro'))->toBe('el banco no lo aprobó')
        ->and(RejectionText::for('accredited'))->toBeNull()->and(RejectionText::for(null))->toBeNull();
});
