<?php

use App\Domain\Bookings\Exceptions\PackageEmpty;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackageExpiry;
use App\Domain\Bookings\Packages\PackageFigures;
use App\Domain\Bookings\Packages\PackageLedger;
use App\Domain\Bookings\Packages\PackagePrices;
use App\Domain\Bookings\Packages\PackageTexts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/PackageFixtures.php';
require_once __DIR__.'/BookingRulesFixtures.php';

/*
 * El libro de un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §6.1): lo único que mueve las sesiones. Nunca baja de cero, cada
 * cita usa una y la devuelve una vez, y repetir cualquier paso no cambia nada.
 */
beforeEach(function () {
    packageSetup($this);
    $this->ledger = fn (Closure $do) => bookingIn($this->ws, fn () => $do(app(PackageLedger::class)));
    // Una cita suelta, sin pasar por la agenda: aquí solo importa el libro.
    $this->cita = fn (string $at = '2027-01-10 10:00', ?PackagePurchase $p = null): Appointment => bookingIn($this->ws, function () use ($at, $p) {
        $a = rulesAppointment($this->ws, $this->service, $this->ana, $at);
        $a->forceFill(['payment_status' => 'package', 'package_purchase_id' => $p?->id])->save();

        return $a;
    });
    $this->use = function (PackagePurchase $p, string $at = '2027-01-10 10:00'): Appointment {
        $a = ($this->cita)($at, $p);
        ($this->ledger)(fn (PackageLedger $l) => $l->use($p, $a));

        return $a;
    };
});

it('comprar, usar y devolver: la copia siempre es la suma del libro y repetir no cambia nada', function () {
    $p = packageManual($this);
    expect(packageOf($p))->toBe(['active', 10])->and($p->expires_at->toIso8601ZuluString())->toBe('2027-04-05T04:59:59Z'); // 90 días, el final del 4 de abril en Bogotá

    $a = ($this->use)($p);
    ($this->ledger)(fn (PackageLedger $l) => $l->use($p, $a)); // un reintento
    expect(packageOf($p))->toBe(['active', 9]);
    $back = ($this->ledger)(fn (PackageLedger $l) => [$l->giveBack($a, byBusiness: false), $l->giveBack($a, byBusiness: true)]);
    expect($back)->toBe([true, false])->and(packageOf($p))->toBe(['active', 10])
        ->and(packageLedgerOf($p))->toBe([['purchase', 10], ['use', -1], ['return', 1]])
        ->and((int) DB::table('package_movements')->where('purchase_id', $p->id)->sum('amount'))->toBe($p->remaining);

    // Una cita que nunca usó una sesión no devuelve nada.
    expect(($this->ledger)(fn (PackageLedger $l) => $l->giveBack(($this->cita)('2027-01-11 10:00', $p), byBusiness: true)))->toBeFalse()->and(packageOf($p))->toBe(['active', 10]);
});

it('la última: con dos a la vez, una se queda con ella y la otra recibe que ya no hay', function () {
    $p = packageManual($this, ['alreadyUsed' => 9]);
    $stale = bookingIn($this->ws, fn () => PackagePurchase::query()->findOrFail($p->id)); // la que leyó el otro antes
    ($this->use)($p);
    expect($stale->remaining)->toBe(1)->and(fn () => ($this->use)($stale, '2027-01-11 10:00'))->toThrow(PackageEmpty::class)
        ->and(packageOf($p))->toBe(['used', 0])->and(packageLedgerOf($p))->toBe([['purchase', 10], ['adjust', -9], ['use', -1]]);
});

it('la base no deja dos movimientos de la misma cita y el libro no se edita', function () {
    $p = packageManual($this);
    $a = ($this->use)($p);
    $row = ['workspace_id' => $this->ws->id, 'purchase_id' => $p->id, 'kind' => 'use', 'amount' => -1, 'appointment_id' => $a->id];
    expect(fn () => bookingIn($this->ws, fn () => PackageMovement::query()->create($row)))->toThrow(Exception::class)
        ->and(fn () => bookingIn($this->ws, fn () => PackageMovement::query()->firstOrFail()->update(['amount' => 5])))->toThrow(LogicException::class);
});

it('el equipo suma y quita sesiones, nunca por debajo de cero ni sobre un número que ya cambió', function () {
    $p = packageManual($this, ['alreadyUsed' => 8]);
    $adjust = fn (int $n, ?int $expected = null) => ($this->ledger)(fn (PackageLedger $l) => $l->adjust($p, $n, 'Cortesía', $this->owner->id, $expected));
    $adjust(3, 2);
    expect(packageOf($p))->toBe(['active', 5]);
    expect(fn () => $adjust(1, 2))->toThrow(InvalidArgumentException::class, 'Las sesiones cambiaron')
        ->and(fn () => $adjust(-6))->toThrow(InvalidArgumentException::class, 'Solo le quedan 5 sesiones.')
        ->and(fn () => $adjust(0))->toThrow(InvalidArgumentException::class)->and(fn () => $adjust(1000))->toThrow(InvalidArgumentException::class);
    $adjust(-5);
    expect(packageOf($p))->toBe(['used', 0]);
    $adjust(1); // y vuelve a servir
    expect(packageOf($p))->toBe(['active', 1]);
});

it('las cifras cuadran siempre: total = usadas + disponibles + perdidas', function () {
    $check = function (PackagePurchase $p, array $want): void {
        $f = bookingIn($this->ws, fn () => PackageFigures::of($p->refresh()));
        expect($f)->toBe(array_combine(['total', 'available', 'lost', 'used'], $want))->and($f['used'] + $f['available'] + $f['lost'])->toBe($f['total']);
    };
    $p = packageManual($this, ['alreadyUsed' => 3]);
    $check($p, [10, 7, 0, 3]);
    $a = ($this->use)($p);
    $check($p, [10, 6, 0, 4]);
    expect(bookingIn($this->ws, fn () => [PackageTexts::left($p), PackageTexts::position($a)]))->toBe(['Te quedan 6 de 10.', 'Es la 4 de 10 de tu paquete.']);
    // Una cita anterior a esa pasa a ser la 4 y la otra, la 5.
    $b = ($this->use)($p, '2027-01-08 10:00');
    expect(bookingIn($this->ws, fn () => [PackageTexts::position($b), PackageTexts::position($a)]))->toBe(['Es la 4 de 10 de tu paquete.', 'Es la 5 de 10 de tu paquete.']);
    ($this->ledger)(fn (PackageLedger $l) => $l->adjust($p, 5, 'Regalo', $this->owner->id)); // -3 de antes y +5: el total sube 2
    $check($p, [12, 10, 0, 2]);
});

it('vence una vez y lo que quedaba se pierde; cambiarle la fecha lo devuelve', function () {
    $p = packageManual($this, ['alreadyUsed' => 6]);
    expect(($this->ledger)(fn (PackageLedger $l) => $l->expire($p)))->toBeFalse();
    $this->travelTo(CarbonImmutable::parse('2027-04-05 00:00:00', 'America/Bogota'));
    expect(($this->ledger)(fn (PackageLedger $l) => [$l->expire($p), $l->expire($p)]))->toBe([true, false])
        ->and(packageOf($p))->toBe(['expired', 0])->and(bookingIn($this->ws, fn () => PackageFigures::of($p)))->toBe(['total' => 10, 'available' => 0, 'lost' => 4, 'used' => 6])
        ->and(PackageTexts::left($p, bookingIn($this->ws, fn () => PackageFigures::of($p))))->toBe('Usaste 6 de 10.')
        ->and(fn () => ($this->use)($p, '2027-04-06 10:00'))->toThrow(PackageEmpty::class)
        ->and(fn () => ($this->ledger)(fn (PackageLedger $l) => $l->adjust($p, 1, 'x', $this->owner->id)))->toThrow(InvalidArgumentException::class, 'ya venció');

    ($this->ledger)(fn (PackageLedger $l) => $l->moveExpiry($p, PackageLedger::endOfDay($this->ws, CarbonImmutable::parse('2027-05-01', 'America/Bogota')), 'Estuvo enferma', $this->owner->id));
    expect(packageOf($p))->toBe(['active', 4])->and($p->expires_at->toIso8601ZuluString())->toBe('2027-05-02T04:59:59Z')
        ->and(fn () => ($this->ledger)(fn (PackageLedger $l) => $l->moveExpiry($p, now()->subDay(), 'x', $this->owner->id)))->toThrow(InvalidArgumentException::class);
    ($this->ledger)(fn (PackageLedger $l) => $l->moveExpiry($p, null, 'Sin límite', $this->owner->id));
    expect($p->refresh()->expires_at)->toBeNull();
});

it('una sesión que vuelve cuando ya venció: 30 días si la cancela el negocio, nada si la cancela el cliente', function () {
    $p = packageManual($this, ['alreadyUsed' => 5]);
    [$a, $b] = [($this->use)($p, '2027-04-03 10:00'), ($this->use)($p, '2027-04-04 10:00')];
    $this->travelTo(CarbonImmutable::parse('2027-04-10 09:00', 'America/Bogota')); // la tarea de cada hora no ha pasado
    expect(($this->ledger)(fn (PackageLedger $l) => $l->giveBack($a, byBusiness: false)))->toBeFalse()->and(packageOf($p))->toBe(['expired', 0]);
    expect(($this->ledger)(fn (PackageLedger $l) => $l->giveBack($b, byBusiness: true)))->toBeTrue()
        ->and(packageOf($p))->toBe(['active', 1])->and($p->expires_at->toIso8601ZuluString())->toBe('2027-05-11T04:59:59Z')
        ->and(packageLedgerOf($p))->toBe([['purchase', 10], ['adjust', -5], ['use', -1], ['use', -1], ['expire', -3], ['return', 1]]);
});

it('devolverlo deja las disponibles en 0 y nada lo mueve después', function () {
    $p = packageManual($this);
    $a = ($this->use)($p);
    expect(($this->ledger)(fn (PackageLedger $l) => [$l->refund($p, '405000.00', $this->owner->id), $l->refund($p, '1.00', $this->owner->id)]))->toBe([true, false])
        ->and(packageOf($p))->toBe(['refunded', 0])->and($p->refunded_amount)->toBe('405000.00')
        ->and(($this->ledger)(fn (PackageLedger $l) => $l->giveBack($a, byBusiness: true)))->toBeFalse()
        ->and(fn () => ($this->ledger)(fn (PackageLedger $l) => $l->adjust($p, 1, 'x', $this->owner->id)))->toThrow(InvalidArgumentException::class, 'ya se devolvió')
        ->and(fn () => ($this->use)($p, '2027-01-12 10:00'))->toThrow(PackageEmpty::class);
});

it('lo que sale cada sesión, lo que ahorra y lo que se propone devolver se calculan hacia abajo', function () {
    expect(PackagePrices::perSession('450000', 10, 'COP'))->toBe('45000.00')->and(PackagePrices::perSession('100000', 3, 'COP'))->toBe('33333.00')->and(PackagePrices::perSession('100', 3, 'USD'))->toBe('33.33')
        ->and(PackagePrices::savings($this->package, [$this->service], 'COP'))->toBe('5000.00');
    $this->package->price = '500000';
    expect(PackagePrices::savings($this->package, [$this->service], 'COP'))->toBeNull('no hay ahorro');
    $this->package->refresh();
    $this->service->price = null;
    expect(PackagePrices::savings($this->package, [$this->service], 'COP'))->toBeNull('sin precio no se compara');

    $p = packageManual($this, ['alreadyUsed' => 7, 'amount' => '100000']);
    expect(bookingIn($this->ws, fn () => PackagePrices::refund($p)))->toBe('30000.00');
    ($this->ledger)(fn (PackageLedger $l) => $l->adjust($p, 90, 'Regalo', $this->owner->id));
    expect(bookingIn($this->ws, fn () => PackagePrices::refund($p)))->toBe('100000.00', 'nunca más de lo que pagó');
});

it('los avisos de «por vencer» van de 30 a 1 día', function () {
    $mark = fn (string $until) => PackageExpiry::mark(CarbonImmutable::parse($until, 'America/Bogota'));
    expect($mark('2027-02-20 23:59:59'))->toBeNull()->and($mark('2027-02-03 23:59:59'))->toBe(30)->and($mark('2027-01-19 23:59:59'))->toBe(15)
        ->and($mark('2027-01-11 23:59:59'))->toBe(7)->and($mark('2027-01-07 23:59:59'))->toBe(3)->and($mark('2027-01-05 23:59:59'))->toBe(1);
});
