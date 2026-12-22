<?php

use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Invoices\InvoiceSuggestion;
use App\Domain\Billing\Invoices\IssueInvoice;
use App\Domain\Billing\Invoices\IssueMonthInvoices;
use App\Domain\Billing\Mail\PaymentReceivedMail;
use App\Domain\Billing\Mail\PaymentReviewMail;
use App\Domain\Billing\Mail\SubscriptionMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Queries\PlatformSummary;
use App\Domain\Billing\Subscriptions\SyncSubscription;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeBillingGateways;

/*
 * El cobro automático de los planes con Mercado Pago y PayPal (0.74.0, modulos.md M21). Las pasarelas son falsas
 * (`FakeBillingGateways`): la prueba dice qué hizo la persona y el hub lo consulta.
 */

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    config(['igr-plans.default_plan' => 'diagnostico']);
    $this->travelTo('2027-03-10 15:00:00');
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->owner = $this->userWith2fa(['email' => 'duena@pinturas.co']);
    $this->ws = $this->workspaceFor($this->owner);
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => null, 'country' => 'CO', 'billing_status' => 'active']);
    $this->account = Account::query()->find($this->ws->account_id);
    $this->api = "/api/w/{$this->ws->publicId()}/billing";
    $this->gw = FakeBillingGateways::install();
});

/** Lo pide el dueño y vuelve autorizado (o no). */
function subStart($test, string $plan = 'conversaciones', string $provider = 'mercadopago', string $cycle = 'monthly', bool $approve = true): BillingSubscription
{
    app()->forgetScopedInstances();
    $quote = collect($test->actingAs($test->owner)->postJson($test->api.'/subscription/quote', ['plan_id' => $plan, 'cycle' => $cycle])->assertOk()->json('options'))->firstWhere('provider', $provider);
    $id = $test->actingAs($test->owner)->postJson($test->api.'/subscription', [
        'plan_id' => $plan, 'cycle' => $cycle, 'provider' => $provider, 'amount' => $quote['amount'], 'payer_email' => $provider === 'mercadopago' ? 'Paga@Correo.co' : null,
    ])->assertCreated()->json('id');
    $sub = BillingSubscription::findByPublicId($id);
    if ($approve) {
        $first = $sub->start_at;
        $next = $first !== null && $first->isFuture() ? $first->copy() : null;
        $provider === BillingGateway::PAYPAL ? $test->gw->ppApprove($sub->external_id, $next?->utc()->format('Y-m-d\TH:i:s\Z')) : $test->gw->mpAuthorize($sub->external_id, $next?->format('Y-m-d\TH:i:s.vP'));
        app(SyncSubscription::class)->handle($sub);
    }

    return $sub->refresh();
}

function subSync(BillingSubscription $sub): BillingSubscription
{
    app()->forgetScopedInstances();

    return app(SyncSubscription::class)->handle($sub);
}

/** @return list<array{0: string, 1: string, 2: string, 3: string}> */
function subInvoices(Account $account): array
{
    return BillingInvoice::query()->where('account_id', $account->id)->orderBy('id')->get()->map(fn ($i) => [$i->source, $i->period->format('Y-m'), (string) $i->total, $i->status])->all();
}

it('dice cuánto cobraría cada medio de pago, en su moneda y con el descuento del año', function () {
    config(['igr-plans.annual_discount_pct' => 20]);
    $options = $this->actingAs($this->owner)->postJson($this->api.'/subscription/quote', ['plan_id' => 'conversaciones', 'cycle' => 'monthly'])->assertOk()->json('options');
    expect(array_map(fn ($o) => [$o['provider'], $o['currency'], $o['amount'], $o['start_at'], $o['apply_at']], $options))->toBe([
        ['mercadopago', 'COP', '239000.00', null, null], ['paypal', 'USD', '59.00', null, null],
    ]);
    $annual = $this->actingAs($this->owner)->postJson($this->api.'/subscription/quote', ['plan_id' => 'conversaciones', 'cycle' => 'annual'])->json('options');
    expect($annual[0]['amount'])->toBe('2294400.00')->and($annual[0]['months'])->toBe(12)->and($annual[1]['amount'])->toBe('566.40');

    // Una cuenta de México: Mercado Pago de Colombia no cobra en dólares, PayPal sí.
    DB::table('accounts')->where('id', $this->account->id)->update(['country' => 'MX']);
    expect(array_column($this->actingAs($this->owner)->postJson($this->api.'/subscription/quote', ['plan_id' => 'conversaciones', 'cycle' => 'monthly'])->json('options'), 'provider'))->toBe(['paypal'])
        // El plan gratuito no se cobra.
        ->and($this->actingAs($this->owner)->postJson($this->api.'/subscription/quote', ['plan_id' => 'diagnostico', 'cycle' => 'monthly'])->json('options'))->toBe([]);
});

it('activa el cobro con Mercado Pago: pasa al plan, y cada cobro deja una factura pagada con su recibo', function () {
    $sub = subStart($this, approve: false);
    $sent = $this->gw->sent('POST', '/preapproval')[0]['body'];
    expect($sent)->toMatchArray(['payer_email' => 'paga@correo.co', 'external_reference' => $sub->publicId(), 'status' => 'pending', 'reason' => 'Plan Conversaciones'])
        ->and($sent['auto_recurring'])->toBe(['frequency' => 1, 'frequency_type' => 'months', 'transaction_amount' => 239000, 'currency_id' => 'COP'])
        ->and($sent['back_url'])->toContain('/facturacion?suscripcion='.$sub->publicId())
        // El correo de quien paga va cifrado y no vuelve al panel.
        ->and((string) DB::table('billing_subscriptions')->value('payer_email'))->not->toContain('correo.co')
        ->and($this->account->refresh()->plan_id)->toBeNull();

    // Volvió sin autorizar: sigue pendiente y nada cambia.
    $this->actingAs($this->owner)->postJson($this->api.'/subscription/refresh')->assertOk()->assertJsonPath('subscription.status', 'pending');
    $this->travel(10)->seconds();
    $this->gw->mpAuthorize($sub->external_id);
    $this->gw->mpCharge($sub->external_id);
    $this->actingAs($this->owner)->postJson($this->api.'/subscription/refresh')->assertOk()->assertJsonPath('subscription.status', 'active')->assertJsonMissingPath('subscription.payer_email');
    expect($this->account->refresh()->plan_id)->toBe('conversaciones')
        ->and(subInvoices($this->account))->toBe([['subscription', '2027-03', '239000.00', 'paid']]);
    Mail::assertSent(SubscriptionMail::class, fn ($m) => $m->kind === 'activated');
    Mail::assertSent(PaymentReceivedMail::class, 1);

    // Volver a mirar no repite nada; el mes siguiente deja la suya.
    subSync($sub);
    expect(subInvoices($this->account))->toHaveCount(1);
    $this->travelTo('2027-04-10 16:00:00');
    $this->gw->mpAuthorize($sub->external_id);
    $this->gw->mpCharge($sub->external_id);
    subSync($sub);
    expect(array_column(subInvoices($this->account), 1))->toBe(['2027-03', '2027-04'])->and(BillingPayment::query()->count())->toBe(2);
});

it('con el mes ya facturado, el primer cobro es el del mes que sigue', function () {
    DB::table('accounts')->where('id', $this->account->id)->update(['plan_id' => 'conversaciones']);
    $s = InvoiceSuggestion::for($this->account->refresh(), '2027-03');
    app(IssueInvoice::class)->handle($this->account, '2027-03', $s->lines, $s->currency, null, null, null, $s->months, $s->businesses);
    $sub = subStart($this);
    expect($sub->start_at->toDateTimeString())->toBe('2027-04-01 12:00:00')
        ->and($this->gw->sent('POST', '/preapproval')[0]['body']['auto_recurring']['start_date'])->toBe('2027-04-01T12:00:00.000Z')
        ->and($sub->status)->toBe('active')->and($sub->adjustment)->toBeNull();

    // Subir de plan rige ya y la diferencia de los días que faltan (21,875 de 30) va en una factura aparte.
    $up = subStart($this, 'crecimiento');
    expect($up->start_at->toDateTimeString())->toBe('2027-04-01 12:00:00')->and($this->account->refresh()->plan_id)->toBe('crecimiento')
        ->and((string) $up->adjustment)->toBe('189583.00')
        ->and(collect(subInvoices($this->account))->last())->toBe(['adjustment', '2027-03', '189583.00', 'sent'])
        // La anterior quedó cancelada también en Mercado Pago.
        ->and($sub->refresh()->status)->toBe('cancelled')->and($sub->cancel_reason)->toBe('replaced')
        ->and($this->gw->preapprovals[$sub->external_id]['status'])->toBe('cancelled');

    // Bajar rige cuando termina lo pagado.
    $down = subStart($this, 'inicio');
    expect($this->account->refresh()->plan_id)->toBe('crecimiento')->and($down->apply_at->toDateTimeString())->toBe('2027-04-01 12:00:00')->and($down->applied_at)->toBeNull();
    $this->travelTo('2027-04-01 12:45:00');
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    expect($this->account->refresh()->plan_id)->toBe('inicio');
});

it('un cobro que falla deja la factura por pagar y el reintento la paga', function () {
    $sub = subStart($this);
    $this->gw->mpCharge($sub->external_id);
    subSync($sub);
    $this->travelTo('2027-04-10 16:00:00');
    $charge = $this->gw->mpCharge($sub->external_id, 'rejected', retrying: true);
    $sub = subSync($sub);
    $invoice = BillingInvoice::query()->where('period', '2027-04-01')->firstOrFail();
    expect($sub->status)->toBe('past_due')->and($sub->retrying)->toBeTrue()
        ->and([$invoice->status, $invoice->due_at->format('Y-m-d')])->toBe(['sent', '2027-04-17'])
        // Mientras Mercado Pago lo reintenta no se ofrece pagarla: se cobraría dos veces.
        ->and($invoice->toPublicArray()['payment_url'])->toBeNull();
    Mail::assertSent(SubscriptionMail::class, fn ($m) => $m->kind === 'failed' && $m->subscription->retrying);
    subSync($sub);
    Mail::assertSent(SubscriptionMail::class, 2); // El de activación y uno solo del fallo.

    $this->travel(2)->days();
    $this->gw->mpCharge($sub->external_id, id: $charge);
    $sub = subSync($sub);
    expect($sub->status)->toBe('active')->and($invoice->refresh()->status)->toBe('paid')->and(subInvoices($this->account))->toHaveCount(2);
});

it('si no se pudo cobrar, la factura vence y la cuenta sigue el camino de siempre; pagarla la deja al día', function () {
    $sub = subStart($this);
    $this->gw->mpCharge($sub->external_id, 'rejected');
    $sub = subSync($sub);
    $invoice = BillingInvoice::query()->firstOrFail();
    expect($invoice->toPublicArray()['payment_url'])->toContain('/pagar/'.$invoice->publicId().'/');
    $this->travelTo('2027-03-18 15:00:00');
    $this->artisan('igr:billing:status')->assertSuccessful();
    expect($invoice->refresh()->status)->toBe('overdue')->and(DB::table('accounts')->where('id', $this->account->id)->value('billing_status'))->toBe('grace');

    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->actingAs($admin)->postJson('/api/platform/invoices/'.$invoice->publicId().'/paid')->assertOk();
    expect($sub->refresh()->status)->toBe('active')->and(DB::table('accounts')->where('id', $this->account->id)->value('billing_status'))->toBe('active');
    // El cobro fallido se sigue viendo en Mercado Pago, pero ya está resuelto.
    expect(subSync($sub)->status)->toBe('active')->and(subInvoices($this->account))->toHaveCount(1);
});

it('PayPal cobra en dólares, reutiliza su plan y suma lo atrasado al siguiente cobro', function () {
    $sub = subStart($this, provider: 'paypal');
    $plan = $this->gw->sent('POST', '/v1/billing/plans')[0]['body'];
    expect($plan['billing_cycles'][0]['pricing_scheme']['fixed_price'])->toBe(['value' => '59.00', 'currency_code' => 'USD'])
        ->and($this->gw->sent('POST', '/v1/billing/subscriptions')[0]['body']['custom_id'])->toBe($sub->publicId());
    $this->gw->ppCharge($sub->external_id, '59.00');
    subSync($sub);

    // Abril no se pudo cobrar (tres intentos): una sola factura pendiente, sin ofrecer el pago mientras reintenta.
    foreach (['2027-04-10', '2027-04-15', '2027-04-20'] as $i => $day) {
        $this->travelTo($day.' 16:00:00');
        $this->gw->ppFail($sub->external_id, retry: $i < 2);
        $sub = subSync($sub);
        expect($sub->status)->toBe('past_due')->and($sub->retrying)->toBe($i < 2);
    }
    expect(subInvoices($this->account))->toBe([['subscription', '2027-03', '59.00', 'paid'], ['subscription', '2027-04', '59.00', 'sent']]);

    // En mayo cobra los dos meses juntos: paga la pendiente y deja la de mayo.
    $this->travelTo('2027-05-10 16:00:00');
    $this->gw->ppCharge($sub->external_id, '118.00');
    $sub = subSync($sub);
    expect($sub->status)->toBe('active')->and(subInvoices($this->account))->toBe([
        ['subscription', '2027-03', '59.00', 'paid'], ['subscription', '2027-04', '59.00', 'paid'], ['subscription', '2027-05', '59.00', 'paid'],
    ])->and(BillingPayment::query()->whereNotNull('review')->count())->toBe(0);

    // Otra cuenta con el mismo plan usa el mismo plan de PayPal.
    $other = $this->userWith2fa();
    $ws = $this->workspaceFor($other, 'Otra tienda');
    $before = count($this->gw->sent('POST', '/v1/billing/plans'));
    $this->actingAs($other)->postJson("/api/w/{$ws->publicId()}/billing/subscription", ['plan_id' => 'conversaciones', 'cycle' => 'monthly', 'provider' => 'paypal', 'amount' => '59'])->assertCreated();
    expect(count($this->gw->sent('POST', '/v1/billing/plans')))->toBe($before);
});

it('pagar por fuera lo que PayPal no pudo cobrar evita que lo sume al siguiente', function () {
    $sub = subStart($this, provider: 'paypal');
    $this->gw->ppFail($sub->external_id, retry: false);
    $sub = subSync($sub);
    $invoice = BillingInvoice::query()->firstOrFail();
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->actingAs($admin)->postJson('/api/platform/invoices/'.$invoice->publicId().'/paid')->assertOk();
    $patch = collect($this->gw->sent('PATCH', '/v1/billing/subscriptions/'.$sub->external_id))->last()['body'];
    expect($patch[0]['path'])->toBe('/billing_info/outstanding_balance')->and($patch[0]['value']['value'])->toBe('0.00')
        ->and(subSync($sub)->status)->toBe('active')->and(subInvoices($this->account))->toHaveCount(1);
});

it('cancelar deja de cobrar: sigue con el plan y su factura, o lo deja al terminar lo pagado', function () {
    $sub = subStart($this);
    $this->gw->mpCharge($sub->external_id);
    $sub = subSync($sub);
    // Si Mercado Pago no confirma, no se da por cancelada.
    $this->gw->down = true;
    $this->actingAs($this->owner)->postJson($this->api.'/subscription/cancel', ['mode' => 'plan'])->assertStatus(503);
    expect($sub->refresh()->status)->toBe('active');
    $this->gw->down = false;

    $this->actingAs($this->owner)->postJson($this->api.'/subscription/cancel', ['mode' => 'plan'])->assertOk()
        ->assertJsonPath('subscription.status', 'cancelled')->assertJsonPath('subscription.cancel_mode', 'plan');
    expect($this->gw->preapprovals[$sub->external_id]['status'])->toBe('cancelled')->and($sub->refresh()->ends_at->format('Y-m-d'))->toBe('2027-04-10')
        ->and($this->account->refresh()->plan_id)->toBe('conversaciones');
    Mail::assertSent(SubscriptionMail::class, fn ($m) => $m->kind === 'ended');
    $this->travelTo('2027-04-11 08:00:00');
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    expect($this->account->refresh()->plan_id)->toBe('diagnostico');

    // Volver al cobro automático y luego a las facturas: el mes de la cancelación solo cobra los días que faltan.
    $again = subStart($this);
    $this->gw->mpCharge($again->external_id);
    subSync($again);
    $this->actingAs($this->owner)->postJson($this->api.'/subscription/cancel', ['mode' => 'invoices'])->assertOk();
    $lines = InvoiceSuggestion::for($this->account->refresh(), '2027-05')->lines;
    expect($again->refresh()->ends_at->format('Y-m-d'))->toBe('2027-05-11')
        ->and($lines[0]['concept'])->toBe('Plan Conversaciones, del 11 al 31 de mayo')->and($lines[0]['unit_price'])->toBe('161903.00')
        ->and(InvoiceSuggestion::for($this->account, '2027-06')->lines[0]['unit_price'])->toBe('239000.00');
});

it('si la pasarela la termina o la pausa, la cuenta sigue con su plan y sus facturas', function () {
    $sub = subStart($this);
    $this->gw->mpCharge($sub->external_id);
    subSync($sub);
    $this->gw->preapprovals[$sub->external_id]['status'] = 'paused';
    $sub = subSync($sub);
    expect([$sub->status, $sub->cancel_reason, $sub->cancel_mode])->toBe(['cancelled', 'provider', 'invoices'])
        ->and($this->account->refresh()->plan_id)->toBe('conversaciones')
        // Una pausada se podría reanudar allá y cobrar: se cancela.
        ->and($this->gw->preapprovals[$sub->external_id]['status'])->toBe('cancelled');
});

it('una autorizada tarde o de un intento viejo se cancela sola y no cambia nada', function () {
    $old = subStart($this, 'inicio', approve: false);
    $new = subStart($this);
    expect($old->refresh()->status)->toBe('expired');
    $this->gw->preapprovals[$old->external_id]['status'] = 'authorized';
    subSync($old);
    expect($this->gw->preapprovals[$old->external_id]['status'])->toBe('cancelled')->and($new->refresh()->status)->toBe('active')
        ->and($this->account->refresh()->plan_id)->toBe('conversaciones');

    // Y una que nadie autoriza deja de esperarse a los 3 días.
    $never = subStart($this, 'pro', approve: false);
    $this->travel(4)->days();
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    expect($never->refresh()->status)->toBe('expired')->and($new->refresh()->status)->toBe('active');
});

it('el lote del mes no vuelve a cobrar lo que cobra la suscripción, pero sí los negocios nuevos', function () {
    $sub = subStart($this);
    $this->gw->mpCharge($sub->external_id);
    subSync($sub);
    $plan = app(IssueMonthInvoices::class)->plan('2027-03');
    expect($plan['skipped']['subscription'])->toBe(1)->and(collect($plan['to_invoice'])->pluck('account.id'))->not->toContain($this->account->id);

    $ws = Workspace::query()->where('account_id', $this->account->id)->firstOrFail()->replicate(['ch_id']);
    $ws->forceFill(['id' => strtoupper((string) Str::ulid()), 'name' => 'Otra sede', 'slug' => 'otra-sede'])->save();
    $lines = InvoiceSuggestion::for($this->account->refresh(), '2027-04')->lines;
    expect(array_map(fn ($l) => [$l['concept'], $l['quantity']], $lines))->toBe([['Plan Conversaciones, negocios nuevos', 1]]);

    // El resumen de la plataforma cuenta lo que de verdad paga.
    Plan::query()->whereKey('conversaciones')->update(['price_cop' => 300000]);
    expect(collect(app(PlatformSummary::class)->handle()['monthly'])->firstWhere('currency', 'COP')['amount'])->toBe('239000.00');
});

it('una devolución deja la factura como devuelta y le avisa a la plataforma', function () {
    $this->userWith2fa(['is_platform_admin' => true, 'email' => 'admin@plataforma.co']);
    $sub = subStart($this);
    $charge = $this->gw->mpCharge($sub->external_id);
    subSync($sub);
    $this->gw->mpCharge($sub->external_id, 'refunded', id: $charge);
    subSync($sub);
    expect(subInvoices($this->account))->toBe([['subscription', '2027-03', '239000.00', 'refunded']])
        ->and(BillingPayment::query()->value('review'))->toBe('reversed');
    Mail::assertSent(PaymentReviewMail::class, fn ($m) => $m->hasTo('admin@plataforma.co'));

    // Un cobro que entra después de cancelar también queda por revisar.
    $this->actingAs($this->owner)->postJson($this->api.'/subscription/cancel', ['mode' => 'invoices'])->assertOk();
    $this->travel(1)->days();
    $this->gw->mpCharge($sub->external_id);
    subSync($sub);
    expect(BillingPayment::query()->latest('id')->value('review'))->toBe('after_cancel');
});

it('cierra el cobro de una cuenta sin negocios abiertos', function () {
    $sub = subStart($this);
    DB::table('workspaces')->where('id', $this->ws->id)->update(['status' => 'closed']);
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    expect($sub->refresh()->cancel_reason)->toBe('closed')->and($this->gw->preapprovals[$sub->external_id]['status'])->toBe('cancelled');
});

it('solo quien maneja la facturación, con el valor que vio y con un error claro', function () {
    $member = $this->addMember($this->ws, WorkspaceRole::Admin, twoFactor: true);
    $body = ['plan_id' => 'conversaciones', 'cycle' => 'monthly', 'provider' => 'mercadopago', 'amount' => '239000', 'payer_email' => 'paga@correo.co'];
    $this->actingAs($member)->postJson($this->api.'/subscription', $body)->assertForbidden();
    $this->actingAs($member)->getJson($this->api)->assertOk()->assertJsonPath('gateways', [])->assertJsonPath('subscription', null);
    $this->actingAs($this->owner)->postJson($this->api.'/subscription', ['amount' => '100'] + $body)->assertStatus(409)->assertJsonPath('reason', 'amount_changed');
    $this->actingAs($this->owner)->postJson($this->api.'/subscription', ['payer_email' => null] + $body)->assertUnprocessable()->assertJsonValidationErrors('payer_email');
    $this->gw->error = [['message' => 'rejected_by_regulations_collector_non_compliant', 'status' => 403], 403];
    $this->actingAs($this->owner)->postJson($this->api.'/subscription', $body)->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'verificación de datos'));
    expect(BillingSubscription::query()->count())->toBe(0);
    $this->actingAs($this->owner)->getJson($this->api)->assertOk()->assertJsonPath('gateways.0.key', 'mercadopago')->assertJsonPath('gateways.1.label', 'PayPal');
});

it('en la prueba gratis no cobra ni la diferencia de los días que faltan', function () {
    DB::table('accounts')->where('id', $this->account->id)->update(['plan_id' => 'conversaciones', 'billing_status' => 'trial', 'trial_ends_at' => '2027-03-25 12:00:00']);
    $quote = fn (string $plan) => $this->actingAs($this->owner)->postJson($this->api.'/subscription/quote', ['plan_id' => $plan, 'cycle' => 'monthly'])->json('options')[0];
    // Subir rige ya; quedarse o bajar, cuando termina la prueba. El primer cobro siempre es al final de la prueba.
    expect($quote('crecimiento'))->toMatchArray(['paid_by' => 'trial', 'apply_at' => null, 'adjustment' => null])
        ->and($quote('conversaciones'))->toMatchArray(['paid_by' => 'trial', 'adjustment' => null])
        ->and($quote('conversaciones')['apply_at'])->toStartWith('2027-03-25')
        ->and($quote('crecimiento')['start_at'])->toStartWith('2027-03-25');
    subStart($this, 'crecimiento');
    expect($this->account->refresh()->plan_id)->toBe('crecimiento')->and(subInvoices($this->account))->toBe([]);
});

it('si algo falla a mitad de aplicar un cobro no queda anotado, y la próxima revisión lo aplica completo', function () {
    $sub = subStart($this);
    $this->gw->mpCharge($sub->external_id);
    $broken = true;
    BillingInvoice::creating(function () use (&$broken): void {
        if ($broken) {
            throw new RuntimeException('se cayó la base');
        }
    });
    expect(fn () => subSync($sub))->toThrow(RuntimeException::class);
    expect(BillingPayment::query()->count())->toBe(0)->and(subInvoices($this->account))->toBe([]);
    Mail::assertNotSent(PaymentReceivedMail::class);

    $broken = false;
    subSync($sub);
    expect(subInvoices($this->account))->toBe([['subscription', '2027-03', '239000.00', 'paid']])->and(BillingPayment::query()->value('status'))->toBe('approved');
    Mail::assertSent(PaymentReceivedMail::class, 1);
});

it('si falla al activarla sigue pendiente, y la próxima revisión termina sin repetir la factura de la diferencia', function () {
    DB::table('accounts')->where('id', $this->account->id)->update(['plan_id' => 'conversaciones']);
    $s = InvoiceSuggestion::for($this->account->refresh(), '2027-03');
    app(IssueInvoice::class)->handle($this->account, '2027-03', $s->lines, $s->currency, null, null, null, $s->months, $s->businesses);
    $broken = true;
    BillingSubscription::updating(function (BillingSubscription $row) use (&$broken): void {
        if ($broken && $row->isDirty('status') && $row->status === 'active') {
            throw new RuntimeException('se cayó la base');
        }
    });
    expect(fn () => subStart($this, 'crecimiento'))->toThrow(RuntimeException::class);
    $sub = BillingSubscription::query()->sole();
    expect($sub->status)->toBe('pending')->and(array_column(subInvoices($this->account), 0))->toBe(['manual', 'adjustment']);

    $broken = false;
    expect(subSync($sub)->status)->toBe('active')->and($this->account->refresh()->plan_id)->toBe('crecimiento')
        ->and(array_column(subInvoices($this->account), 0))->toBe(['manual', 'adjustment']);
    Mail::assertSent(SubscriptionMail::class, 1);
});
