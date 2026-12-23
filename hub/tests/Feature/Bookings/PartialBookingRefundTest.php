<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Holds\HoldTeamNotice;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Packages\PackagePrices;
use App\Domain\Bookings\Packages\RefundPackage;
use App\Domain\Payments\Models\PaymentLink;
use Carbon\CarbonImmutable;

require_once __DIR__.'/BalanceFixtures.php';
require_once __DIR__.'/PackageFixtures.php';

/*
 * Devolver una parte de lo que se pagó por una cita o un paquete (0.84.0, K28): la cita sigue en pie y no vuelve a deber lo que ya se
 * cobró; si después se cancela, se devuelve lo que queda y no lo que ya salió.
 */

/** Lo que se ha devuelto de ese pago en Mercado Pago, en total, y su aviso. */
function partBack($test, string $id, float $total, ?string $status = null): void
{
    $test->mp->payments[$id]['transaction_amount_refunded'] = $total;
    $test->mp->payments[$id]['status'] = $status ?? $test->mp->payments[$id]['status'];
    paidNotify($test, $id)->assertOk();
}

function partPending($test, Appointment $a): string
{
    return bookingIn($test->ws, fn () => RefundPolicy::pending($a->refresh()));
}

function partCancel($test, Appointment $a): void
{
    bookingIn($test->ws, fn () => app(ChangeAppointment::class)->cancel($test->ws, $a->refresh(), 'staff', refund: true));
}

function partMoney($test): string
{
    return app(MoneyGenerated::class)->forWorkspace($test->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay())['store_total'];
}

/** @return array<string, string|null> */
function partOf(PaymentLink $l): array
{
    return $l->refresh()->only(['status', 'paid_amount', 'received_amount', 'refunded_amount', 'review_reason']);
}

it('una parte del anticipo: la cita sigue, no debe más y al cancelarla se devuelve lo que queda', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    partBack($this, '9001', 4000);
    expect(balanceOf($a))->toBe(balanceIs('56000.00', '0.00'))->and(partPending($this, $a))->toBe('20000.00')->and(partMoney($this))->toBe('20000.00');

    partCancel($this, $a);
    expect($a->refresh()->payment_status)->toBe('refund_due')->and(partPending($this, $a))->toBe('20000.00')
        ->and(bookingIn($this->ws, fn () => HoldTeamNotice::payments($a)))->toBe('$20.000 en Mercado Pago (pago 9001)')
        ->and(bookingIn($this->ws, fn () => RefundPolicy::told($a, $this->service)))->toContain('Te devolvemos $20.000');

    partBack($this, '9001', 24000, 'refunded');
    expect($a->refresh()->payment_status)->toBe('refunded')->and(partPending($this, $a))->toBe('0.00')->and(bookingIn($this->ws, fn () => RefundPolicy::returned($a)))->toBe('24000.00');
});

it('una cita que se pagó completa: lo que queda por devolver baja y el panel dice cuánto se devolvió', function () {
    balanceSetup($this, ['deposit_type' => 'full', 'deposit_value' => null]);
    $a = balanceBooked($this);
    partBack($this, '9001', 30000);
    expect(partPending($this, $a))->toBe('50000.00');
    $res = $this->actingAs($this->owner)->getJson("{$this->base}/appointments/{$a->publicId()}")->assertOk();
    expect($res->json('payment'))->toMatchArray(['status' => 'paid', 'amount' => '50000.00', 'refunded' => '30000.00']);
});

it('un saldo pagado de más: devolver lo que sobra lo da por resuelto, y devolver menos dice lo que falta', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    balanceCash($this, $a, '30000');
    paidPay($this, $link, '9002');
    expect(partOf($link))->toMatchArray(['paid_amount' => '26000.00', 'received_amount' => '56000.00', 'review_reason' => 'duplicate']);

    partBack($this, '9002', 10000);
    expect(partOf($link))->toMatchArray(['paid_amount' => '26000.00', 'received_amount' => '46000.00', 'refunded_amount' => null, 'review_reason' => 'duplicate'])
        ->and(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'));
    partBack($this, '9002', 30000);
    expect(partOf($link))->toMatchArray(['paid_amount' => '26000.00', 'received_amount' => null, 'refunded_amount' => null, 'review_reason' => null])
        ->and(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'))->and(partMoney($this))->toBe('80000.00');

    // Devolvieron más de lo que sobraba: no vuelve a deber, y si se cancela se le devuelve lo que de verdad queda.
    partBack($this, '9002', 40000);
    expect(partOf($link))->toMatchArray(['paid_amount' => '16000.00', 'received_amount' => null, 'refunded_amount' => '10000.00', 'review_reason' => null])
        ->and(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'))->and(partPending($this, $a))->toBe('70000.00')->and(partMoney($this))->toBe('70000.00');
    // La revisión de cada minuto no encuentra nada que arreglar.
    $this->travel(5)->minutes();
    $at = $a->refresh()->updated_at;
    paidMinute($this);
    expect($a->refresh()->updated_at)->toEqual($at)->and(partOf($link))->toMatchArray(['paid_amount' => '16000.00', 'refunded_amount' => '10000.00']);
});

it('un paquete: sigue activo y al devolverlo se propone lo que falta, sin contar dos veces lo que ya salió', function () {
    packageSetup($this);
    $p = packageBought($this);
    partBack($this, '9001', 100000);
    expect(packageOf($p))->toBe(['active', 10])->and(packageMoney($this))->toBe('350000.00')
        ->and(bookingIn($this->ws, fn () => PackagePrices::refund($p)))->toBe('350000.00');
    packageBook($this);
    expect(bookingIn($this->ws, fn () => PackagePrices::refund($p->refresh())))->toBe('305000.00'); // nueve clases menos lo que ya se devolvió

    bookingIn($this->ws, fn () => app(RefundPackage::class)->handle($this->ws, $p, '305000', null, $this->owner->id));
    expect($p->refresh()->status)->toBe('refunded')->and($p->refunded_amount)->toBe('405000.00')->and(packageMoney($this))->toBe('45000.00');
    // El aviso de lo que devolvieron en Mercado Pago llega después: no baja otra vez.
    partBack($this, '9001', 405000);
    expect(packageMoney($this))->toBe('45000.00');
});
