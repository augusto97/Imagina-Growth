<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Balance\ApplyBalancePayment;
use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Balance\RecordBalancePayment;
use App\Domain\Bookings\Balance\WaiveBalance;
use App\Domain\Bookings\Exceptions\BalanceNotPayable;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Holds\AgendaLock;
use App\Domain\Bookings\Holds\PlacePaidHold;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Notices\Jobs\NotifyAppointmentTeam;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/BalanceFixtures.php';

/*
 * Reservar con un anticipo y cobrar el resto (0.82.0, docs/diseno/anticipos-citas.md §5 y §8): cada peso cuenta una vez, el saldo
 * siempre sale de los pagos y nada se pierde aunque se repita, llegue tarde o entre dos a la vez.
 */

beforeEach(function () {
    balanceSetup($this);
    $this->cancel = fn (Appointment $a, string $by = 'staff', ?bool $refund = null) => bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, $a, $by, refund: $refund));
    $this->waive = fn (Appointment $a) => bookingIn($this->ws, fn () => app(WaiveBalance::class)->handle($this->ws, $a, 'Cliente de siempre', $this->owner->id));
    $this->undo = fn (Appointment $a, PaymentLink $l) => bookingIn($this->ws, fn () => app(RecordBalancePayment::class)->undo($this->ws, $a, $l, $this->marketing->id));
    $this->pending = fn (Appointment $a): string => bookingIn($this->ws, fn () => RefundPolicy::pending($a->refresh()));
    $this->money = fn (): string => app(MoneyGenerated::class)->forWorkspace($this->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay())['store_total'];
});

it('reserva pagando el anticipo: el enlace cobra una parte y la cita nace con lo que vale y lo que falta', function () {
    $held = paidBook($this, $this->ana, $this->at);
    expect($held->hold->only(['price', 'total', 'currency']))->toBe(['price' => '24000.00', 'total' => '80000.00', 'currency' => 'COP'])
        ->and($held->link->only(['kind', 'amount', 'concept']))->toBe(['kind' => 'deposit', 'amount' => '24000.00', 'concept' => 'Anticipo · Soporte por horas']);
    paidPay($this, $held->link);
    $a = paidAppointments($this)[0];
    expect(balanceOf($a))->toBe(balanceIs('56000.00', '0.00'))->and((float) balanceLead($this)->value_ws)->toBe(24000.0)->and(($this->money)())->toBe('24000.00');
    $event = $this->chRows($this->ws, "SELECT toString(properties.price) AS price, toString(properties.total) AS total, toString(properties.balance_due) AS due FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'appointment.booked'");
    expect($event)->toBe([['price' => '24000.00', 'total' => '80000.00', 'due' => '56000.00']])
        ->and(bookingIn($this->ws, fn () => NotifyAppointmentTeam::notice($this->ws, $a, 'booked', 'system', null)->body))->toContain('Pagó $24.000 y faltan $56.000.');
});

it('sin anticipo todo sigue igual: ni total, ni saldo, ni nada que cobrar', function () {
    $this->service->forceFill(['deposit_type' => 'full', 'deposit_value' => null])->save();
    $a = balanceBooked($this);
    expect(balanceOf($a))->toBe(['status' => 'confirmed', 'payment_status' => 'paid', 'price' => '80000.00', 'total' => null, 'balance_due' => '0.00', 'balance_paid' => '0.00'])
        ->and($this->mp->calls[0]['body']['items'][0]['title'])->toBe('Soporte por horas');
    expect(fn () => balanceLink($this, $a))->toThrow(BalanceNotPayable::class)->and(fn () => balanceCash($this, $a, '1000'))->toThrow(BalanceNotPayable::class);
});

it('lo que vale se conserva al mover la hora apartada, al pagar tarde, al elegir otra hora y al reprogramar', function () {
    $held = paidBook($this, $this->ana, $this->at);
    $moved = paidBook($this, $this->ana, $this->at->addHour());
    // Suben el precio mientras paga: lo que se le dijo es lo que vale.
    $this->service->forceFill(['price' => '100000'])->save();
    expect($moved->hold->id)->toBe($held->hold->id)->and($moved->hold->only(['price', 'total']))->toBe(['price' => '24000.00', 'total' => '80000.00']);
    // Paga cuando la hora ya es de otro: queda sin hora y elige una nueva.
    $this->travel(36)->minutes();
    paidMinute($this);
    $luis = bookingContact($this->ws, ['first_name' => 'Luis', 'last_name' => 'Mora', 'email' => 'luis@example.com', 'phone' => '+573007654321']);
    paidBook($this, $luis, $this->at->addHour());
    paidPay($this, $held->link);
    expect(paidHoldOf($this, $held->hold->id)->only(['status', 'total']))->toBe(['status' => 'unplaced', 'total' => '80000.00']);
    $a = bookingIn($this->ws, fn () => app(PlacePaidHold::class)->handle($this->ws, BookingHold::query()->findOrFail($held->hold->id), $this->at));
    expect(balanceOf($a))->toBe(balanceIs('56000.00', '0.00'));

    $link = balanceLink($this, $a);
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->reschedule($this->ws, $a->refresh(), $this->at->addDay(), 'staff'));
    expect(balanceOf($a))->toBe(balanceIs('56000.00', '0.00'))->and(balanceLink($this, $a)->id)->toBe($link->id);
});

it('si el precio cambió, elegir otra hora la aparta con lo nuevo, aunque el anticipo sea igual', function () {
    $this->service->forceFill(['deposit_type' => 'fixed', 'deposit_value' => '20000'])->save();
    $first = paidBook($this, $this->ana, $this->at);
    $this->service->forceFill(['price' => '100000'])->save();
    $second = paidBook($this, $this->ana, $this->at->addHour());
    expect($second->hold->id)->not->toBe($first->hold->id)->and($second->hold->only(['price', 'total']))->toBe(['price' => '20000.00', 'total' => '100000.00'])
        ->and($second->link->id)->not->toBe($first->link->id);
});

it('si pagó más que el anticipo de la hora que terminó tomando, eso también cuenta y no se le vuelve a pedir', function () {
    $this->service->forceFill(['deposit_type' => 'full', 'deposit_value' => null])->save();
    $first = paidBook($this, $this->ana, $this->at);
    $this->travel(25)->minutes();
    $this->service->forceFill(['deposit_type' => 'percent', 'deposit_value' => '30'])->save();
    $second = paidBook($this, $this->ana, $this->at->addHour());
    paidPay($this, $first->link); // $80.000 por la hora de antes
    $a = paidAppointments($this)[0];
    expect($a->id)->toBe($second->hold->id)->and($a->only(['price', 'total', 'balance_due']))->toBe(['price' => '80000.00', 'total' => '80000.00', 'balance_due' => '0.00']);
});

it('cobra lo que falta con un solo enlace; pagarlo deja la cita al día y la venta en el mismo lead', function () {
    config(['app.url' => 'https://growth.example.test']);
    $a = balanceBooked($this, request: ['conversation' => paidChat($this, $this->ana)]);
    $link = balanceLink($this, $a);
    expect($link->only(['kind', 'amount', 'balance_for', 'booking_id', 'created_via', 'concept']))->toBe(['kind' => 'balance', 'amount' => '56000.00', 'balance_for' => $a->id, 'booking_id' => null, 'created_via' => 'booking', 'concept' => 'Saldo · Soporte por horas'])
        ->and(balanceLink($this, $a)->id)->toBe($link->id)->and($this->mp->created())->toBe(2)
        ->and(collect($this->mp->calls)->where('path', '/checkout/preferences')->last()['body']['back_urls']['success'])->toEndWith('/cita/'.$a->manage_token);

    paidPay($this, $link, '9002');
    paidNotify($this, '9002')->assertOk();
    $lead = balanceLead($this);
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'))->and($link->refresh()->only(['status', 'counts_in', 'lead_id', 'received_amount']))->toBe(['status' => 'paid', 'counts_in' => 'lead', 'lead_id' => $lead->id, 'received_amount' => null])
        ->and((float) $lead->value_ws)->toBe(80000.0)->and(($this->money)())->toBe('80000.00')
        ->and(paidAppointments($this))->toHaveCount(1)->and(paidAudits($this, 'payments.duplicate'))->toBe([])
        ->and(fn () => balanceLink($this, $a))->toThrow(BalanceNotPayable::class);
    // El chat la vendió una vez: el anticipo y su saldo son la misma venta.
    $chats = app(MoneyGenerated::class)->fromConversations($this->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay());
    expect($chats['ai'])->toBe(['revenue' => '80000.00', 'orders' => 1])->and($chats['team']['orders'])->toBe(0);
    $event = $this->chRows($this->ws, "SELECT toString(properties.kind) AS kind, toString(properties.amount) AS amount FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'payment_link.paid' AND properties.kind = 'balance'");
    expect($event)->toBe([['kind' => 'balance', 'amount' => '56000.00']]);
});

it('pagado en el negocio, todo o por partes: cierra el enlace que ya no cobra lo que falta y el siguiente cobra lo justo', function () {
    $a = balanceBooked($this);
    $first = balanceLink($this, $a);
    $cash = balanceCash($this, $a, '20000');
    expect($cash->only(['provider', 'status', 'kind', 'counts_in', 'payment_method', 'url', 'payment_account_id']))->toBe(['provider' => 'manual', 'status' => 'paid', 'kind' => 'balance', 'counts_in' => 'lead', 'payment_method' => 'cash', 'url' => null, 'payment_account_id' => null])
        ->and(balanceOf($a))->toBe(balanceIs('36000.00', '20000.00'))->and((float) balanceLead($this)->value_ws)->toBe(44000.0)
        ->and($first->refresh()->expires_at->isFuture())->toBeFalse()->and($this->mp->closed())->toContain($first->external_id);
    // Sale como cualquier cobro pagado; al cliente no se le escribe: está ahí.
    $event = $this->chRows($this->ws, "SELECT toString(properties.provider) AS provider, toString(properties.payment_method) AS method, toString(properties.amount) AS amount FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'payment_link.paid' AND properties.kind = 'balance'");
    expect($event)->toBe([['provider' => 'manual', 'method' => 'cash', 'amount' => '20000.00']])->and(balanceNotices($this, 'payment.'))->toBe([]);
    $second = balanceLink($this, $a);
    expect($second->id)->not->toBe($first->id)->and($second->amount)->toBe('36000.00');
    paidPay($this, $second, '9002');
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'))->and(($this->money)())->toBe('80000.00')->and((float) balanceLead($this)->value_ws)->toBe(80000.0)
        ->and(paidAudits($this, 'appointment.balance'))->toBe(['appointment.balance_link', 'appointment.balance_paid', 'appointment.balance_link']);
});

it('un pago en el negocio no pasa de lo que falta, el mismo formulario no se registra dos veces y repetir la cuenta no la cambia', function () {
    $a = balanceBooked($this);
    expect(fn () => balanceCash($this, $a, '56001'))->toThrow(ValidationException::class);
    $id = '6f1c1c1e-5d0b-4d56-9a41-111111111111';
    $first = balanceCash($this, $a, '20000', $id);
    expect(balanceCash($this, $a, '20000', $id)->id)->toBe($first->id)->and(balanceOf($a))->toBe(balanceIs('36000.00', '20000.00'));
    // Otra persona registra lo mismo con su propio formulario: es otro pago, y el siguiente ya no cabe.
    balanceCash($this, $a, '36000');
    expect(fn () => balanceCash($this, $a, '36000'))->toThrow(BalanceNotPayable::class);
    foreach (range(1, 3) as $i) {
        ApplyBalancePayment::dispatch($this->ws->id, $a->id);
    }
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'))->and((float) balanceLead($this)->value_ws)->toBe(80000.0)->and(paidAudits($this, 'appointment.balance_paid'))->toHaveCount(2);
});

it('dos personas a la vez: una espera a la otra, y si no termina a tiempo se le dice', function () {
    $a = balanceBooked($this);
    AgendaLock::hold($a->id, function () use ($a) {
        expect(fn () => balanceCash($this, $a, '56000'))->toThrow(BookingBusy::class)->and(fn () => balanceLink($this, $a))->toThrow(BookingBusy::class)
            ->and(fn () => ($this->waive)($a))->toThrow(BookingBusy::class);
    });
    expect(balanceOf($a))->toBe(balanceIs('56000.00', '0.00'))->and(DB::table('payment_links')->where('balance_for', $a->id)->count())->toBe(0);
});

it('el cliente paga el enlace justo cuando en el negocio lo están registrando: el pago ya se ve y no se registra otro', function () {
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    // El pago entró, pero la agenda todavía no hizo la cuenta.
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class, ApplyBalancePayment::class]);
    paidPay($this, $link, '9002');
    expect(balanceOf($a)['balance_due'])->toBe('56000.00')->and(fn () => balanceCash($this, $a, '56000'))->toThrow(BalanceNotPayable::class)
        ->and(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'))->and(($this->money)())->toBe('80000.00');
});

it('si pagan el enlace después de pagar en el negocio, sobra: no cuenta como venta y el equipo sabe qué devolver', function () {
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    balanceCash($this, $a, '56000');
    paidPay($this, $link, '9002');
    paidNotify($this, '9002')->assertOk();
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'))->and($link->refresh()->only(['status', 'counts_in', 'review_reason']))->toBe(['status' => 'paid', 'counts_in' => null, 'review_reason' => 'duplicate'])
        ->and(($this->money)())->toBe('80000.00')->and((float) balanceLead($this)->value_ws)->toBe(80000.0)->and(paidAudits($this, 'payments.duplicate'))->toHaveCount(1);
    $notes = array_values(array_filter(balanceNotices($this), fn (string $n) => str_contains($n, '9002')));
    expect($notes)->toHaveCount(1)->and($notes[0])->toContain('$56.000');

    // Era un error de quien lo registró: al deshacerlo, el pago del enlace pasa a ser el que cuenta.
    $cash = bookingIn($this->ws, fn () => PaymentLink::query()->where('provider', 'manual')->sole());
    ($this->undo)($a, $cash);
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'))->and($link->refresh()->only(['counts_in', 'review_reason', 'paid_amount']))->toBe(['counts_in' => 'lead', 'review_reason' => null, 'paid_amount' => '56000.00'])
        ->and(($this->money)())->toBe('80000.00')->and((float) balanceLead($this)->value_ws)->toBe(80000.0);
});

it('si el enlace viejo cobró de más, cuenta solo lo que faltaba y el resto queda por devolver', function () {
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    balanceCash($this, $a, '20000');
    paidPay($this, $link, '9002'); // $56.000 cuando faltaban $36.000
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'))
        ->and($link->refresh()->only(['counts_in', 'paid_amount', 'received_amount', 'review_reason']))->toBe(['counts_in' => 'lead', 'paid_amount' => '36000.00', 'received_amount' => '56000.00', 'review_reason' => 'duplicate'])
        ->and(($this->money)())->toBe('80000.00')->and((float) balanceLead($this)->value_ws)->toBe(80000.0);
    $notes = array_values(array_filter(balanceNotices($this), fn (string $n) => str_contains($n, '9002')));
    expect($notes)->toHaveCount(1)->and($notes[0])->toContain('$20.000');
});

it('deshacer un pago en el negocio vuelve a dejar lo que faltaba, una sola vez y sin contarlo', function () {
    $a = balanceBooked($this);
    $cash = balanceCash($this, $a, '56000');
    ($this->undo)($a, $cash);
    expect(balanceOf($a))->toBe(balanceIs('56000.00', '0.00'))->and($cash->refresh()->status)->toBe('cancelled')->and((float) balanceLead($this)->value_ws)->toBe(24000.0)
        ->and(balanceLead($this)->won_at)->not->toBeNull()->and(($this->money)())->toBe('24000.00')
        ->and(fn () => ($this->undo)($a, $cash))->toThrow(InvalidArgumentException::class, 'Ese pago ya se deshizo.')
        ->and(paidAudits($this, 'appointment.balance_undone'))->toHaveCount(1);
});

it('mientras un pago está en camino no crea otro enlace ni deja perdonar lo que falta', function () {
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    paidPay($this, $link, '9002', ['status' => 'in_process']);
    expect($link->refresh()->processing_at)->not->toBeNull()
        ->and(fn () => balanceLink($this, $a))->toThrow(BalanceNotPayable::class)->and(fn () => ($this->waive)($a))->toThrow(BalanceNotPayable::class)
        ->and($this->mp->created())->toBe(2);
    paidPay($this, $link, '9002');
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'));
});

it('no cobrar lo que falta: deja de deberse, cierra el enlace, no es una venta y sigue así aunque se repita la cuenta', function () {
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    balanceCash($this, $a, '20000');
    expect(($this->waive)($a))->toBe('36000.00')->and(balanceOf($a))->toBe(balanceIs('0.00', '20000.00'))->and($a->balance_waived)->toBe('36000.00');
    ApplyBalancePayment::dispatch($this->ws->id, $a->id);
    expect(balanceOf($a)['balance_due'])->toBe('0.00')->and(($this->money)())->toBe('44000.00')->and($link->refresh()->expires_at->isFuture())->toBeFalse()
        ->and(fn () => ($this->waive)($a))->toThrow(BalanceNotPayable::class)->and(paidAudits($this, 'appointment.balance_waived'))->toHaveCount(1);
});

it('una pasarela que cobra unos centavos menos deja la cita al día', function () {
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    paidPay($this, $link, '9002', ['transaction_amount' => 55999.99]);
    expect(balanceOf($a)['balance_due'])->toBe('0.00')->and($link->refresh()->only(['status', 'review_reason']))->toBe(['status' => 'paid', 'review_reason' => null]);
});

it('cancelar con todo pagado devuelve el anticipo y el saldo, cada uno por donde entró', function () {
    $a = balanceBooked($this);
    paidPay($this, balanceLink($this, $a), '9002');
    ($this->cancel)($a);
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00', 'refund_due', 'cancelled'))->and(($this->pending)($a))->toBe('80000.00')
        ->and(last($this->mailer->dispatched)->context['text'])->toContain('Te devolvemos $80.000');
    $body = bookingIn($this->ws, fn () => NotifyAppointmentTeam::notice($this->ws, $a, 'cancelled', 'staff', null)->body);
    expect($body)->toContain('$24.000')->toContain('9001')->toContain('$56.000')->toContain('9002');

    // La pasarela devuelve primero el anticipo: falta el saldo. Con el segundo, queda devuelta.
    $deposit = bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($a->payment_link_id));
    paidPay($this, $deposit, '9001', ['status' => 'refunded']);
    expect(balanceOf($a)['payment_status'])->toBe('refund_due')->and(($this->pending)($a))->toBe('56000.00');
    $balance = bookingIn($this->ws, fn () => PaymentLink::query()->where('balance_for', $a->id)->sole());
    paidPay($this, $balance, '9002', ['status' => 'refunded']);
    expect(balanceOf($a))->toBe(balanceIs('0.00', '0.00', 'refunded', 'cancelled'))->and(($this->pending)($a))->toBe('0.00')
        ->and(bookingIn($this->ws, fn () => RefundPolicy::returned($a)))->toBe('80000.00')->and(($this->money)())->toBe('0.00');
});

it('en el otro orden también: primero el saldo y después el anticipo', function () {
    $a = balanceBooked($this);
    paidPay($this, balanceLink($this, $a), '9002');
    ($this->cancel)($a);
    [$deposit, $balance] = bookingIn($this->ws, fn () => [PaymentLink::query()->findOrFail($a->payment_link_id), PaymentLink::query()->where('balance_for', $a->id)->sole()]);
    paidPay($this, $balance, '9002', ['status' => 'refunded']);
    expect(balanceOf($a))->toBe(balanceIs('0.00', '0.00', 'refund_due', 'cancelled'))->and(($this->pending)($a))->toBe('24000.00');
    paidPay($this, $deposit, '9001', ['status' => 'refunded']);
    expect(balanceOf($a)['payment_status'])->toBe('refunded')->and(paidAudits($this, 'appointment.refunded'))->toHaveCount(1);
});

it('cancelar debiendo el saldo cierra su enlace; si el pago venía en camino, no revive nada y queda por devolver', function () {
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    paidPay($this, $link, '9002', ['status' => 'in_process']);
    ($this->cancel)($a);
    expect(balanceOf($a))->toBe(balanceIs('0.00', '0.00', 'refund_due', 'cancelled'))->and(($this->pending)($a))->toBe('24000.00');
    paidPay($this, $link, '9002');
    expect(balanceOf($a))->toBe(balanceIs('0.00', '0.00', 'refund_due', 'cancelled'))->and($link->refresh()->only(['status', 'counts_in', 'review_reason']))->toBe(['status' => 'paid', 'counts_in' => null, 'review_reason' => 'duplicate'])
        ->and(array_filter(balanceNotices($this), fn (string $n) => str_contains($n, '9002')))->toHaveCount(1)->and(($this->pending)($a))->toBe('24000.00');
});

it('el cliente que cancela tarde no recibe devolución y ya no debe el saldo', function () {
    $a = balanceBooked($this, CarbonImmutable::parse('2027-01-04 16:00', 'America/Bogota'));
    ($this->cancel)($a, 'contact');
    expect(balanceOf($a))->toBe(balanceIs('0.00', '0.00', 'paid', 'cancelled'))->and(bookingIn($this->ws, fn () => BalanceBook::payable($a)))->toBeFalse()
        ->and(fn () => balanceLink($this, $a))->toThrow(BalanceNotPayable::class);
});

it('si no llegó no se le cobra lo que falta; si se cumplió, sigue por cobrar y puede pagar hasta 30 días después', function () {
    [$missed, $done] = [balanceBooked($this), balanceBooked($this, $this->at->addDay(), '9003')];
    $this->travelTo($this->at->addDays(2));
    bookingIn($this->ws, function () use ($missed, $done) {
        app(ChangeAppointment::class)->mark($this->ws, $missed, 'no_show');
        app(ChangeAppointment::class)->mark($this->ws, $done, 'completed');
    });
    expect(balanceOf($missed))->toBe(balanceIs('0.00', '0.00', 'paid', 'no_show'))->and(balanceOf($done))->toBe(balanceIs('56000.00', '0.00', 'paid', 'completed'))
        ->and(BalanceBook::payable($done))->toBeTrue();
    $this->travel(31)->days();
    expect(BalanceBook::payable($done))->toBeFalse(); // el equipo sí puede seguir cobrándola
    paidPay($this, balanceLink($this, $done), '9004');
    expect(balanceOf($done))->toBe(balanceIs('0.00', '56000.00', 'paid', 'completed'));
});

it('si la pasarela devuelve solo el saldo, la cita sigue en pie y vuelve a quedar por cobrar', function () {
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    paidPay($this, $link, '9002');
    paidPay($this, $link, '9002', ['status' => 'refunded']);
    paidNotify($this, '9002')->assertOk();
    expect(balanceOf($a))->toBe(balanceIs('56000.00', '0.00'))->and((float) balanceLead($this)->value_ws)->toBe(24000.0)->and(($this->money)())->toBe('24000.00')
        ->and(balanceLink($this, $a)->id)->not->toBe($link->id);
});

it('si devuelven el anticipo de una cita futura con el saldo pagado, se cancela y falta devolver el saldo; si ya pasó, lo del saldo se queda', function () {
    $future = balanceBooked($this);
    $cash = balanceCash($this, $future, '56000');
    paidPay($this, bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($future->payment_link_id)), '9001', ['status' => 'refunded']);
    expect(balanceOf($future))->toBe(balanceIs('0.00', '56000.00', 'refund_due', 'cancelled'))->and(($this->pending)($future))->toBe('56000.00');
    paidMinute($this); // la reparación no lo repite
    expect(paidAudits($this, 'appointment.refunded'))->toHaveCount(1);
    ($this->undo)($future, $cash);
    expect(balanceOf($future)['payment_status'])->toBe('refunded');

    $past = balanceBooked($this, $this->at->addHour(), '9005');
    balanceCash($this, $past, '56000');
    $this->travelTo($this->at->addDay());
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->mark($this->ws, $past, 'completed'));
    paidPay($this, bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($past->payment_link_id)), '9005', ['status' => 'charged_back']);
    expect(balanceOf($past))->toBe(balanceIs('0.00', '56000.00', 'refunded', 'completed'));
});

it('si la cuenta se cayó a la mitad, la tarea de cada minuto la termina', function () {
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class, ApplyBalancePayment::class]);
    paidPay($this, $link, '9002');
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class]);
    paidMinute($this);
    expect(balanceOf($a)['balance_due'])->toBe('56000.00'); // apenas entró: le toca al trabajo normal
    $this->travel(5)->minutes();
    paidMinute($this);
    expect(balanceOf($a))->toBe(balanceIs('0.00', '56000.00'));
});

it('quien ya tenía un lead abierto lo conserva: el anticipo y el saldo cuentan aparte, cada uno una vez', function () {
    $this->service->forceFill(['price' => '80000'])->save();
    $chat = paidChat($this, $this->ana);
    bookingIn($this->ws, fn () => app(LeadIntake::class)->capture(new LeadIntakeInput(workspaceId: $this->ws->id, contactId: $this->ana->id, origin: 'whatsapp', originRef: 'cnv_1', service: 'Página web nueva', value: '3500000')));
    $a = balanceBooked($this, request: ['identity' => 'team', 'channel' => 'inbox', 'conversation' => $chat, 'userId' => $this->marketing->id]);
    $link = balanceLink($this, $a);
    paidPay($this, $link, '9002');
    expect($link->refresh()->only(['counts_in', 'lead_id']))->toBe(['counts_in' => 'charge', 'lead_id' => null])->and(balanceLead($this)->won_at)->toBeNull()
        ->and((float) balanceLead($this)->value_ws)->toBe(3500000.0)->and(($this->money)())->toBe('80000.00');
    $chats = app(MoneyGenerated::class)->fromConversations($this->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay());
    expect($chats['team']['revenue'])->toBe('80000.00')->and($chats['ai']['orders'])->toBe(0);
});
