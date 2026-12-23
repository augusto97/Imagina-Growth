<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Rules\DepositAmount;
use App\Domain\Payments\Models\PaymentAccount;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Cuánto se paga para reservar (0.82.0, docs/diseno/anticipos-citas.md §2 y §5.1): todo, un porcentaje o un valor fijo, y lo que se
 * deja guardar en el servicio. Lo que ya existía sigue cobrando todo.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->currency = fn (string $currency) => $this->ws->forceFill(['currency' => $currency])->save();
    ($this->currency)('COP');
    $this->amount = fn (array $service): ?string => DepositAmount::for(new BookingService($service), $this->ws);
});

it('en pesos va hacia arriba al peso entero y nunca pasa del precio', function (string $type, ?string $value, ?string $price, ?string $expected) {
    expect(($this->amount)(['deposit_type' => $type, 'deposit_value' => $value, 'price' => $price]))->toBe($expected);
})->with([
    'todo' => ['full', null, '80000', '80000.00'],
    'porcentaje' => ['percent', '30', '80000', '24000.00'],
    'porcentaje que no da exacto' => ['percent', '33', '99999', '33000.00'],
    'el mínimo y el máximo' => ['percent', '10', '80000', '8000.00'],
    'casi todo' => ['percent', '90', '1', '1.00'],
    'fijo' => ['fixed', '20000', '80000', '20000.00'],
    'fijo con centavos' => ['fixed', '19999.50', '80000', '20000.00'],
    'fijo igual al precio: cobra todo' => ['fixed', '80000', '80000', '80000.00'],
    'fijo mayor que el precio (lo bajaron): cobra todo' => ['fixed', '90000', '80000', '80000.00'],
    'fijo sin valor: cobra todo' => ['fixed', null, '80000', '80000.00'],
    'porcentaje fuera de rango: cobra todo' => ['percent', '5', '80000', '80000.00'],
    'sin precio' => ['percent', '30', null, null],
    'precio en cero' => ['fixed', '20000', '0', null],
]);

it('en una moneda con centavos va hacia arriba al centavo', function (string $type, string $value, string $price, string $expected) {
    ($this->currency)('USD');
    expect(($this->amount)(['deposit_type' => $type, 'deposit_value' => $value, 'price' => $price]))->toBe($expected);
})->with([
    ['percent', '30', '45.50', '13.65'],
    ['percent', '33', '19.99', '6.60'],
    ['fixed', '10.25', '45.50', '10.25'],
]);

it('la decisión lleva lo que paga ahora, lo que vale y lo que queda', function () {
    bookingIn($this->ws, function () {
        PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'name' => 'Cuenta', 'mode' => 'production', 'currency' => 'COP', 'country' => 'CO',
            'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'x'], 'external_id' => '1']);
        $service = bookingService($this->ws, ['payment_mode' => 'before', 'deposit_type' => 'fixed', 'deposit_value' => '20000']);
        $d = app(BookingRules::class)->decide($this->ws, $service, null, 'typed');
        expect([$d->allowed, $d->payment, $d->amount, $d->total, $d->balance()])->toBe([true, 'before', '20000.00', '80000.00', '60000.00'])
            ->and($d->denied('max_reached'))->toMatchObject(['allowed' => false, 'reason' => 'max_reached', 'amount' => '20000.00', 'total' => '80000.00']);
        $service->update(['deposit_type' => 'full', 'deposit_value' => null]);
        $d = app(BookingRules::class)->decide($this->ws, $service, null, 'typed');
        expect([$d->amount, $d->total, $d->balance()])->toBe(['80000.00', '80000.00', '0.00']);
        $service->update(['payment_mode' => 'none', 'deposit_type' => 'percent', 'deposit_value' => '30']);
        $d = app(BookingRules::class)->decide($this->ws, $service, null, 'typed');
        expect([$d->payment, $d->amount, $d->total, $d->balance()])->toBe(['none', null, null, '0.00']);
    });
});

it('los servicios, los apartados y las citas que ya existían siguen cobrando y valiendo lo mismo después de migrar', function () {
    $ids = bookingIn($this->ws, function () {
        $service = bookingService($this->ws, ['payment_mode' => 'before']);
        $ana = bookingContact($this->ws);
        $hold = bookingHold($this->ws, $ana, $service);
        $a = Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $ana->id, 'service_id' => $service->id, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
            'status' => 'confirmed', 'channel' => 'page', 'manage_token' => str_repeat('c', 40), 'payment_status' => 'paid', 'price' => '80000', 'currency' => 'COP']);

        return [$service->id, $hold->id, $a->id];
    });
    // Como estaban antes de las columnas: con lo que la migración les deja.
    expect((array) DB::table('booking_services')->where('id', $ids[0])->first(['deposit_type', 'deposit_value']))->toBe(['deposit_type' => 'full', 'deposit_value' => null])
        ->and(DB::table('booking_holds')->where('id', $ids[1])->value('total'))->toBeNull()
        ->and((array) DB::table('appointments')->where('id', $ids[2])->first(['total', 'balance_due', 'balance_paid', 'balance_waived']))
        ->toBe(['total' => null, 'balance_due' => '0.00', 'balance_paid' => '0.00', 'balance_waived' => '0.00']);
    bookingIn($this->ws, function () use ($ids) {
        expect(DepositAmount::for(BookingService::query()->findOrFail($ids[0]), $this->ws))->toBe('80000.00')
            ->and(BookingHold::query()->findOrFail($ids[1])->total)->toBeNull()->and(Appointment::query()->findOrFail($ids[2])->hasDeposit())->toBeFalse();
    });
});

it('al guardar el servicio revisa el anticipo y lo devuelve con sus cifras', function () {
    bookingIn($this->ws, fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'name' => 'Cuenta', 'mode' => 'production', 'currency' => 'COP', 'country' => 'CO',
        'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'x'], 'external_id' => '1']));
    $service = bookingService($this->ws, ['payment_mode' => 'before']);
    $url = "/api/w/{$this->ws->publicId()}/bookings/services/{$service->publicId()}";
    $save = fn (array $body) => $this->actingAs($this->owner)->patchJson($url, ['name' => 'Valoración inicial', 'duration_min' => 60] + $body);

    $save([])->assertOk()->assertJsonPath('deposit', ['type' => 'full', 'value' => null, 'amount' => '80000.00', 'balance' => '0.00', 'above_price' => false]);
    $save(['deposit_type' => 'percent', 'deposit_value' => 30])->assertOk()->assertJsonPath('deposit', ['type' => 'percent', 'value' => '30', 'amount' => '24000.00', 'balance' => '56000.00', 'above_price' => false]);
    $save(['deposit_type' => 'fixed', 'deposit_value' => 20000])->assertOk()->assertJsonPath('deposit', ['type' => 'fixed', 'value' => '20000.00', 'amount' => '20000.00', 'balance' => '60000.00', 'above_price' => false]);
    // Guardar otra cosa no lo toca.
    $save(['description' => 'Nueva'])->assertOk()->assertJsonPath('deposit.type', 'fixed')->assertJsonPath('deposit.amount', '20000.00');

    foreach ([['percent', 5], ['percent', 95], ['percent', 30.5], ['percent', null], ['fixed', 0], ['fixed', 80000], ['fixed', 90000], ['fixed', null]] as [$type, $value]) {
        $save(['deposit_type' => $type, 'deposit_value' => $value])->assertUnprocessable()->assertJsonValidationErrors('deposit_value');
    }
    // Sin escribir el valor, la pantalla dice qué falta (y no el nombre del campo).
    $save(['deposit_type' => 'percent', 'deposit_value' => null])->assertUnprocessable()->assertJsonPath('errors.deposit_value.0', 'Escribe cuánto paga para reservar.');
    $save(['deposit_type' => 'percent', 'deposit_value' => 'mucho'])->assertUnprocessable()->assertJsonPath('errors.deposit_value.0', 'El anticipo debe ser un número.');
    $save(['deposit_type' => 'mitad', 'deposit_value' => 1])->assertUnprocessable()->assertJsonValidationErrors('deposit_type');
    expect($service->refresh()->only(['deposit_type', 'deposit_value']))->toBe(['deposit_type' => 'fixed', 'deposit_value' => '20000.00']);

    // Bajar el precio por debajo del valor fijo no se bloquea: cobra todo y la tarjeta lo dice.
    $save(['price' => 15000])->assertOk()->assertJsonPath('deposit', ['type' => 'fixed', 'value' => '20000.00', 'amount' => '15000.00', 'balance' => '0.00', 'above_price' => true]);
    // «Todo» borra el valor.
    $save(['deposit_type' => 'full'])->assertOk()->assertJsonPath('deposit.value', null);
    expect($service->refresh()->deposit_value)->toBeNull();
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/bookings/services", ['name' => 'Otro', 'duration_min' => 30, 'price' => 50000, 'payment_mode' => 'before', 'deposit_type' => 'percent', 'deposit_value' => 50])
        ->assertSuccessful()->assertJsonPath('deposit.amount', '25000.00');
});
