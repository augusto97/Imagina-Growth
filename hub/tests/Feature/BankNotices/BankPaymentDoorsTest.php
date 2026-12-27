<?php

use App\Domain\BankNotices\Actions\ConfirmBankPayment;
use App\Domain\BankNotices\Actions\UndoBankPayment;
use App\Domain\BankNotices\Matching\PaymentMatcher;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Payments\Models\PaymentLink;

require_once __DIR__.'/../Bookings/BalanceFixtures.php';
require_once __DIR__.'/../SalesQuotes/QuoteFixtures.php';

/*
 * Un negocio sin tienda (0.96.0): el pago que avisó el banco es el anticipo de una cita, lo que falta de ella o una cotización. Cada uno pasa por
 * su puerta de siempre.
 */
function bankPaid($test, string $amount, string $payer = 'ANA RUIZ'): BankPayment
{
    return bookingIn($test->ws, fn () => BankPayment::query()->create(['workspace_id' => $test->ws->id, 'mail_key' => bin2hex(random_bytes(32)), 'state' => 'open', 'domain' => 'banco.example', 'amount' => $amount,
        'currency' => 'COP', 'payer' => $payer, 'paid_at' => now(), 'sent_at' => now(), 'to_proven' => true]));
}

function bankConfirm($test, BankPayment $payment, string $kind, string $id, ?string $as = null): BankPayment
{
    return bookingIn($test->ws, fn () => app(ConfirmBankPayment::class)->handle($test->ws, $payment, $kind, $id, $test->owner->id, $as));
}

/** @return list<string> */
function bankSays($test, BankPayment $payment): array
{
    return bookingIn($test->ws, function () use ($test, $payment): array {
        $match = PaymentMatcher::for($test->ws->id, $payment)->match($payment);

        return [$match->state, ...array_map(fn ($c): string => $c->of->kind.' '.$c->of->label.($c->diff !== null ? ' '.$c->diff : ''), $match->candidates)];
    });
}

it('el anticipo de una cita: el pago la confirma, como si hubiera pagado en línea', function () {
    balanceSetup($this);
    $held = paidBook($this, $this->ana, $this->at);
    $payment = bankPaid($this, '24000.00', trim($this->ana->first_name.' '.$this->ana->last_name));
    expect(bankSays($this, $payment)[0])->toBe('one');
    bankConfirm($this, $payment, 'link', $held->link->id);
    $a = bookingIn($this->ws, fn () => Appointment::query()->findOrFail($held->hold->id));
    expect(balanceOf($a))->toBe(balanceIs('56000.00', '0.00'))
        ->and(bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($held->link->id)->only(['status', 'provider'])))->toBe(['status' => 'paid', 'provider' => 'bank']);
    // La cita sigue en pie si se suelta el pago: se dice, y no se toca.
    expect(bookingIn($this->ws, fn () => app(UndoBankPayment::class)->handle($this->ws, $payment, $this->owner->id))['stays'])->toBe('booking')
        ->and(balanceOf($a)['status'])->toBe('confirmed');
});

it('lo que falta de una cita: se descuenta lo que llegó, y soltarlo lo devuelve', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    $part = bankPaid($this, '20000.00');
    bankConfirm($this, $part, 'balance', $a->id);
    expect(balanceOf($a))->toBe(balanceIs('36000.00', '20000.00'));
    $rest = bankPaid($this, '36000.00');
    expect(bankSays($this, $rest)[0])->toBe('one');
    bankConfirm($this, $rest, 'balance', $a->id);
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'));
    bookingIn($this->ws, fn () => app(UndoBankPayment::class)->handle($this->ws, $rest, $this->owner->id));
    expect(balanceOf($a))->toBe(balanceIs('36000.00', '20000.00'));
    // De más: se anota lo que debía.
    bankConfirm($this, bankPaid($this, '40000.00'), 'balance', $a->id);
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'));
});

it('una cotización: el anticipo la acepta y el resto la termina de pagar', function () {
    sqtSetup($this);
    $quote = sqtSent($this);
    $payment = bankPaid($this, '600000.00', trim($this->ana->first_name.' '.$this->ana->last_name));
    expect(bankSays($this, $payment)[0])->toBe('one');
    bankConfirm($this, $payment, 'quote', $quote->id);
    expect(sqtNow($this, $quote)->status)->toBe('accepted');
    $rest = bankPaid($this, '600000.00');
    expect(bankSays($this, $rest)[0])->toBe('one');
    bankConfirm($this, $rest, 'quote', $quote->id);
    expect(fn () => bankConfirm($this, bankPaid($this, '600000.00'), 'quote', $quote->id))->toThrow('Ya está pagado');
    expect(bookingIn($this->ws, fn () => PaymentLink::query()->where('sales_quote_id', $quote->id)->where('status', 'paid')->pluck('kind')->sort()->values()->all()))->toBe(['deposit', 'payment']);
});

it('pagó por transferencia y además por el enlace: la venta cuenta una vez, y devolver el de la pasarela no quita el del banco', function () {
    balanceSetup($this, ['deposit_type' => 'full', 'deposit_value' => null]);
    $held = paidBook($this, $this->ana, $this->at);
    bankConfirm($this, bankPaid($this, '80000.00'), 'link', $held->link->id);
    paidPay($this, $held->link, '9001');
    $link = bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($held->link->id));
    expect($link->only(['status', 'provider', 'paid_amount', 'review_reason']))->toBe(['status' => 'paid', 'provider' => 'bank', 'paid_amount' => '80000.00', 'review_reason' => 'duplicate']);
    paidPay($this, $held->link, '9001', ['status' => 'refunded', 'transaction_amount_refunded' => 80000]);
    expect($link->refresh()->only(['status', 'review_reason']))->toBe(['status' => 'paid', 'review_reason' => null]);
});
