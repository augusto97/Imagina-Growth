<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Support\AuditEntryPresenter;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/BalanceFixtures.php';

/*
 * «Ya la devolví» de una cita cancelada, con cuánto se devolvió (0.85.0, docs/diseno/anticipos-citas.md §5.4): todo o una parte. Lo que se
 * queda el negocio, una penalidad, sigue contando como venta; lo devuelto se descuenta una sola vez, lo anote quien lo anote y avise
 * cuando avise la pasarela. Aquí nunca se le pide a la pasarela que devuelva: eso lo hace una persona. Ayudas con el prefijo `penalty`.
 */

/** Una cita de $80.000 pagada completa (pago 9001) que canceló el negocio: queda «por devolver». */
function penaltyFull($test, array $request = []): Appointment
{
    balanceSetup($test, ['deposit_type' => 'full', 'deposit_value' => null]);

    return penaltyCancel($test, balanceBooked($test, request: $request));
}

/** La misma, en tres pagos: el anticipo de $24.000 (9001), $20.000 en el negocio y $36.000 con el enlace (9002). */
function penaltySplit($test, array $request = []): Appointment
{
    balanceSetup($test);
    $a = balanceBooked($test, request: $request);
    $test->travel(1)->minutes();
    balanceCash($test, $a, '20000');
    $test->travel(1)->minutes();
    paidPay($test, balanceLink($test, $a), '9002');

    return penaltyCancel($test, $a);
}

function penaltyCancel($test, Appointment $a): Appointment
{
    $test->actingAs($test->owner)->postJson("{$test->base}/appointments/{$a->publicId()}/cancel")->assertOk()->assertJsonPath('payment_status', 'refund_due');

    return $a->refresh();
}

/** «Ya la devolví», como lo pide el panel. */
function penaltyMark($test, Appointment $a, array $body = [], $user = null)
{
    return $test->actingAs($user ?? $test->owner)->postJson("{$test->base}/appointments/{$a->publicId()}/refunded", $body);
}

/** Lo devuelto de ese pago en Mercado Pago, en total, y su aviso. */
function penaltyNotice($test, string $id, float $total): void
{
    $test->mp->payments[$id]['transaction_amount_refunded'] = $total;
    if ($total >= $test->mp->payments[$id]['transaction_amount']) {
        $test->mp->payments[$id]['status'] = 'refunded';
    }
    paidNotify($test, $id)->assertOk();
}

/** @return array<string, array{0: string, 1: string|null, 2: string|null}> cada pago por su número: cómo está, lo que queda y lo devuelto a medias */
function penaltyPayments($test): array
{
    return bookingIn($test->ws, fn () => PaymentLink::query()->whereIn('status', ['paid', 'refunded'])->orderBy('paid_at')->orderBy('id')->get()
        ->mapWithKeys(fn (PaymentLink $l) => [$l->provider === PaymentLink::MANUAL ? 'aquí' : (string) $l->provider_payment_id => [$l->status, $l->paid_amount, $l->refunded_amount]])->all());
}

/** Lo que suman las ventas del negocio. */
function penaltySales($test): string
{
    return app(MoneyGenerated::class)->forWorkspace($test->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay())['store_total'];
}

/** @return list<array<string, mixed>> lo que quedó anotado cada vez que se marcó */
function penaltyAudits($test): array
{
    return bookingIn($test->ws, fn () => AuditLog::query()->where('action', 'appointment.refunded')->orderBy('id')->get()->map(fn (AuditLog $l) => ['user' => $l->user_id] + (array) $l->changes)->all());
}

/** @return array{0: string|null, 1: string, 2: string} en qué va el pago de la cita, lo que ya se le devolvió y lo que queda */
function penaltyOf($test, Appointment $a): array
{
    return bookingIn($test->ws, fn () => [$a->refresh()->payment_status, RefundPolicy::returned($a), RefundPolicy::pending($a)]);
}

function penaltyTold($test, Appointment $a): ?string
{
    return bookingIn($test->ws, fn () => RefundPolicy::told($a->refresh(), $test->service));
}

it('una parte: lo que se queda el negocio sigue contando como venta y todas las pantallas dicen lo mismo', function () {
    $this->useIngestInfrastructure();
    $a = penaltyFull($this);
    expect(penaltySales($this))->toBe('80000.00')->and(balanceLead($this)->value_ws)->toBe('80000.00');
    $calls = count($this->mp->calls);

    penaltyMark($this, $a, ['amount' => 60000])->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('payment_status', 'paid');

    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00'])->and($a->refunded_amount)->toBe('60000.00')
        ->and(penaltyPayments($this))->toBe(['9001' => ['paid', '20000.00', '60000.00']])
        ->and(penaltySales($this))->toBe('20000.00')->and(balanceLead($this)->value_ws)->toBe('20000.00')
        ->and(count($this->mp->calls))->toBe($calls); // el dinero lo devolvió una persona: a la pasarela no se le pide nada
    // Sale de «Por devolver» en la agenda y en «Cobros».
    $this->getJson("{$this->base}/appointments?payment=refund_due")->assertOk()->assertJsonPath('data', [])->assertJsonPath('counts.refund_due', 0);
    $links = "/api/w/{$this->ws->publicId()}/payments/links";
    $this->getJson("{$links}?state=refund_due")->assertOk()->assertJsonPath('data', [])->assertJsonPath('totals.refund_due.count', 0);
    $this->getJson("{$links}?state=paid")->assertOk()->assertJsonPath('totals.paid', ['count' => 1, 'amounts' => [['currency' => 'COP', 'amount' => '20000.00']]])
        ->assertJsonPath('data.0.paid_amount', '20000.00')->assertJsonPath('data.0.refunded_amount', '60000.00')->assertJsonPath('data.0.refund_due', false);
    $this->getJson("{$this->base}/metrics")->assertOk()->assertJsonPath('payments.collected', '20000.00')->assertJsonPath('payments.paid', 1);
});

it('queda anotado quién, cuánto devolvió y cuánto se quedó, y el chat lo dice', function () {
    balanceSetup($this, ['deposit_type' => 'full', 'deposit_value' => null]);
    $a = penaltyCancel($this, balanceBooked($this, request: ['conversation' => paidChat($this, $this->ana)]));
    penaltyMark($this, $a, ['amount' => 60000])->assertOk();

    expect(penaltyAudits($this))->toBe([['user' => $this->owner->id, 'amount' => '60000.00', 'currency' => 'COP', 'kept' => '20000.00']])
        ->and(AuditEntryPresenter::describe('appointment.refunded', ['amount' => '60000.00', 'currency' => 'COP', 'kept' => '20000.00'])['details'])
        ->toContain(['label' => 'Devuelto', 'value' => '$60.000'])->toContain(['label' => 'Se quedó el negocio', 'value' => '$20.000']);
    $line = bookingIn($this->ws, fn () => ConversationEvent::query()->where('kind', 'payment_link')->orderByDesc('id')->first()->data);
    expect($line)->toMatchArray(['status' => 'refunded', 'amount' => '60000.00', 'left' => '20000.00', 'currency' => 'COP']);
});

it('en el chat se lee por dónde se devolvió cada pago', function () {
    balanceSetup($this);
    $chat = paidChat($this, $this->ana);
    $a = balanceBooked($this, request: ['conversation' => $chat]);
    $this->travel(1)->minutes();
    balanceCash($this, $a, '56000');
    penaltyMark($this, penaltyCancel($this, $a), ['amount' => 60000])->assertOk();
    // «Se devolvió el pago de $56.000 … en el negocio» y «Se devolvieron $4.000 … en Mercado Pago: quedan cobrados $20.000», como los pinta la bandeja.
    $lines = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$chat->publicId()}")->assertOk()->json('events'))
        ->pluck('data')->where('status', 'refunded')->values()->map(fn (array $d) => [$d['provider'], $d['amount'], $d['left'] ?? null])->all();
    expect($lines)->toBe([['el negocio', '56000.00', null], ['Mercado Pago', '4000.00', '20000.00']]);
});

it('sin decir cuánto, o si es todo lo que pagó, es una devolución completa como siempre', function (array $body) {
    $a = penaltyFull($this);
    penaltyMark($this, $a, $body)->assertOk()->assertJsonPath('payment_status', 'refunded');
    expect(penaltyOf($this, $a))->toBe(['refunded', '80000.00', '0.00'])->and($a->refunded_amount)->toBeNull()
        ->and(penaltyPayments($this))->toBe(['9001' => ['refunded', '80000.00', null]])->and(penaltySales($this))->toBe('0.00')
        ->and(penaltyAudits($this))->toBe([['user' => $this->owner->id, 'amount' => '80000.00', 'currency' => 'COP']])
        ->and(penaltyTold($this, $a))->toBe('Te devolvimos $80.000.');
    penaltyMark($this, $a)->assertUnprocessable()->assertJsonPath('errors.status.0', 'Esa cita no tiene un pago por devolver.');
})->with(['sin el valor' => [[]], 'el valor completo' => [['amount' => 80000]], 'desde el panel' => [['expected' => '80000.00']]]);

it('con un anticipo: se queda con una parte y la cita no vuelve a deber nada', function () {
    balanceSetup($this);
    $a = penaltyCancel($this, balanceBooked($this));
    penaltyMark($this, $a, ['amount' => 10000])->assertOk()->assertJsonPath('payment_status', 'paid')
        ->assertJsonPath('balance', ['total' => '80000.00', 'reserved' => '24000.00', 'paid' => '14000.00', 'due' => '0.00', 'waived' => '0.00', 'refunded' => '10000.00', 'currency' => 'COP']);
    expect(penaltyPayments($this))->toBe(['9001' => ['paid', '14000.00', '10000.00']])->and(penaltySales($this))->toBe('14000.00')
        ->and(penaltyTold($this, $a))->toBe('Te devolvimos $10.000 de $24.000.');
});

it('con el saldo en dos pagos, sale primero del último y de último del que reservó', function (int $amount, array $payments, string $kept, ?string $part) {
    $a = penaltySplit($this);
    expect(penaltySales($this))->toBe('80000.00');
    penaltyMark($this, $a, ['amount' => $amount, 'expected' => '80000.00'])->assertOk()->assertJsonPath('payment_status', 'paid');
    expect(penaltyPayments($this))->toBe($payments)->and(penaltyOf($this, $a))->toBe(['paid', number_format($amount, 2, '.', ''), $kept])->and($a->refunded_amount)->toBe($part)
        ->and($a->balance_due)->toBe('0.00')->and(penaltySales($this))->toBe($kept)->and(balanceLead($this)->value_ws)->toBe($kept)
        ->and(penaltyAudits($this))->toBe([['user' => $this->owner->id, 'amount' => number_format($amount, 2, '.', ''), 'currency' => 'COP', 'kept' => $kept]]);
    // La revisión de cada minuto no encuentra nada que arreglar.
    $this->travel(5)->minutes();
    paidMinute($this);
    expect(penaltyPayments($this))->toBe($payments)->and(penaltyOf($this, $a)[2])->toBe($kept)->and(penaltyAudits($this))->toHaveCount(1);
})->with([
    'solo del último' => [10000, ['9001' => ['paid', '24000.00', null], 'aquí' => ['paid', '20000.00', null], '9002' => ['paid', '26000.00', '10000.00']], '70000.00', '10000.00'],
    'el último entero' => [36000, ['9001' => ['paid', '24000.00', null], 'aquí' => ['paid', '20000.00', null], '9002' => ['refunded', '36000.00', null]], '44000.00', null],
    'el último y algo del otro' => [40000, ['9001' => ['paid', '24000.00', null], 'aquí' => ['paid', '16000.00', '4000.00'], '9002' => ['refunded', '36000.00', null]], '40000.00', '4000.00'],
    'los dos y algo del anticipo' => [70000, ['9001' => ['paid', '10000.00', '14000.00'], 'aquí' => ['refunded', '20000.00', null], '9002' => ['refunded', '36000.00', null]], '10000.00', '14000.00'],
]);

it('si después le devuelve lo demás, se marca otra vez por lo que falta', function () {
    $a = penaltySplit($this);
    penaltyMark($this, $a, ['amount' => 40000])->assertOk();
    penaltyMark($this, $a, ['amount' => 30000, 'expected' => '40000.00'])->assertOk()->assertJsonPath('payment_status', 'paid');
    expect(penaltyOf($this, $a))->toBe(['paid', '70000.00', '10000.00'])->and(penaltySales($this))->toBe('10000.00')
        ->and(penaltyPayments($this)['9001'])->toBe(['paid', '10000.00', '14000.00']);
    penaltyMark($this, $a, ['expected' => '10000.00'])->assertOk()->assertJsonPath('payment_status', 'refunded');
    expect(penaltyOf($this, $a))->toBe(['refunded', '80000.00', '0.00'])->and(penaltySales($this))->toBe('0.00')
        ->and(penaltyPayments($this))->toBe(['9001' => ['refunded', '24000.00', null], 'aquí' => ['refunded', '20000.00', null], '9002' => ['refunded', '36000.00', null]])
        ->and(array_column(penaltyAudits($this), 'amount'))->toBe(['40000.00', '30000.00', '10000.00'])
        ->and(penaltyTold($this, $a))->toBe('Te devolvimos $80.000.');
});

it('la misma petición dos veces, o dos personas a la vez, no descuenta dos veces', function () {
    $a = penaltyFull($this);
    $body = ['amount' => 30000, 'expected' => '80000.00'];
    penaltyMark($this, $a, $body)->assertOk();
    penaltyMark($this, $a, $body)->assertOk()->assertJsonPath('payment_status', 'paid'); // doble toque
    penaltyMark($this, $a, ['amount' => 30000])->assertOk(); // sin decir lo que veía: es la misma
    expect(penaltyOf($this, $a))->toBe(['paid', '30000.00', '50000.00'])->and(penaltySales($this))->toBe('50000.00')->and(penaltyAudits($this))->toHaveCount(1);

    // Otra persona la tenía abierta desde antes y marca otra cosa: no se guarda y se le dice qué cambió.
    foreach ([['amount' => 60000, 'expected' => '80000.00'], ['expected' => '80000.00'], ['amount' => 60000]] as $stale) {
        penaltyMark($this, $a, $stale)->assertUnprocessable()->assertJsonPath('errors.status.0', 'Esta cita cambió mientras la mirabas: ya se le devolvieron $30.000 y quedan $50.000. Revísala antes de marcarla otra vez.');
    }
    expect(penaltyOf($this, $a))->toBe(['paid', '30000.00', '50000.00'])->and(penaltyAudits($this))->toHaveCount(1);
    // Con lo que hay ahora, sí: devolvió otros $30.000.
    penaltyMark($this, $a, ['amount' => 30000, 'expected' => '50000.00'])->assertOk();
    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00'])->and(penaltyAudits($this))->toHaveCount(2);

    // Dos personas marcan «todo» a la vez: la segunda ya lo encuentra hecho.
    penaltyMark($this, $a, ['expected' => '20000.00'])->assertOk()->assertJsonPath('payment_status', 'refunded');
    penaltyMark($this, $a, ['expected' => '20000.00'])->assertOk()->assertJsonPath('payment_status', 'refunded');
    expect(penaltyAudits($this))->toHaveCount(3)->and(penaltySales($this))->toBe('0.00');
});

it('si alguien más la está cambiando, espera; y si no termina, lo dice y no guarda nada', function () {
    $a = penaltyFull($this);
    $busy = Cache::lock('igr:booking:hold:'.$a->id, 150);
    expect($busy->get())->toBeTrue();
    penaltyMark($this, $a, ['amount' => 60000])->assertUnprocessable()->assertJsonValidationErrorFor('status');
    expect(penaltyOf($this, $a))->toBe(['refund_due', '0.00', '80000.00'])->and(penaltyPayments($this))->toBe(['9001' => ['paid', '80000.00', null]]);
    $busy->release();
    // El candado del cobro lo tiene el aviso de la pasarela: si falla a mitad de camino, nada queda a medias.
    $split = Cache::lock(RedisKey::for($this->ws->id, 'paylink:'.$a->payment_link_id), 150);
    expect($split->get())->toBeTrue();
    penaltyMark($this, $a, ['amount' => 60000])->assertUnprocessable()->assertJsonValidationErrorFor('status');
    $split->release();
    expect(penaltyOf($this, $a))->toBe(['refund_due', '0.00', '80000.00'])->and(penaltyAudits($this))->toBe([]);
    penaltyMark($this, $a, ['amount' => 60000])->assertOk();
    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00']);
});

it('el aviso de la pasarela que llega después con esa misma devolución no la descuenta otra vez', function () {
    $a = penaltyFull($this);
    penaltyMark($this, $a, ['amount' => 60000])->assertOk();
    penaltyNotice($this, '9001', 60000);
    paidNotify($this)->assertOk(); // Mercado Pago lo manda dos veces
    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00'])->and(penaltySales($this))->toBe('20000.00')->and(penaltyAudits($this))->toHaveCount(1)
        ->and(balanceNotices($this, 'payment.refunded'))->toBe([]);

    // Después devuelven el resto en Mercado Pago: la cita queda devuelta sola.
    penaltyNotice($this, '9001', 80000);
    expect(penaltyOf($this, $a))->toBe(['refunded', '80000.00', '0.00'])->and(penaltySales($this))->toBe('0.00')->and(penaltyPayments($this))->toBe(['9001' => ['refunded', '80000.00', null]]);
});

it('con varios pagos, los avisos de cada uno tampoco descuentan otra vez', function () {
    $a = penaltySplit($this);
    penaltyMark($this, $a, ['amount' => 70000])->assertOk(); // 36.000 (9002), 20.000 en el negocio y 14.000 del anticipo (9001)
    penaltyNotice($this, '9002', 36000);
    penaltyNotice($this, '9001', 14000);
    expect(penaltyOf($this, $a))->toBe(['paid', '70000.00', '10000.00'])->and(penaltySales($this))->toBe('10000.00')->and(balanceLead($this)->value_ws)->toBe('10000.00')
        ->and(penaltyAudits($this))->toHaveCount(1);
});

it('si la pasarela avisó antes, lo anotado no se repite y la cita se cierra', function () {
    $a = penaltyFull($this);
    penaltyNotice($this, '9001', 60000);
    expect(penaltyOf($this, $a))->toBe(['refund_due', '60000.00', '20000.00'])->and(penaltySales($this))->toBe('20000.00');

    // La persona tenía la cita abierta desde antes del aviso y anota esos mismos $60.000.
    penaltyMark($this, $a, ['amount' => 60000, 'expected' => '80000.00'])->assertOk()->assertJsonPath('payment_status', 'paid');
    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00'])->and(penaltySales($this))->toBe('20000.00')->and(penaltyPayments($this))->toBe(['9001' => ['paid', '20000.00', '60000.00']])
        ->and(penaltyAudits($this))->toBe([['user' => $this->owner->id, 'amount' => '60000.00', 'currency' => 'COP', 'kept' => '20000.00']]);
});

it('«No le devuelvo más»: con una parte ya devuelta, la cita se cierra con lo que se queda el negocio', function () {
    $a = penaltyFull($this);
    // Sin haberle devuelto nada, no: la cita sigue por devolver.
    penaltyMark($this, $a, ['keep' => true])->assertUnprocessable()->assertJsonPath('errors.status.0', 'Todavía no se le ha devuelto nada: anota cuánto le devolviste.');
    penaltyNotice($this, '9001', 60000);
    penaltyMark($this, $a, ['keep' => true, 'expected' => '80000.00'])->assertUnprocessable(); // no había visto el aviso
    expect(penaltyOf($this, $a)[0])->toBe('refund_due');

    penaltyMark($this, $a, ['keep' => true, 'expected' => '20000.00'])->assertOk()->assertJsonPath('payment_status', 'paid');
    penaltyMark($this, $a, ['keep' => true, 'expected' => '20000.00'])->assertOk(); // doble toque
    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00'])->and(penaltySales($this))->toBe('20000.00')
        ->and(penaltyAudits($this))->toBe([['user' => $this->owner->id, 'amount' => '60000.00', 'currency' => 'COP', 'kept' => '20000.00']])
        ->and($this->getJson("{$this->base}/appointments?payment=refund_due")->json('counts.refund_due'))->toBe(0);
});

it('la pasarela ya devolvió el anticipo y el negocio se queda con una parte del saldo', function () {
    $a = penaltySplit($this);
    penaltyNotice($this, '9001', 24000);
    expect(penaltyOf($this, $a))->toBe(['refund_due', '24000.00', '56000.00']);
    penaltyMark($this, $a, ['amount' => 40000, 'expected' => '56000.00'])->assertOk()->assertJsonPath('payment_status', 'refunded');
    expect(penaltyOf($this, $a))->toBe(['refunded', '64000.00', '16000.00'])->and(penaltySales($this))->toBe('16000.00')
        ->and(penaltyTold($this, $a))->toBe('Te devolvimos $64.000 de $80.000.')
        ->and($this->getJson("{$this->base}/appointments?payment=refund_due")->json('counts.refund_due'))->toBe(0);
    // Y si después se lo devuelve, también.
    penaltyMark($this, $a, ['expected' => '16000.00'])->assertOk();
    expect(penaltyOf($this, $a))->toBe(['refunded', '80000.00', '0.00'])->and(penaltySales($this))->toBe('0.00');
});

it('un aviso que la agenda todavía no ha anotado también cuenta', function () {
    $a = penaltyFull($this);
    // El cobro ya bajó, pero el trabajo que pone la cita al día sigue en la cola.
    DB::table('payment_links')->where('id', $a->payment_link_id)->update(['paid_amount' => '50000.00', 'refunded_amount' => '30000.00']);
    penaltyMark($this, $a, ['expected' => '80000.00'])->assertUnprocessable()->assertJsonValidationErrorFor('status');
    penaltyMark($this, $a, ['amount' => 30000, 'expected' => '80000.00'])->assertOk();
    expect(penaltyOf($this, $a))->toBe(['paid', '30000.00', '50000.00'])->and(penaltyPayments($this))->toBe(['9001' => ['paid', '50000.00', '30000.00']]);
});

it('un valor que no puede ser no guarda nada y dice por qué', function (mixed $amount, string $says) {
    $a = penaltyFull($this);
    penaltyMark($this, $a, ['amount' => $amount])->assertUnprocessable()->assertJsonPath('errors.amount.0', $says);
    expect(penaltyOf($this, $a))->toBe(['refund_due', '0.00', '80000.00'])->and(penaltySales($this))->toBe('80000.00')->and(penaltyAudits($this))->toBe([]);
})->with([
    'cero' => [0, 'Escribe cuánto le devolviste: un valor mayor que cero.'],
    'casi cero' => ['0.001', 'Escribe cuánto le devolviste: un valor mayor que cero.'],
    'negativo' => [-5, 'Escribe cuánto le devolviste: un valor mayor que cero.'],
    'vacío' => ['', 'Escribe cuánto le devolviste: un valor mayor que cero.'],
    'nulo' => [null, 'Escribe cuánto le devolviste: un valor mayor que cero.'],
    'letras' => ['mil', 'Escribe cuánto le devolviste: un valor mayor que cero.'],
    'más de lo que pagó' => [80001, 'Lo más que puedes anotar es $80.000: es lo que queda de lo que pagó.'],
]);

it('es de quien administra, y una cita que sigue en pie se cancela primero', function () {
    balanceSetup($this, ['deposit_type' => 'full', 'deposit_value' => null]);
    $a = balanceBooked($this);
    penaltyMark($this, $a, ['amount' => 60000])->assertUnprocessable()->assertJsonPath('errors.status.0', 'Primero cancela la cita.');
    penaltyCancel($this, $a);
    foreach ([$this->marketing, $this->addMember($this->ws, WorkspaceRole::Agent), $this->addMember($this->ws, WorkspaceRole::Viewer)] as $user) {
        penaltyMark($this, $a, ['amount' => 60000], $user)->assertForbidden();
    }
    expect(penaltyOf($this, $a)[0])->toBe('refund_due');
    penaltyMark($this, $a, ['amount' => 60000], $this->addMember($this->ws, WorkspaceRole::Admin, twoFactor: true))->assertOk();
});

it('una cita que ya se cumplió no vuelve a deber lo que se le devolvió', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    balanceCash($this, $a, '56000');
    bookingIn($this->ws, fn () => $a->refresh()->forceFill(['status' => 'completed'])->save());
    penaltyMark($this, $a, ['amount' => 60000])->assertOk()->assertJsonPath('payment_status', 'paid')->assertJsonPath('balance.due', '0.00');
    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00'])->and(penaltySales($this))->toBe('20000.00');
    paidMinute($this);
    expect($a->refresh()->balance_due)->toBe('0.00');
});

it('un pago que trajo de más: primero se devuelve lo que sobra, y después se anota lo de la cita', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    balanceCash($this, $a, '30000');
    $this->travel(1)->minutes();
    paidPay($this, $link, '9002'); // llegaron 56.000 y solo debía 26.000: sobran 30.000
    penaltyCancel($this, $a);
    penaltyMark($this, $a, ['amount' => 10000, 'expected' => '80000.00'])->assertUnprocessable()
        ->assertJsonPath('errors.status.0', 'Uno de sus pagos llegó con $30.000 de más, que se devuelven aparte. Devuélveselos, márcalo como revisado en «Cobros» y vuelve a anotar lo de la cita.');
    expect(penaltyOf($this, $a))->toBe(['refund_due', '0.00', '80000.00'])->and(penaltySales($this))->toBe('80000.00');

    $this->postJson("/api/w/{$this->ws->publicId()}/payments/links/{$link->publicId()}/reviewed")->assertOk();
    penaltyMark($this, $a, ['amount' => 10000, 'expected' => '80000.00'])->assertOk();
    expect(penaltyOf($this, $a))->toBe(['paid', '10000.00', '70000.00'])->and(penaltySales($this))->toBe('70000.00')->and(penaltyPayments($this)['9002'])->toBe(['paid', '16000.00', '10000.00']);
});

it('la ficha dice cuánto se puede anotar y de qué pagos sale, y solo cuando se puede', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    $url = "{$this->base}/appointments/{$a->publicId()}";
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('returnable', null);
    $this->travel(1)->minutes();
    paidPay($this, balanceLink($this, $a), '9002');
    penaltyCancel($this, $a);
    $row = $this->getJson($url)->assertOk()->json('returnable');
    expect(array_diff_key($row, ['payments' => 1]))->toBe(['total' => '80000.00', 'returned' => '0.00', 'left' => '80000.00', 'currency' => 'COP'])
        ->and(array_map(fn (array $p) => [$p['kind'], $p['amount'], $p['payment_id'], $p['provider']], $row['payments']))->toBe([['balance', '56000.00', '9002', 'Mercado Pago'], ['deposit', '24000.00', '9001', 'Mercado Pago']]);

    penaltyMark($this, $a, ['amount' => 60000, 'expected' => $row['left']])->assertOk();
    $row = $this->getJson($url)->assertOk()->assertJsonPath('refund', null)->json('returnable');
    expect(array_diff_key($row, ['payments' => 1]))->toBe(['total' => '80000.00', 'returned' => '60000.00', 'left' => '20000.00', 'currency' => 'COP'])
        ->and(array_column($row['payments'], 'amount'))->toBe(['20000.00']);
    penaltyMark($this, $a, ['expected' => $row['left']])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('returnable', null)->assertJsonPath('payment_status', 'refunded');
});

it('el cliente ve en su página cuánto se le devolvió', function () {
    $a = penaltyFull($this);
    $site = DB::table('sites')->where('workspace_id', $this->ws->id)->value('public_key');
    $page = "/p/{$site}/cita/{$a->manage_token}";
    $this->get($page)->assertOk()->assertSee('Te devolvemos $80.000');
    penaltyMark($this, $a, ['amount' => 60000])->assertOk();
    $this->get($page)->assertOk()->assertSee('Te devolvimos $60.000 COP de $80.000 COP')->assertDontSee('Pagaste')->assertDontSee('no se devuelve');
    $this->get("{$page}?ok=cancelada")->assertOk()->assertSee('Te devolvimos $60.000 de $80.000')->assertDontSee('no se devuelve');
    expect(penaltyTold($this, $a))->toBe('Te devolvimos $60.000 de $80.000.');
    penaltyMark($this, $a)->assertOk();
    $this->get($page)->assertOk()->assertSee('Te devolvimos $80.000 COP')->assertDontSee('COP de $');
});

it('mientras el negocio no la cierra, su página dice lo que ya salió y lo que falta', function () {
    $a = penaltyFull($this);
    penaltyNotice($this, '9001', 60000);
    $page = '/p/'.DB::table('sites')->where('workspace_id', $this->ws->id)->value('public_key')."/cita/{$a->manage_token}";
    $this->get($page)->assertOk()->assertSee('Ya te devolvimos $60.000 COP')->assertSee('Te devolvemos $20.000 COP');
    penaltyMark($this, $a, ['keep' => true])->assertOk();
    $this->get($page)->assertOk()->assertSee('Te devolvimos $60.000 COP de $80.000 COP')->assertDontSee('Te devolvemos')->assertDontSee('Ya te devolvimos');
});
