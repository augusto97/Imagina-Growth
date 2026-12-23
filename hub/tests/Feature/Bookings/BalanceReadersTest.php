<?php

use App\Domain\Bookings\Models\Appointment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/BalanceFixtures.php';
require_once __DIR__.'/../Api/ApiHelpers.php';

/*
 * Lo que falta por cobrar de una cita fuera de la agenda (0.82.0, docs/diseno/anticipos-citas.md §7): la ficha de la persona y del
 * lead, la API pública y los webhooks.
 */
beforeEach(function () {
    balanceSetup($this);
    $this->person = "/api/w/{$this->ws->publicId()}/services/contacts/{$this->ana->publicId()}";
    // Lo último que se le mandó al webhook de ese evento.
    $this->sent = fn (string $event): array => Http::recorded(fn ($r) => str_contains($r->url(), 'hooks.ejemplo.test'))->map(fn (array $pair) => (array) json_decode($pair[0]->body(), true))->where('event', $event)->last()['data'] ?? [];
    $this->full = fn (string $mode) => bookingIn($this->ws, fn () => $this->service->forceFill(['payment_mode' => $mode, 'deposit_type' => 'full', 'deposit_value' => null])->save());
    $this->api = function (Appointment $a): array {
        $this->token ??= apiToken($this->ws, ['appointments:read'])[0];
        $row = $this->getJson('/api/v1/appointments/'.$a->publicId(), apiHeaders($this->token))->assertOk()->json('data');

        return [$row['payment_status'], $row['total'], $row['paid'], $row['balance_due'], $row['currency']];
    };
});

it('la ficha del lead y de la persona dice cuánto falta, sin una consulta más por cita', function () {
    $a = balanceBooked($this);
    $rows = $this->actingAs($this->owner)->getJson($this->person)->assertOk()->json('appointments');
    expect($rows)->toHaveCount(1)->and([$rows[0]['id'], $rows[0]['balance_due'], $rows[0]['currency']])->toBe([$a->publicId(), '56000.00', 'COP']);

    $count = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($this->owner)->getJson($this->person)->assertOk();

        return count(DB::getQueryLog());
    };
    $one = $count();
    balanceBooked($this, $this->at->addDay(), '9002');
    expect($count())->toBe($one);

    balanceCash($this, $a, '56000');
    $byId = collect($this->getJson($this->person)->json('appointments'))->pluck('balance_due', 'id');
    expect($byId[$a->publicId()])->toBeNull()->and($byId->filter()->values()->all())->toBe(['56000.00']);
});

it('la API pública suma lo que vale, lo pagado y lo que falta', function () {
    $a = balanceBooked($this);
    expect(($this->api)($a))->toBe(['paid', '80000.00', '24000.00', '56000.00', 'COP']);
    balanceCash($this, $a, '20000');
    expect(($this->api)($a))->toBe(['paid', '80000.00', '44000.00', '36000.00', 'COP']);
    balanceCash($this, $a, '36000');
    expect(($this->api)($a))->toBe(['paid', '80000.00', '80000.00', '0.00', 'COP']);

    // En la lista, igual.
    $this->getJson('/api/v1/appointments', apiHeaders($this->token))->assertOk()->assertJsonPath('data.0.balance_due', '0.00')->assertJsonPath('data.0.paid', '80000.00');
});

it('la que se cobró completa no debe nada y la que la agenda no cobra no dice cuánto falta', function () {
    ($this->full)('before');
    expect(($this->api)(balanceBooked($this)))->toBe(['paid', '80000.00', '80000.00', '0.00', 'COP']);

    $free = bookingIn($this->ws, fn () => Appointment::query()->sole()->replicate(['payment_link_id'])->forceFill(['payment_status' => null, 'starts_at' => $this->at->addDay(), 'ends_at' => $this->at->addDay()->addHour()]));
    bookingIn($this->ws, fn () => $free->save());
    expect(($this->api)($free))->toBe([null, '80000.00', null, null, 'COP']);
});

it('los webhooks de citas dicen el dinero sin cambiar lo que ya traían', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/webhooks", ['name' => 'CRM', 'url' => 'https://hooks.ejemplo.test/igr', 'events' => ['appointment.*', 'payment_link.paid'], 'include_pii' => false])->assertCreated();

    $a = balanceBooked($this);
    expect(($this->sent)('appointment.booked'))->toMatchArray(['paid' => true, 'price' => '24000.00', 'total' => '80000.00', 'paid_amount' => '24000.00', 'balance_due' => '56000.00', 'currency' => 'COP']);

    $this->travelTo(CarbonImmutable::parse('2027-01-06 16:30', 'America/Bogota'));
    $this->postJson("{$this->base}/appointments/{$a->publicId()}/complete")->assertOk();
    expect(($this->sent)('appointment.completed'))->toMatchArray(['appointment_id' => $a->publicId(), 'total' => '80000.00', 'paid_amount' => '24000.00', 'balance_due' => '56000.00', 'currency' => 'COP']);

    balanceCash($this, $a->refresh(), '56000');
    expect(($this->sent)('payment_link.paid'))->toMatchArray(['kind' => 'balance', 'provider' => 'manual', 'paid_amount' => '56000.00', 'appointment_id' => $a->publicId()]);
});

it('una cita sin cobro manda los webhooks de siempre', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    ($this->full)('none');
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/webhooks", ['name' => 'CRM', 'url' => 'https://hooks.ejemplo.test/igr', 'events' => ['appointment.*'], 'include_pii' => false])->assertCreated();
    $this->postJson("{$this->base}/appointments", ['contact_id' => $this->ana->publicId(), 'service_id' => $this->service->publicId(), 'start' => $this->at->utc()->toIso8601ZuluString()])->assertSuccessful();
    expect(($this->sent)('appointment.booked'))->toHaveKey('appointment_id')->not->toHaveKeys(['total', 'paid_amount', 'balance_due']);
});

it('«Cobros» dice cuánto llegó de más por el saldo y hay que devolver', function () {
    $a = balanceBooked($this);
    $link = balanceLink($this, $a);
    balanceCash($this, $a, '20000');
    paidPay($this, $link, '9002'); // paga los $56.000 completos por la pasarela
    $row = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/payments/links?state=review")->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($row)->toMatchArray(['review' => 'duplicate', 'kind' => 'balance', 'manual' => false, 'received_amount' => '56000.00', 'paid_amount' => '36000.00', 'extra_amount' => '20000.00', 'provider_label' => 'Mercado Pago', 'payment_id' => '9002'])
        ->and($this->get("/api/w/{$this->ws->publicId()}/payments/links/export?state=review")->assertOk()->streamedContent())->toContain('Pagó de más')->not->toContain('Pagó dos veces');
});
