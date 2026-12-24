<?php

use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Notices\Jobs\NotifyAppointmentTeam;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Support\AuditEntryPresenter;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/RefundFixtures.php';

/*
 * «¿Le devuelves el pago?» al cancelar, con «Sí, una parte» (0.85.0, docs/diseno/anticipos-citas.md §5.4): lo que se acordó con la persona
 * queda guardado y desde ahí todo dice lo mismo, el mensaje que recibe, su página, el agente, «Por devolver» y «Cobros». Se cierra sola cuando
 * sale lo acordado, y lo que se queda el negocio sigue como venta. Una parte solo la decide el equipo.
 */

/** Lo que contesta el panel: le devuelve esa parte de los $80.000 que veía. */
function agreedPart(int|string $amount, string $seen = '80000.00'): array
{
    return ['refund' => true, 'refund_amount' => $amount, 'expected' => $seen];
}

function agreedNotice($test, Appointment $a): string
{
    return bookingIn($test->ws, fn () => NotifyAppointmentTeam::notice($test->ws, $a->refresh(), 'cancelled', 'staff', null)->body);
}

it('al cancelar se acuerda una parte: eso es lo que queda por devolver y lo que lee la persona', function () {
    $a = penaltyPaid($this);
    penaltyCancel($this, $a, agreedPart(60000));

    expect($a->refund_agreed)->toBe('60000.00')->and(penaltyDue($this, $a))->toBe('60000.00')
        ->and(penaltyOf($this, $a))->toBe(['refund_due', '0.00', '80000.00'])->and(penaltySales($this))->toBe('80000.00') // todavía no ha salido nada
        ->and(penaltyTold($this, $a))->toBe('Te devolvemos $60.000 de $80.000; el equipo te confirma cuando salga.')
        ->and(last($this->mailer->dispatched)->context['text'])->toContain('Te devolvemos $60.000 de $80.000; el equipo te confirma cuando salga.');
    $page = '/p/'.DB::table('sites')->where('workspace_id', $this->ws->id)->value('public_key')."/cita/{$a->manage_token}";
    $this->get($page)->assertOk()->assertSee('Te devolvemos $60.000 COP de $80.000 COP');
    // La ficha: cuánto hay que devolver, de qué pago, y cuánto se podría.
    $detail = $this->actingAs($this->owner)->getJson("{$this->base}/appointments/{$a->publicId()}")->assertOk();
    expect($detail->json('refund.amount'))->toBe('60000.00')->and(array_map(fn (array $p) => [$p['payment_id'], $p['amount']], $detail->json('refund.payments')))->toBe([['9001', '60000.00']])
        ->and(array_diff_key($detail->json('returnable'), ['payments' => 1]))->toBe(['total' => '80000.00', 'returned' => '0.00', 'left' => '80000.00', 'due' => '60000.00', 'currency' => 'COP']);
    // A quien lo tiene que devolver se le dice que no es todo.
    expect(agreedNotice($this, $a))->toEndWith('Devuélvele $60.000 en Mercado Pago (pago 9001) y márcalo en la cita. Los otros $20.000 se los queda el negocio.');
    $audit = bookingIn($this->ws, fn () => (array) AuditLog::query()->where('action', 'appointment.refund_due')->sole()->changes);
    expect($audit)->toBe(['amount' => '60000.00', 'currency' => 'COP', 'by' => 'staff', 'kept' => '20000.00'])
        ->and(AuditEntryPresenter::describe('appointment.refund_due', $audit)['details'])->toContain(['label' => 'Por devolver', 'value' => '$60.000'])->toContain(['label' => 'Se queda el negocio', 'value' => '$20.000']);
});

it('sin decir cuánto, o si es todo lo que pagó, es todo, como siempre', function (array $body) {
    $a = penaltyPaid($this);
    penaltyCancel($this, $a, $body);
    expect($a->refund_agreed)->toBeNull()->and(penaltyDue($this, $a))->toBe('80000.00')->and(penaltyTold($this, $a))->toBe('Te devolvemos $80.000; el equipo te confirma cuando salga.')
        ->and(agreedNotice($this, $a))->toEndWith('Devuélvele $80.000 en Mercado Pago (pago 9001) y márcalo en la cita.')
        ->and(penaltyCharges($this))->toBe([1, '80000.00', [['9001', '80000.00', '80000.00']]]);
})->with(['sin decir nada' => [[]], 'sí' => [['refund' => true]], 'el valor completo' => [agreedPart(80000)]]);

it('«Por devolver» y «Cobros» muestran lo acordado, solo en los pagos de los que sale', function () {
    $a = penaltyPaidInThree($this);
    penaltyCancel($this, $a, agreedPart(40000));
    // $36.000 del último y $4.000 de lo que pagó en el negocio; el anticipo no se toca.
    expect(penaltyDue($this, $a))->toBe('40000.00')->and(penaltyCharges($this))->toBe([2, '40000.00', [['9002', '36000.00', '36000.00'], ['aquí', '4000.00', '20000.00']]])
        ->and(penaltyCharges($this, '&q=36000')[2])->toBe([['9002', '36000.00', '36000.00']])
        ->and(agreedNotice($this, $a))->toEndWith('Devuélvele $4.000 que pagó en el negocio (efectivo) y $36.000 en Mercado Pago (pago 9002) y márcalo en la cita. Los otros $40.000 se los queda el negocio.');
    $links = "/api/w/{$this->ws->publicId()}/payments/links";
    // En los demás filtros sigue siendo lo que pagó: todavía no ha salido nada.
    $paid = $this->getJson("{$links}?state=paid")->assertOk()->assertJsonPath('totals.paid.amounts.0.amount', '80000.00')->json('data');
    expect(array_column($paid, 'refund_due', 'payment_id'))->toEqual(['9001' => false, '' => true, '9002' => true])->and(array_column($paid, 'refund_amount', 'payment_id'))->toEqual(['9001' => null, '' => '4000.00', '9002' => '36000.00']);
    $csv = $this->get("{$links}/export?state=refund_due")->assertOk()->streamedContent();
    expect(substr_count($csv, 'Por devolver'))->toBe(2)->and($csv)->toContain('Por devolver $4.000'); // el otro se devuelve completo
    // La ficha dice cuánto sale de cada pago, y no que el anticipo ya se devolvió.
    $detail = $this->getJson("{$this->base}/appointments/{$a->publicId()}")->assertOk();
    expect(array_map(fn (array $p) => [$p['kind'], $p['amount']], $detail->json('refund.payments')))->toBe([['balance', '4000.00'], ['balance', '36000.00']])
        ->and(array_column($detail->json('returnable.payments'), 'kind'))->toBe(['balance', 'balance', 'deposit']);
});

it('«Ya la devolví» anota lo acordado, y se puede decir otra cosa', function (array $body, array $is, string $told) {
    $a = penaltyPaid($this);
    penaltyCancel($this, $a, agreedPart(60000));
    penaltyMark($this, $a, $body)->assertOk()->assertJsonPath('payment_status', $is[0]);
    expect(penaltyOf($this, $a))->toBe($is)->and(penaltySales($this))->toBe($is[2])->and(penaltyDue($this, $a))->toBe('0.00')->and(penaltyTold($this, $a))->toBe($told)
        ->and(penaltyCharges($this))->toBe([0, null, []])->and(penaltyAudits($this))->toHaveCount(1);
})->with([
    'sin decir cuánto' => [[], ['paid', '60000.00', '20000.00'], 'Te devolvimos $60.000 de $80.000.'],
    'lo acordado, desde el panel' => [['amount' => '60000.00', 'expected' => '80000.00'], ['paid', '60000.00', '20000.00'], 'Te devolvimos $60.000 de $80.000.'],
    'todo' => [['amount' => '80000.00', 'expected' => '80000.00'], ['refunded', '80000.00', '0.00'], 'Te devolvimos $80.000.'],
    'otra parte' => [['amount' => '50000', 'expected' => '80000.00'], ['paid', '50000.00', '30000.00'], 'Te devolvimos $50.000 de $80.000.'],
]);

it('anotarlo dos veces no descuenta otra vez, ni el aviso de la pasarela que llega después', function () {
    $a = penaltyPaid($this);
    penaltyCancel($this, $a, agreedPart(60000));
    penaltyMark($this, $a, ['expected' => '80000.00'])->assertOk();
    penaltyMark($this, $a, ['expected' => '80000.00'])->assertOk(); // doble toque
    penaltyMark($this, $a)->assertUnprocessable()->assertJsonPath('errors.status.0', 'Esa cita no tiene un pago por devolver.'); // lo acordado ya salió
    penaltyNotice($this, '9001', 60000);
    paidMinute($this);
    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00'])->and(penaltySales($this))->toBe('20000.00')->and(penaltyAudits($this))->toHaveCount(1);
});

it('la pasarela avisa lo acordado: la cita se cierra sola y lo que se queda el negocio sigue como venta', function () {
    $a = penaltyPaid($this);
    penaltyCancel($this, $a, agreedPart(60000));
    penaltyNotice($this, '9001', 30000);
    expect(penaltyOf($this, $a))->toBe(['refund_due', '30000.00', '50000.00'])->and(penaltyDue($this, $a))->toBe('30000.00')->and(penaltyCharges($this))->toBe([1, '30000.00', [['9001', '30000.00', '50000.00']]])
        ->and(penaltyTold($this, $a))->toBe('Te devolvemos $60.000 de $80.000: ya salieron $30.000 y faltan $30.000.');
    $page = '/p/'.DB::table('sites')->where('workspace_id', $this->ws->id)->value('public_key')."/cita/{$a->manage_token}";
    $this->get($page)->assertOk()->assertSee('Te devolvemos $60.000 COP de $80.000 COP')->assertSee('Ya salieron $30.000 COP y faltan $30.000 COP')->assertDontSee('Ya te devolvimos');

    penaltyNotice($this, '9001', 60000);
    penaltyNotice($this, '9001', 60000); // Mercado Pago lo manda dos veces
    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00'])->and(penaltySales($this))->toBe('20000.00')->and(balanceLead($this)->value_ws)->toBe('20000.00')
        ->and(penaltyAudits($this))->toBe([['user' => null, 'amount' => '60000.00', 'currency' => 'COP', 'kept' => '20000.00']])
        ->and($this->actingAs($this->owner)->getJson("{$this->base}/appointments?payment=refund_due")->json('counts.refund_due'))->toBe(0);
    $this->get($page)->assertOk()->assertSee('Te devolvimos $60.000 COP de $80.000 COP')->assertDontSee('Te devolvemos');
});

it('si la pasarela avisa más de lo acordado, vale lo que diga la pasarela', function (float $back, array $is) {
    $a = penaltyPaid($this);
    penaltyCancel($this, $a, agreedPart(60000));
    penaltyNotice($this, '9001', $back);
    expect(penaltyOf($this, $a))->toBe($is)->and(penaltySales($this))->toBe($is[2])->and(penaltyAudits($this))->toHaveCount(1);
})->with(['otra parte' => [70000, ['paid', '70000.00', '10000.00']], 'todo' => [80000, ['refunded', '80000.00', '0.00']]]);

it('con varios pagos: se cierra al completar lo acordado, salga del pago que salga', function () {
    $a = penaltyPaidInThree($this);
    penaltyCancel($this, $a, agreedPart(60000));
    penaltyNotice($this, '9001', 24000); // devolvieron primero el anticipo
    expect(penaltyOf($this, $a))->toBe(['refund_due', '24000.00', '56000.00'])->and(penaltyDue($this, $a))->toBe('36000.00')->and(penaltyCharges($this))->toBe([1, '36000.00', [['9002', '36000.00', '36000.00']]])
        ->and(implode(' ', balanceNotices($this, 'appointment.unplaced')))->toContain('Falta devolverle $36.000 a Ana')->toContain('Falta: $36.000 en Mercado Pago (pago 9002).');
    $this->travel(5)->minutes();
    paidMinute($this); // la revisión de cada minuto no la cierra antes de tiempo
    expect(penaltyOf($this, $a)[0])->toBe('refund_due');
    penaltyNotice($this, '9002', 36000);
    expect(penaltyOf($this, $a))->toBe(['refunded', '60000.00', '20000.00'])->and(penaltySales($this))->toBe('20000.00')->and(penaltyTold($this, $a))->toBe('Te devolvimos $60.000 de $80.000.')
        ->and(collect(penaltyAudits($this))->last())->toBe(['user' => null, 'amount' => '60000.00', 'currency' => 'COP', 'kept' => '20000.00']);
});

it('con varios pagos: el que se anota en el negocio completa lo que la pasarela no puede avisar', function () {
    $a = penaltyPaidInThree($this);
    penaltyCancel($this, $a, agreedPart(60000)); // 36.000 (9002), 20.000 en el negocio y 4.000 del anticipo (9001)
    penaltyNotice($this, '9002', 36000);
    penaltyNotice($this, '9001', 4000);
    expect(penaltyOf($this, $a))->toBe(['refund_due', '40000.00', '40000.00'])->and(penaltyCharges($this))->toBe([1, '20000.00', [['aquí', '20000.00', '20000.00']]]);
    penaltyMark($this, $a, ['expected' => '40000.00'])->assertOk()->assertJsonPath('payment_status', 'paid');
    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00'])->and(penaltySales($this))->toBe('20000.00')
        ->and(penaltyPayments($this))->toBe(['9001' => ['paid', '20000.00', '4000.00'], 'aquí' => ['refunded', '20000.00', null], '9002' => ['refunded', '36000.00', null]]);
});

it('la pasarela devuelve justo el anticipo y eso era lo acordado: queda devuelta y el saldo sigue como venta', function () {
    $a = penaltyPaidInThree($this);
    penaltyCancel($this, $a, agreedPart(24000));
    penaltyNotice($this, '9001', 24000);
    expect(penaltyOf($this, $a))->toBe(['refunded', '24000.00', '56000.00'])->and(penaltySales($this))->toBe('56000.00')->and(penaltyCharges($this))->toBe([0, null, []])
        ->and(penaltyAudits($this))->toBe([['user' => null, 'amount' => '24000.00', 'currency' => 'COP', 'kept' => '56000.00']])->and(balanceNotices($this, 'appointment.unplaced'))->toBe([]);
});

it('si ya se le había devuelto algo, lo acordado se suma a eso', function () {
    $a = penaltyPaid($this);
    penaltyNotice($this, '9001', 10000);
    $url = "{$this->base}/appointments/{$a->publicId()}";
    $this->actingAs($this->owner)->postJson("{$url}/cancel", agreedPart(75000, '70000.00'))->assertUnprocessable()->assertJsonPath('errors.refund_amount.0', 'Lo más que puedes devolverle es $70.000: es lo que queda de lo que pagó.');
    penaltyCancel($this, $a, agreedPart(50000, '70000.00'));
    expect($a->refund_agreed)->toBe('60000.00')->and(penaltyDue($this, $a))->toBe('50000.00')->and(penaltyTold($this, $a))->toBe('Te devolvemos $60.000 de $80.000: ya salieron $10.000 y faltan $50.000.');
    penaltyNotice($this, '9001', 60000);
    expect(penaltyOf($this, $a))->toBe(['paid', '60000.00', '20000.00']);
});

it('un valor que no puede ser no cancela la cita y dice por qué', function (array $body, string $field, string $says) {
    $a = penaltyPaid($this);
    $sent = count($this->mailer->dispatched);
    $this->actingAs($this->owner)->postJson("{$this->base}/appointments/{$a->publicId()}/cancel", $body)->assertUnprocessable()->assertJsonPath("errors.{$field}.0", $says);
    expect($a->refresh()->only(['status', 'payment_status', 'refund_agreed']))->toBe(['status' => 'confirmed', 'payment_status' => 'paid', 'refund_agreed' => null])->and($this->mailer->dispatched)->toHaveCount($sent);
})->with([
    'cero' => [['refund_amount' => 0], 'refund_amount', 'Escribe cuánto le devuelves: un valor mayor que cero.'],
    'casi cero' => [['refund_amount' => '0.001'], 'refund_amount', 'Escribe cuánto le devuelves: un valor mayor que cero.'],
    'negativo' => [['refund_amount' => -5], 'refund_amount', 'Escribe cuánto le devuelves: un valor mayor que cero.'],
    'vacío' => [['refund' => true, 'refund_amount' => ''], 'refund_amount', 'Escribe cuánto le devuelves: un valor mayor que cero.'],
    'letras' => [['refund_amount' => 'mil'], 'refund_amount', 'Escribe cuánto le devuelves: un valor mayor que cero.'],
    'más de lo que pagó' => [['refund_amount' => 80001], 'refund_amount', 'Lo más que puedes devolverle es $80.000: es lo que queda de lo que pagó.'],
    'dice que no y cuánto' => [['refund' => false, 'refund_amount' => 60000], 'refund_amount', 'Elige si le devuelves una parte o nada, no las dos.'],
    'pagó algo mientras lo miraba' => [agreedPart(20000, '24000.00'), 'status', 'Esta cita cambió mientras la mirabas: lo que pagó ahora son $80.000. Revísala antes de cancelarla.'],
]);

it('una cita que no se ha pagado no guarda una parte por devolver', function () {
    balanceSetup($this, ['payment_mode' => 'free']);
    $a = bookingIn($this->ws, fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'service_id' => $this->service->id, 'starts_at' => $this->at, 'ends_at' => $this->at->addHour(), 'status' => 'booked', 'channel' => 'manual']));
    $url = "{$this->base}/appointments/{$a->publicId()}/cancel";
    $this->actingAs($this->owner)->postJson($url, ['refund_amount' => 1000])->assertUnprocessable()->assertJsonPath('errors.status.0', 'Esa cita no tiene un pago para devolver.');
    $this->postJson($url)->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('payment_status', null);
});

it('si se pierde el trabajo que la cierra, la revisión de cada minuto la cierra, una sola vez', function () {
    $a = penaltyPaidInThree($this);
    penaltyCancel($this, $a, agreedPart(24000));
    bookingIn($this->ws, fn () => PaymentLink::query()->where('provider_payment_id', '9001')->sole()->forceFill(['status' => 'refunded'])->save()); // el cobro sí quedó devuelto
    $this->travel(5)->minutes();
    paidMinute($this);
    paidMinute($this);
    expect(penaltyOf($this, $a))->toBe(['refunded', '24000.00', '56000.00'])->and(penaltyDue($this, $a))->toBe('0.00')->and(penaltyAudits($this))->toHaveCount(1);
});

it('la copia de sus datos dice cuánto se acordó devolverle y cuánto ha salido', function () {
    $a = penaltyPaid($this);
    penaltyCancel($this, $a, agreedPart(60000));
    penaltyNotice($this, '9001', 10000);
    $copy = bookingIn($this->ws, fn () => app(ExportContactData::class)->handle($this->ws, $this->ana));
    expect($copy['appointments'][0])->toMatchArray(['payment_status' => 'refund_due', 'price' => '80000.00', 'refunded_amount' => '10000.00', 'refund_agreed' => '60000.00']);
});

it('una parte solo la decide el equipo: el cliente que cancela recibe lo que diga el servicio', function () {
    $a = penaltyPaid($this);
    $page = '/p/'.DB::table('sites')->where('workspace_id', $this->ws->id)->value('public_key')."/cita/{$a->manage_token}";
    $this->post("{$page}/cancelar", ['devuelve' => '1', 'refund_amount' => 1000, 'refund' => '1'])->assertRedirect("{$page}?ok=cancelada");
    expect($a->refresh()->payment_status)->toBe('refund_due')->and($a->refund_agreed)->toBeNull()->and(penaltyDue($this, $a))->toBe('80000.00');
});

it('al borrar los datos de la persona, el aviso dice lo acordado y no todo lo que pagó', function (int $agreed, array $says, array $not) {
    $a = penaltyPaidInThree($this);
    penaltyCancel($this, $a, agreedPart($agreed));
    bookingIn($this->ws, fn () => app(DeleteContactData::class)->handle($this->ws, Contact::query()->findOrFail($this->ana->id)));
    $orphans = array_values(array_filter(balanceNotices($this), fn (string $n) => str_contains($n, 'sus datos se borraron')));
    expect($orphans)->toHaveCount(count($says));
    foreach ($says as $text) {
        expect(implode(' ', $orphans))->toContain($text);
    }
    foreach ($not as $text) {
        expect(implode(' ', $orphans))->not->toContain($text);
    }
})->with([
    'sale del último y de lo que pagó en el negocio' => [40000, ['Pagó $36.000 por una cita y sus datos se borraron. Devuélvelo en Mercado Pago: pago 9002.', 'Pagó $20.000 en el negocio (efectivo) por una cita y sus datos se borraron. Devuélvele $4.000.'], ['9001']],
    'llega hasta el anticipo' => [60000, ['pago 9002', 'Devuélveselo.', 'Pagó $24.000 por una cita y sus datos se borraron. Devuélvele $4.000 en Mercado Pago: pago 9001.'], []],
]);

it('la cuenta de lo acordado nunca pasa de lo que queda ni baja de cero', function (string $agreed, string $total, string $left, string $due) {
    expect(RefundPolicy::owed((new Appointment)->forceFill(['refund_agreed' => $agreed]), $total, $left))->toBe($due);
})->with([
    'nada ha salido' => ['60000', '80000.00', '80000.00', '60000.00'],
    'salió una parte' => ['60000', '80000.00', '50000.00', '30000.00'],
    'salió justo' => ['60000', '80000.00', '20000.00', '0.00'],
    'salió de más' => ['60000', '80000.00', '10000.00', '0.00'],
    'deshicieron un pago' => ['60000', '30000.00', '30000.00', '30000.00'],
]);
