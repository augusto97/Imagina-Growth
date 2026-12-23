<?php

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Queries\ProfileQuery;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Support\AuditActions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/BalanceFixtures.php';

/*
 * Cobrar lo que falta desde el panel (0.82.0, docs/diseno/anticipos-citas.md §4, §5.6 y §7): quién puede qué, lo que responde cada
 * ruta y dónde se ve ese dinero después (agenda, «Cobros», resultados, la ficha de la persona, su copia y su borrado).
 */

beforeEach(function () {
    balanceSetup($this);
    $this->a = balanceBooked($this);
    $this->url = "{$this->base}/appointments/{$this->a->publicId()}";
    $this->links = "/api/w/{$this->ws->publicId()}/payments/links";
});

it('la lista y la ficha dicen cuánto vale, cuánto pagó y cuánto falta', function () {
    $summary = ['total' => '80000.00', 'reserved' => '24000.00', 'paid' => '24000.00', 'due' => '56000.00', 'waived' => '0.00', 'refunded' => null, 'currency' => 'COP'];
    $this->actingAs($this->owner)->getJson("{$this->base}/appointments?from=2027-01-04&to=2027-01-11")->assertOk()->assertJsonPath('data.0.balance', $summary)->assertJsonPath('counts.balance', 1);
    // El filtro no depende de la fecha que se esté mirando.
    $this->getJson("{$this->base}/appointments?payment=balance")->assertOk()->assertJsonPath('data.0.id', $this->a->publicId())->assertJsonPath('holds', []);
    $this->getJson($this->url)->assertOk()->assertJsonPath('balance', $summary + ['link' => null, 'payments' => [], 'can_charge' => true, 'can_record' => true, 'can_waive' => true])
        ->assertJsonPath('refund', null)->assertJsonPath('payment.amount', '24000.00');
    $this->actingAs($this->marketing)->getJson($this->url)->assertOk()->assertJsonPath('balance.can_waive', false)->assertJsonPath('balance.can_charge', true);
});

it('«Cobrar lo que falta» crea el enlace una vez y lo manda por su chat si se pide', function () {
    $made = $this->actingAs($this->marketing)->postJson("{$this->url}/balance-link")->assertCreated()->assertJsonPath('link.amount', '56000.00')->assertJsonPath('link.status', 'pending')
        ->assertJsonPath('appointment.id', $this->a->publicId())->assertJsonPath('balance.due', '56000.00')->assertJsonPath('balance.link.processing', false)->json();
    expect($made['link']['url'])->toContain('mercadopago.com')->and($made['balance']['link']['id'])->toBe($made['link']['id']);
    $this->postJson("{$this->url}/balance-link")->assertOk()->assertJsonPath('link.id', $made['link']['id']);

    // Sin chat se dice, y el enlace queda para copiarlo.
    $this->postJson("{$this->url}/balance-link", ['send' => true])->assertUnprocessable()->assertJsonValidationErrorFor('client_id');
    $this->postJson("{$this->url}/balance-link", ['send' => true, 'client_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonPath('reason', 'no_chat')->assertJsonPath('link.id', $made['link']['id']);
    $chat = paidChat($this, $this->ana);
    $this->postJson("{$this->url}/balance-link", ['send' => true, 'client_id' => (string) Str::uuid()])->assertCreated()->assertJsonPath('status', 'queued')->assertJsonPath('link.id', $made['link']['id'])->assertJsonPath('balance.due', '56000.00');
    $text = last($this->mailer->dispatched)->context['text'];
    expect($text)->toContain('Saldo · Soporte por horas')->toContain('$56.000')->toContain($made['link']['url'])
        ->and(bookingIn($this->ws, fn () => PaymentLink::findByPublicId($made['link']['id'])->conversation_id))->toBe($chat->id)
        ->and($this->mp->created())->toBe(2);
});

it('si la pasarela no responde se dice y no queda un enlace a medias', function () {
    $this->mp->down = true;
    $this->actingAs($this->marketing)->postJson("{$this->url}/balance-link")->assertUnprocessable()->assertJsonValidationErrorFor('status');
    $this->mp->down = false;
    expect(balanceNotices($this, 'connection.alert'))->toHaveCount(1);
    $this->postJson("{$this->url}/balance-link")->assertCreated();
});

it('«Ya lo pagó aquí» guarda el valor, el medio, la nota y quién; el mismo formulario dos veces es un solo pago', function () {
    $body = ['amount' => 20000, 'method' => 'cash', 'note' => 'Billete roto, se lo cambiamos', 'client_id' => (string) Str::uuid()];
    $made = $this->actingAs($this->marketing)->postJson("{$this->url}/balance-paid", $body)->assertCreated()->assertJsonPath('balance.due', '36000.00')->assertJsonPath('balance.paid', '44000.00')->json('balance.payments.0');
    expect($made)->toMatchArray(['status' => 'paid', 'manual' => true, 'amount' => '20000.00', 'extra' => '0.00', 'currency' => 'COP', 'method' => 'efectivo', 'provider_label' => 'En el negocio', 'payment_id' => null,
        'by' => $this->marketing->name, 'note' => 'Billete roto, se lo cambiamos', 'can_undo' => true]);
    $this->postJson("{$this->url}/balance-paid", $body)->assertOk()->assertJsonPath('balance.due', '36000.00');
    expect(DB::table('payment_links')->where('balance_for', $this->a->id)->count())->toBe(1)
        // Texto libre del equipo: cifrado.
        ->and((string) DB::table('payment_links')->where('balance_for', $this->a->id)->value('note'))->not->toContain('Billete');

    foreach ([['amount' => 36001], ['amount' => 0], ['amount' => -5], ['amount' => 'mil']] as $bad) {
        $this->postJson("{$this->url}/balance-paid", $bad + ['method' => 'cash'])->assertUnprocessable()->assertJsonValidationErrorFor('amount');
    }
    $this->postJson("{$this->url}/balance-paid", ['amount' => 1000, 'method' => 'bitcoin'])->assertUnprocessable()->assertJsonValidationErrorFor('method');
    $this->postJson("{$this->url}/balance-paid", ['amount' => 36000, 'method' => 'card_reader'])->assertCreated()->assertJsonPath('balance.due', '0.00')->assertJsonPath('balance.can_record', false);
    $this->postJson("{$this->url}/balance-paid", ['amount' => 1, 'method' => 'cash'])->assertUnprocessable()->assertJsonValidationErrorFor('status');
});

it('deshacerlo: cualquiera que cobra durante 24 horas; después, quien administra', function () {
    $pay = fn (int $amount) => $this->actingAs($this->marketing)->postJson("{$this->url}/balance-paid", ['amount' => $amount, 'method' => 'transfer'])->assertCreated()->json('balance.payments');
    $first = $pay(10000)[0]['id'];
    $this->deleteJson("{$this->url}/balance-paid/{$first}")->assertOk()->assertJsonPath('balance.due', '56000.00')->assertJsonPath('balance.payments', []);
    $this->deleteJson("{$this->url}/balance-paid/{$first}")->assertUnprocessable()->assertJsonValidationErrorFor('status');

    $second = $pay(10000)[0]['id'];
    $this->travel(25)->hours();
    $this->actingAs($this->marketing)->getJson($this->url)->assertJsonPath('balance.payments.0.can_undo', false);
    $this->deleteJson("{$this->url}/balance-paid/{$second}")->assertForbidden();
    $this->actingAs($this->owner)->deleteJson("{$this->url}/balance-paid/{$second}")->assertOk()->assertJsonPath('balance.due', '56000.00');

    // Un pago de la pasarela no se deshace aquí, ni el de otra cita.
    $link = balanceLink($this, $this->a->refresh());
    paidPay($this, $link, '9002');
    $this->deleteJson("{$this->url}/balance-paid/{$link->publicId()}")->assertNotFound();
    $other = balanceBooked($this, $this->at->addDay(), '9003');
    $cash = balanceCash($this, $other, '1000');
    $this->deleteJson("{$this->url}/balance-paid/{$cash->publicId()}")->assertNotFound();
});

it('«No cobrar lo que falta» es de quien administra y pide el motivo', function () {
    $this->actingAs($this->marketing)->postJson("{$this->url}/waive-balance", ['reason' => 'Garantía'])->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->url}/waive-balance")->assertUnprocessable()->assertJsonValidationErrorFor('reason');
    $this->postJson("{$this->url}/waive-balance", ['reason' => 'Garantía'])->assertOk()->assertJsonPath('balance.due', '0.00')->assertJsonPath('balance.waived', '56000.00')->assertJsonPath('balance.can_waive', false);
    $this->postJson("{$this->url}/waive-balance", ['reason' => 'Garantía'])->assertUnprocessable()->assertJsonValidationErrorFor('status');
    $log = bookingIn($this->ws, fn () => AuditLog::query()->where('action', 'appointment.balance_waived')->sole());
    expect($log->user_id)->toBe($this->owner->id)->and((array) $log->changes)->toMatchArray(['amount' => '56000.00', 'why' => 'Garantía']);
});

it('el rol agente solo cobra a las personas que ve, y quien solo mira no cobra', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    foreach ([['post', 'balance-link', []], ['post', 'balance-paid', ['amount' => 1000, 'method' => 'cash']]] as [$verb, $path, $body]) {
        $this->actingAs($agent)->json($verb, "{$this->url}/{$path}", $body)->assertNotFound();
        $this->actingAs($viewer)->json($verb, "{$this->url}/{$path}", $body)->assertForbidden();
    }
    $this->actingAs($agent)->getJson("{$this->base}/appointments?payment=balance")->assertOk()->assertJsonPath('data', [])->assertJsonPath('counts.balance', 0);
    // Con su chat asignado, sí.
    bookingIn($this->ws, fn () => paidChat($this, $this->ana)->forceFill(['assignee_id' => $agent->id])->save());
    $this->actingAs($agent)->postJson("{$this->url}/balance-paid", ['amount' => 1000, 'method' => 'cash'])->assertCreated()->assertJsonPath('balance.can_waive', false);
    $this->postJson("{$this->url}/waive-balance", ['reason' => 'x'])->assertForbidden();
});

it('cada cambio queda en la auditoría con su texto y en «Ventas y cobros»', function () {
    $cash = balanceCash($this, $this->a, '1000');
    balanceLink($this, $this->a);
    $this->actingAs($this->marketing)->deleteJson("{$this->url}/balance-paid/{$cash->publicId()}")->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->url}/waive-balance", ['reason' => 'Garantía'])->assertOk();
    $actions = array_values(array_unique(paidAudits($this, 'appointment.balance_')));
    expect($actions)->toEqualCanonicalizing(['appointment.balance_paid', 'appointment.balance_link', 'appointment.balance_undone', 'appointment.balance_waived']);
    foreach ($actions as $action) {
        expect(AuditActions::groupOf($action))->toBe(AuditActions::groupOf('appointment.refunded'))->and(AuditActions::has($action))->toBeTrue()
            ->and(AuditActions::label($action))->not->toBe($action)->not->toBe('');
    }
});

it('«Ya la devolví» marca el anticipo y el saldo, uno por uno', function () {
    balanceCash($this, $this->a, '20000');
    paidPay($this, balanceLink($this, $this->a), '9002');
    $this->actingAs($this->marketing)->postJson("{$this->url}/cancel")->assertOk()->assertJsonPath('payment_status', 'refund_due');
    $refund = $this->getJson($this->url)->assertOk()->json('refund');
    expect($refund['amount'])->toBe('80000.00')->and(array_column($refund['payments'], 'amount'))->toEqualCanonicalizing(['24000.00', '20000.00', '36000.00'])->and(array_column($refund['payments'], 'kind'))->toBe(['deposit', 'balance', 'balance'])
        ->and(array_column($refund['payments'], 'payment_id'))->toEqualCanonicalizing(['9001', null, '9002']);
    $this->actingAs($this->owner)->postJson("{$this->url}/refunded")->assertOk()->assertJsonPath('payment_status', 'refunded');
    $this->postJson("{$this->url}/refunded")->assertUnprocessable();
    expect(DB::table('payment_links')->where('workspace_id', $this->ws->id)->pluck('status')->unique()->all())->toBe(['refunded'])
        ->and(balanceOf($this->a))->toBe(balanceIs('0.00', '0.00', 'refunded', 'cancelled'))->and(paidAudits($this, 'appointment.refunded'))->toHaveCount(1);
    $this->getJson("{$this->base}/metrics")->assertJsonPath('payments', ['paid' => 0, 'collected' => '0.00', 'due' => '0.00', 'currency' => 'COP', 'unpaid' => 0]);
});

it('«Cobros», su descarga, la ficha de la persona y los resultados ven el anticipo y el saldo, cada uno una vez', function () {
    $this->a->forceFill(['status' => 'completed'])->save();
    balanceCash($this, $this->a, '20000');
    $link = balanceLink($this, $this->a);
    $this->actingAs($this->owner)->getJson("{$this->base}/metrics")->assertJsonPath('payments', ['paid' => 1, 'collected' => '44000.00', 'due' => '36000.00', 'currency' => 'COP', 'unpaid' => 0]);
    paidPay($this, $link, '9002');
    $this->getJson("{$this->base}/metrics")->assertJsonPath('payments', ['paid' => 1, 'collected' => '80000.00', 'due' => '0.00', 'currency' => 'COP', 'unpaid' => 0]);

    $rows = $this->getJson("{$this->links}?state=paid")->assertOk()->assertJsonPath('totals.paid', ['count' => 3, 'amounts' => [['currency' => 'COP', 'amount' => '80000.00']]])->json('data');
    $manual = collect($rows)->firstWhere('manual', true);
    expect(collect($rows)->pluck('kind')->sort()->values()->all())->toBe(['balance', 'balance', 'deposit'])->and(collect($rows)->pluck('booking.appointment_id')->unique()->all())->toBe([$this->a->publicId()])
        ->and($manual)->toMatchArray(['origin' => 'booking', 'payment_id' => null, 'url' => null, 'can_cancel' => false])->and($manual['sent_by'])->toBe(['kind' => 'user', 'name' => $this->marketing->name]);
    $csv = $this->get("{$this->links}/export?state=paid")->assertOk()->streamedContent();
    expect(substr_count($csv, ',Saldo,'))->toBe(2)->and(substr_count($csv, ',Anticipo,'))->toBe(1)->and($csv)->toContain('En el negocio')->toContain('efectivo')->not->toContain('manual:');
    // Las cuentas de cobro solo muestran lo que pasó por ellas: el efectivo no.
    $this->getJson("/api/w/{$this->ws->publicId()}/payments/accounts")->assertOk()->assertJsonPath('data.stats.paid', 2)->assertJsonPath('data.stats.paid_total', '60000.00');
    $header = json_encode(bookingIn($this->ws, fn () => app(ProfileQuery::class)->header($this->ws, $this->ana)));
    expect($header)->toContain('"charges_count":3')->toContain('"charges_total":"80000.00"');
});

it('la copia de sus datos dice cuánto vale y cuánto falta, sin la nota del equipo', function () {
    bookingIn($this->ws, fn () => PaymentLink::query()->whereKey(balanceCash($this, $this->a, '20000')->id)->first()->forceFill(['note' => 'Nota interna'])->save());
    $copy = bookingIn($this->ws, fn () => app(ExportContactData::class)->handle($this->ws, $this->ana));
    expect($copy['appointments'][0])->toMatchArray(['price' => '24000.00', 'total' => '80000.00', 'balance_due' => '36000.00', 'balance_paid' => '20000.00'])
        ->and(collect($copy['payment_links'])->pluck('kind')->sort()->values()->all())->toBe(['balance', 'deposit'])->and(json_encode($copy))->not->toContain('Nota interna');
});

it('al borrar a la persona, las filas del saldo quedan sin sus datos, la venta sigue y lo que falta devolver se avisa', function () {
    bookingIn($this->ws, fn () => PaymentLink::query()->whereKey(balanceCash($this, $this->a, '20000')->id)->first()->forceFill(['note' => 'La recogió su hermano'])->save());
    $pending = balanceLink($this, $this->a);
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, $this->a, 'staff'));
    bookingIn($this->ws, fn () => app(DeleteContactData::class)->handle($this->ws, Contact::query()->findOrFail($this->ana->id)));
    $rows = DB::table('payment_links')->where('workspace_id', $this->ws->id)->get();
    expect($rows)->toHaveCount(3)->and($rows->pluck('contact_id')->filter()->all())->toBe([])->and($rows->pluck('note')->filter()->all())->toBe([])->and($rows->pluck('concept')->unique()->all())->toBe(['—'])
        ->and($rows->firstWhere('id', $pending->id)->status)->toBe('cancelled')->and($rows->where('status', 'paid'))->toHaveCount(2)
        ->and(bookingIn($this->ws, fn () => Appointment::query()->count()))->toBe(0);
    $orphans = array_values(array_filter(balanceNotices($this), fn (string $n) => str_contains($n, 'sus datos se borraron')));
    expect($orphans)->toHaveCount(2)->and(implode(' ', $orphans))->toContain('$24.000')->toContain('$20.000')->toContain('efectivo')->not->toContain('Ana');

    // Si el pago venía en camino, se registra y se avisa: ya no hay cita ni persona.
    paidPay($this, $pending, '9002');
    expect(array_filter(balanceNotices($this), fn (string $n) => str_contains($n, '9002')))->toHaveCount(1);
});
