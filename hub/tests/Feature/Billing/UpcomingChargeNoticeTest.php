<?php

use App\Domain\Billing\Mail\SubscriptionMail;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Subscriptions\UpcomingCharges;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeBillingGateways;

/*
 * El aviso antes de cada cobro automático (0.87.0, modulos.md M21; cumplimiento.md §6): una semana antes, una vez por cobro, con
 * cuánto, cuándo, con qué y dónde cancelar.
 */

beforeEach(function () {
    Mail::fake();
    $this->travelTo('2027-03-20 15:00:00');
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->owner = $this->userWith2fa(['email' => 'duena@pinturas.co']);
    $this->ws = $this->workspaceFor($this->owner);
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'conversaciones', 'country' => 'CO', 'billing_status' => 'active', 'billing_email' => 'pagos@pinturas.co']);
    // Sin pasarela conectada: el aviso no la necesita.
    FakeBillingGateways::install(false, false);
});

function chargeSub($test, array $with = []): BillingSubscription
{
    return BillingSubscription::query()->create(array_replace([
        'account_id' => $test->ws->account_id, 'workspace_id' => $test->ws->id, 'provider' => 'mercadopago', 'external_id' => 'pre_1', 'status' => 'active', 'plan_id' => 'conversaciones',
        'cycle' => 'monthly', 'months' => 1, 'currency' => 'COP', 'amount' => '239000', 'businesses' => 1, 'extras' => 0,
        'lines' => [['concept' => 'Plan Conversaciones', 'quantity' => 1, 'unit_price' => '239000.00']],
        'activated_at' => '2027-03-10 15:00:00', 'applied_at' => '2027-03-10 15:00:00', 'last_charge_at' => '2027-03-10 15:00:00', 'next_charge_at' => '2027-04-10 15:00:00', 'last_synced_at' => now(),
    ], $with));
}

/** @return list<string> los asuntos de los avisos que salieron, por correo */
function chargeNotices(): array
{
    return Mail::sent(SubscriptionMail::class, fn ($m) => $m->kind === SubscriptionMail::UPCOMING)->map(fn ($m) => $m->to[0]['address'].' · '.$m->envelope()->subject)->sort()->values()->all();
}

it('avisa una semana antes de cada cobro, una vez, a quien paga', function () {
    $sub = chargeSub($this);
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    expect(chargeNotices())->toBe([]);

    $this->travelTo('2027-04-03 15:30:00');
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    expect(chargeNotices())->toBe(['duena@pinturas.co · El 10 de abril se cobra tu plan', 'pagos@pinturas.co · El 10 de abril se cobra tu plan'])
        ->and($sub->refresh()->told_charge_at->toDateTimeString())->toBe('2027-04-10 15:00:00');
    Mail::assertSent(SubscriptionMail::class, function ($m) {
        $html = $m->render();
        expect($html)->toContain('El 10 de abril de 2027, Mercado Pago cobra COP 239.000 por un mes más del Plan Conversaciones.')
            ->toContain('cambiar de plan, pagar con otra tarjeta o cancelar')->toContain('/facturacion');

        return true;
    });

    // La pasarela movió la fecha dos días: no se repite. El mes siguiente, sí.
    $sub->forceFill(['next_charge_at' => '2027-04-12 15:00:00'])->save();
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    expect(chargeNotices())->toHaveCount(2);
    $sub->forceFill(['last_charge_at' => '2027-04-12 15:00:00', 'next_charge_at' => '2027-05-12 15:00:00'])->save();
    $this->travelTo('2027-05-05 16:00:00');
    $this->artisan('igr:billing:subscriptions')->assertSuccessful();
    expect(chargeNotices())->toHaveCount(4)->toContain('pagos@pinturas.co · El 12 de mayo se cobra tu plan');
});

it('la fecha es la del negocio y el pago anual dice que es por un año', function () {
    chargeSub($this, ['cycle' => 'annual', 'months' => 12, 'amount' => '2294400', 'next_charge_at' => '2027-03-26 03:00:00', 'last_charge_at' => '2026-03-26 03:00:00', 'activated_at' => '2026-03-26 03:00:00']);
    expect(app(UpcomingCharges::class)->tell())->toBe(1);
    Mail::assertSent(SubscriptionMail::class, fn ($m) => $m->envelope()->subject === 'El 25 de marzo se cobra tu plan'
        && str_contains($m->render(), 'El 25 de marzo de 2027, Mercado Pago cobra COP 2.294.400 por un año más del Plan Conversaciones.'));
});

it('del primer cobro solo avisa si hace tiempo que se activó: al activarlo ya se dijo la fecha', function () {
    $sub = chargeSub($this, ['activated_at' => '2027-03-17 15:00:00', 'last_charge_at' => null, 'next_charge_at' => null, 'start_at' => '2027-03-25 15:00:00']);
    expect(app(UpcomingCharges::class)->tell())->toBe(0);
    $sub->forceFill(['activated_at' => '2027-02-25 15:00:00'])->save();
    expect(app(UpcomingCharges::class)->tell())->toBe(1)->and($sub->refresh()->told_charge_at->toDateTimeString())->toBe('2027-03-25 15:00:00');
});

it('no avisa de un cobro que no va a pasar', function (string $status) {
    chargeSub($this, ['status' => $status, 'next_charge_at' => '2027-03-25 15:00:00']);
    expect(app(UpcomingCharges::class)->tell())->toBe(0)->and(chargeNotices())->toBe([]);
})->with(['pending', 'past_due', 'cancelled', 'expired']);

it('si el correo no sale, la siguiente revisión lo intenta otra vez', function () {
    $sub = chargeSub($this, ['next_charge_at' => '2027-03-25 15:00:00']);
    $fake = Mail::getFacadeRoot();
    Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP caído'));
    expect(app(UpcomingCharges::class)->tell())->toBe(0)->and($sub->refresh()->told_charge_at)->toBeNull();
    Mail::swap($fake);
    expect(app(UpcomingCharges::class)->tell())->toBe(1)->and(chargeNotices())->toHaveCount(2);
});

it('nunca avisa con menos días de los que pide la ley en México', function () {
    config(['igr-plans.subscriptions.notice_days' => 2]);
    expect(UpcomingCharges::days())->toBe(5);
    config(['igr-plans.subscriptions.notice_days' => 10]);
    expect(UpcomingCharges::days())->toBe(10);
});
