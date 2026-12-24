<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Balance\ApplyBalancePayment;
use App\Domain\Bookings\Balance\AppointmentMoney;
use App\Domain\Bookings\Holds\RefundAppointment;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Payments\Models\PaymentLink;
use Carbon\CarbonImmutable;

require_once __DIR__.'/../Feature/Bookings/BalanceFixtures.php';

/*
 * El saldo de una cita (0.82.0) no cruza negocios: ni verlo, ni cobrarlo, ni marcarlo pagado, ni deshacerlo, ni perdonarlo, ni
 * mover la cuenta con un trabajo que lleve el espacio de trabajo de otro. Tampoco acordar ni anotar cuánto se devuelve (0.85.0).
 */

it('un negocio no ve ni toca el saldo de otro', function () {
    balanceSetup($this); // el otro negocio, con una cita que debe
    $a = balanceBooked($this);
    $cash = balanceCash($this, $a, '20000');
    $link = balanceLink($this, $a);
    $me = $this->userWith2fa();
    $mine = $this->workspaceFor($me, 'Mi negocio');

    $this->actingAs($me);
    $theirs = "/api/w/{$this->ws->publicId()}/bookings/appointments/{$a->publicId()}";
    $api = "/api/w/{$mine->publicId()}/bookings/appointments";
    foreach (["{$api}/{$a->publicId()}", $theirs] as $url) {
        $this->postJson("{$url}/balance-link")->assertNotFound();
        $this->postJson("{$url}/balance-paid", ['amount' => 1000, 'method' => 'cash'])->assertNotFound();
        $this->deleteJson("{$url}/balance-paid/{$cash->publicId()}")->assertNotFound();
        $this->postJson("{$url}/waive-balance", ['reason' => 'x'])->assertNotFound();
        $this->getJson($url)->assertNotFound();
    }
    $this->getJson("{$api}?payment=balance")->assertOk()->assertJsonPath('data', [])->assertJsonPath('counts.balance', 0);
    $this->getJson("/api/w/{$mine->publicId()}/bookings/metrics")->assertOk()->assertJsonPath('payments.collected', '0.00')->assertJsonPath('payments.due', '0.00');
    $this->getJson("/api/w/{$mine->publicId()}/payments/links?state=all")->assertOk()->assertJsonPath('data', []);

    // Ni por la ficha de la persona, ni en lo que se le manda a un webhook mío (0.82.0).
    $this->getJson("/api/w/{$mine->publicId()}/services/contacts/{$this->ana->publicId()}")->assertNotFound();
    expect(AppointmentMoney::webhook($mine->id, $a->id))->toBe([])->and(AppointmentMoney::webhook($this->ws->id, $a->id)['balance_due'])->toBe('36000.00');

    // Un trabajo con mi espacio de trabajo y su cita no hace nada.
    ApplyBalancePayment::dispatch($mine->id, $a->id, $link->id);
    expect(balanceOf($a))->toBe(balanceIs('36000.00', '20000.00'))
        ->and(app(MoneyGenerated::class)->forWorkspace($mine, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay())['store_total'])->toBe('0.00')
        ->and(bookingIn($mine, fn () => PaymentLink::query()->count()))->toBe(0);
});

it('un negocio no anota la devolución de la cita de otro', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    balanceCash($this, $a, '20000');
    $this->actingAs($this->owner)->postJson("{$this->base}/appointments/{$a->publicId()}/cancel")->assertOk()->assertJsonPath('payment_status', 'refund_due');
    $payments = fn (): array => bookingIn($this->ws, fn () => PaymentLink::query()->orderBy('id')->get()->map(fn (PaymentLink $l) => [$l->status, $l->paid_amount, $l->refunded_amount])->all());
    $before = $payments();
    $me = $this->userWith2fa();
    $mine = $this->workspaceFor($me, 'Mi negocio');

    $this->actingAs($me);
    foreach ([$mine, $this->ws] as $ws) {
        foreach ([[], ['amount' => 10000], ['amount' => 10000, 'expected' => '44000.00'], ['keep' => true]] as $body) {
            $this->postJson("/api/w/{$ws->publicId()}/bookings/appointments/{$a->publicId()}/refunded", $body)->assertNotFound();
        }
    }
    // Ni la clase que lo hace, si le llegara la cita de otro negocio.
    bookingIn($mine, fn () => app(RefundAppointment::class)->handle($mine, $a->replicate()->forceFill(['id' => $a->id]), '10000.00', null, false, $me->id));

    expect(bookingIn($this->ws, fn () => $a->refresh()->payment_status))->toBe('refund_due')->and($a->refunded_amount)->toBeNull()->and($payments())->toBe($before);
});

it('un negocio no acuerda cuánto se devuelve de la cita de otro ni lo ve en sus cobros', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    balanceCash($this, $a, '20000');
    $me = $this->userWith2fa();
    $mine = $this->workspaceFor($me, 'Mi negocio');
    $part = ['refund' => true, 'refund_amount' => 30000, 'expected' => '44000.00'];

    $this->actingAs($me);
    foreach ([$mine, $this->ws] as $ws) {
        $this->postJson("/api/w/{$ws->publicId()}/bookings/appointments/{$a->publicId()}/cancel", $part)->assertNotFound();
    }
    // Ni la clase que lo hace, si le llegara la cita de otro negocio.
    try {
        bookingIn($mine, fn () => app(ChangeAppointment::class)->cancel($mine, $a->replicate()->forceFill(['id' => $a->id]), 'staff', refund: true, part: '30000'));
    } catch (InvalidArgumentException) {
        // tampoco la encuentra
    }
    expect(bookingIn($this->ws, fn () => $a->refresh()->status))->toBe('confirmed')->and($a->payment_status)->toBe('paid')->and($a->refund_agreed)->toBeNull();

    $this->actingAs($this->owner)->postJson("{$this->base}/appointments/{$a->publicId()}/cancel", $part)->assertOk()->assertJsonPath('payment_status', 'refund_due');
    expect(bookingIn($this->ws, fn () => array_values(RefundPolicy::agreedByPayment())))->toEqualCanonicalizing(['20000.00', '10000.00'])
        ->and(bookingIn($mine, fn () => RefundPolicy::agreedByPayment()))->toBe([]);
    $this->actingAs($me)->getJson("/api/w/{$mine->publicId()}/payments/links?state=refund_due")->assertOk()->assertJsonPath('data', [])->assertJsonPath('totals.refund_due.count', 0);
});
