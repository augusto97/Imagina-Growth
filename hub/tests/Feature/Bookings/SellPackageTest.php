<?php

use App\Domain\Bookings\Exceptions\PackageNotSellable;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\ApplyPackagePayment;
use App\Domain\Bookings\Packages\PackageLedger;
use App\Domain\Bookings\Packages\PackagePrices;
use App\Domain\Bookings\Packages\RefundPackage;
use App\Domain\Payments\Actions\ReversePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/PackageFixtures.php';

/*
 * Vender un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §3 y §6.2): con un enlace o registrándolo, pagado tarde, dos veces,
 * devuelto completo o en parte. El dinero cuenta una sola vez, al vender.
 */
beforeEach(function () {
    packageSetup($this);
    $this->refund = fn (PackagePurchase $p, string $amount) => bookingIn($this->ws, fn () => app(RefundPackage::class)->handle($this->ws, $p, $amount, 'Se mudó', $this->owner->id));
});

it('con un enlace: no sirve hasta que paga; al pagar queda activo una vez, con su copia, su mensaje y su venta', function () {
    $sale = packageLink($this);
    expect($sale->created)->toBeTrue()->and(packageOf($sale->purchase))->toBe(['pending', 0])
        ->and($sale->link->only(['kind', 'concept', 'amount', 'currency', 'created_via', 'booking_id', 'balance_for', 'package_purchase_id']))
        ->toBe(['kind' => 'payment', 'concept' => 'Paquete: 10 clases de yoga', 'amount' => '450000.00', 'currency' => 'COP', 'created_via' => 'booking', 'booking_id' => null, 'balance_for' => null, 'package_purchase_id' => $sale->purchase->id])
        ->and(packageMoney($this))->toBe('0.00');

    paidPay($this, $sale->link);
    paidNotify($this)->assertOk(); // la pasarela avisa dos veces
    bookingIn($this->ws, fn () => ApplyPackagePayment::dispatchSync($this->ws->id, $sale->link->id)); // y el trabajo se repite
    $p = $sale->purchase->refresh();
    expect(packageOf($p))->toBe(['active', 10])->and($p->only(['name', 'sessions', 'price', 'currency', 'return_hours', 'counts', 'via']))
        ->toBe(['name' => '10 clases de yoga', 'sessions' => 10, 'price' => '450000.00', 'currency' => 'COP', 'return_hours' => 24, 'counts' => true, 'via' => 'booking'])
        ->and($p->expires_at->toIso8601ZuluString())->toBe('2027-04-05T04:59:59Z')
        ->and(packageLedgerOf($p))->toBe([['purchase', 10]])->and(packageMoney($this))->toBe('450000.00')
        ->and(paidAudits($this, 'package.'))->toBe(['package.link', 'package.sold'])->and(packageEvents($this))->toBe(['package.purchased'])
        ->and(paidMails($this))->toBe(['Ya tienes tu paquete: 10 clases de yoga'])->and(packageNotices())->toBe([]);
    $event = json_decode($this->chRows($this->ws, "SELECT toJSONString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'package.purchased'")[0]['p'], true);
    expect($event)->toMatchArray(['purchase_id' => $p->publicId(), 'package_id' => $this->package->publicId(), 'package_name' => '10 clases de yoga', 'amount' => '450000.00', 'source' => 'booking'])
        ->and((string) json_encode($event))->not->toContain('ana@');
});

it('pedirlo otra vez da el mismo enlace; si el paquete cambió, cierra el viejo y hace otro', function () {
    $first = packageLink($this);
    $again = packageLink($this);
    expect($again->created)->toBeFalse()->and($again->link->id)->toBe($first->link->id)->and($this->mp->created())->toBe(1);

    $this->package->forceFill(['price' => '480000'])->save();
    $new = packageLink($this);
    expect($new->created)->toBeTrue()->and($new->link->id)->not->toBe($first->link->id)->and($new->link->amount)->toBe('480000.00')->and($this->mp->closed())->toBe([$first->link->external_id]);

    // Repetir el mismo formulario, aunque el paquete cambie, devuelve la misma venta.
    $id = (string) Str::uuid();
    $one = packageLink($this, contact: $this->luis, more: ['clientId' => $id]);
    $this->package->forceFill(['price' => '490000'])->save();
    expect(packageLink($this, contact: $this->luis, more: ['clientId' => $id])->purchase->id)->toBe($one->purchase->id);
});

it('si paga tarde, igual recibe lo que compró, con el precio y las reglas de ese día', function () {
    $sale = packageLink($this);
    $this->package->forceFill(['sessions' => 4, 'valid_days' => 30, 'archived_at' => now()])->save();
    $this->travel(5)->days();
    $this->artisan('igr:payments:check')->assertSuccessful();
    expect($sale->link->refresh()->status)->toBe('expired');
    paidPay($this, $sale->link);
    $p = $sale->purchase->refresh();
    expect(packageOf($p))->toBe(['active', 10])->and($p->expires_at->toIso8601ZuluString())->toBe('2027-04-10T04:59:59Z')->and(packageMoney($this))->toBe('450000.00');
});

it('si paga el enlace viejo y el nuevo, los dos quedan activos y se le avisa al equipo', function () {
    $old = packageLink($this);
    $this->package->forceFill(['price' => '480000'])->save();
    $new = packageLink($this);
    paidPay($this, $new->link, '9001');
    expect(packageNotices())->toBe([]);
    paidPay($this, $old->link, '9002');
    expect(packageOf($old->purchase))->toBe(['active', 10])->and(packageOf($new->purchase))->toBe(['active', 10])->and(packageMoney($this))->toBe('930000.00')
        ->and(packageNotices())->toHaveCount(1);
});

it('dos pagos del mismo enlace: un solo paquete, una sola venta y el equipo sabe que hay que devolver uno', function () {
    $sale = packageLink($this);
    paidPay($this, $sale->link, '9001');
    paidPay($this, $sale->link, '9002');
    expect(packageOf($sale->purchase))->toBe(['active', 10])->and(packageLedgerOf($sale->purchase))->toBe([['purchase', 10]])->and(packageMoney($this))->toBe('450000.00')
        ->and($sale->link->refresh()->review_reason)->toBe('duplicate')->and(packageNotices('payment.'))->not->toBe([]);
});

it('no se vende con enlace si está en pausa, sin servicios activos, sin cuenta o en otra moneda, ni si falla la pasarela', function () {
    $reason = function (): string {
        try {
            packageLink($this);
        } catch (PackageNotSellable $e) {
            return $e->reason;
        }

        return 'sold';
    };
    $this->package->forceFill(['active' => false])->save();
    expect($reason())->toBe('paused');
    $this->package->forceFill(['active' => true, 'archived_at' => now()])->save();
    expect($reason())->toBe('paused');
    $this->package->forceFill(['archived_at' => null])->save();
    $this->service->forceFill(['active' => false])->save();
    expect($reason())->toBe('services');
    $this->service->forceFill(['active' => true])->save();
    $this->account->forceFill(['currency' => 'MXN'])->save();
    expect($reason())->toBe('currency');
    $this->account->forceFill(['currency' => 'COP', 'status' => 'disabled'])->save();
    expect($reason())->toBe('account');
    $this->account->forceFill(['status' => 'active'])->save();
    $this->mp->down = true;
    expect(fn () => packageLink($this))->toThrow(PaymentLinkFailed::class)
        ->and(bookingIn($this->ws, fn () => [PackagePurchase::query()->count(), PaymentLink::query()->count()]))->toBe([0, 0]);
});

it('registrado hoy: un cobro en el negocio, activo de una vez, sin escribirle al cliente; repetirlo no vende otro', function () {
    $id = (string) Str::uuid();
    $p = packageManual($this, ['method' => 'transfer', 'note' => 'Pagó en la recepción', 'clientId' => $id]);
    $again = packageManual($this, ['clientId' => $id]);
    $link = packageCharges($this)[0];
    expect($again->id)->toBe($p->id)->and(packageCharges($this))->toHaveCount(1)->and(packageOf($p))->toBe(['active', 10])
        ->and($link->only(['provider', 'status', 'amount', 'paid_amount', 'payment_method', 'created_by', 'package_purchase_id', 'url']))
        ->toBe(['provider' => 'manual', 'status' => 'paid', 'amount' => '450000.00', 'paid_amount' => '450000.00', 'payment_method' => 'transfer', 'created_by' => $this->marketing->id, 'package_purchase_id' => $p->id, 'url' => null])
        ->and(packageMoney($this))->toBe('450000.00')->and(paidMails($this))->toBe([])->and(packageEvents($this))->toBe(['package.purchased'])
        ->and(paidAudits($this, 'package.'))->toBe(['package.registered'])->and(packageNotices('payment.'))->toBe([]);
});

it('uno de antes que no cuenta como venta no crea ningún cobro ni dispara nada', function () {
    $p = packageManual($this, ['paidOn' => CarbonImmutable::parse('2026-12-10'), 'alreadyUsed' => 3, 'counts' => false]);
    expect(packageOf($p))->toBe(['active', 7])->and($p->counts)->toBeFalse()->and($p->payment_link_id)->toBeNull()->and(packageCharges($this))->toBe([])
        ->and($p->expires_at->toIso8601ZuluString())->toBe('2027-03-11T04:59:59Z')->and(packageLedgerOf($p))->toBe([['purchase', 10], ['adjust', -3]])
        ->and(packageMoney($this))->toBe('0.00')->and(packageEvents($this))->toBe([])->and(bookingIn($this->ws, fn () => Lead::query()->count()))->toBe(0);
    // Un regalo tampoco es una venta, aunque se diga que cuenta.
    $gift = packageManual($this, ['amount' => '0', 'method' => 'other'], contact: $this->luis);
    expect($gift->counts)->toBeFalse()->and(packageOf($gift))->toBe(['active', 10])->and(packageCharges($this))->toBe([]);
});

it('uno de antes que sí cuenta suma en su día y no gana el lead de hoy ni dispara automatizaciones', function () {
    $lead = bookingIn($this->ws, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'origin' => 'whatsapp', 'stage' => 'new']));
    $p = packageManual($this, ['paidOn' => CarbonImmutable::parse('2026-12-10')]);
    expect($p->counts)->toBeTrue()->and($p->paid_at->toIso8601ZuluString())->toBe('2026-12-10T17:00:00Z')->and(packageMoney($this))->toBe('0.00')
        ->and($lead->refresh()->won_at)->toBeNull()->and($this->chRows($this->ws, "SELECT event FROM events WHERE workspace_id = {workspace_id:UInt32} AND event IN ('package.purchased', 'payment_link.paid')"))->toBe([]);
});

it('no deja registrar datos que no cuadran, y no queda nada a medias', function (array $sale, string $field) {
    expect(fn () => packageManual($this, $sale))->toThrow(function (ValidationException $e) use ($field) {
        expect(array_keys($e->errors()))->toBe([$field]);
    });
    expect(bookingIn($this->ws, fn () => PackagePurchase::query()->count()))->toBe(0)->and(packageCharges($this))->toBe([]);
})->with([
    'usó todas' => [['alreadyUsed' => 10], 'already_used'],
    'pagó mañana' => [['paidOn' => CarbonImmutable::parse('2027-01-05')], 'paid_on'],
    'ya venció' => [['paidOn' => CarbonImmutable::parse('2026-08-01')], 'expires_on'],
    'vence ayer' => [['expiresOn' => CarbonImmutable::parse('2027-01-03')], 'expires_on'],
]);

it('la pasarela lo devuelve completo: quedan 0 sesiones, deja de contar y las citas se quedan, con aviso', function () {
    $p = packageBought($this);
    $a = packageBook($this)->appointment;
    $link = $p->refresh()->payment_link_id;
    paidPayment($this, PaymentLink::withoutWorkspaceScope()->findOrFail($link), '9001', ['status' => 'refunded', 'transaction_amount_refunded' => 450000]);
    paidNotify($this)->assertOk();
    paidNotify($this)->assertOk();
    expect(packageOf($p))->toBe(['refunded', 0])->and($p->refunded_amount)->toBe('450000.00')->and(packageMoney($this))->toBe('0.00')
        ->and($a->refresh()->status)->toBe('booked')->and(packageNotices())->toHaveCount(1)->and(paidAudits($this, 'package.refunded'))->toHaveCount(1);
});

it('el equipo devuelve una parte: la venta queda por lo que se quedó el negocio y el paquete se cierra', function () {
    $p = packageBought($this);
    packageBook($this);
    expect(bookingIn($this->ws, fn () => [PackagePrices::refund($p->refresh()), PackagePrices::kept($p)]))->toBe(['405000.00', '450000.00']);
    expect(fn () => ($this->refund)($p, '450001'))->toThrow(ValidationException::class)->and(packageOf($p))->toBe(['active', 9]);
    ($this->refund)($p, '405000');
    $link = packageCharges($this)[0];
    expect(packageOf($p))->toBe(['refunded', 0])->and($p->refunded_amount)->toBe('405000.00')->and($link->only(['status', 'amount', 'paid_amount']))->toBe(['status' => 'paid', 'amount' => '450000.00', 'paid_amount' => '45000.00'])
        ->and(packageMoney($this))->toBe('45000.00')->and((float) (bookingIn($this->ws, fn () => Lead::query()->first())->value_ws ?? 45000))->toBe(45000.0)
        ->and(fn () => ($this->refund)($p, '1'))->toThrow(InvalidArgumentException::class, 'ya se devolvió')->and(packageMoney($this))->toBe('45000.00');
});

it('el equipo devuelve todo, o cierra el paquete sin devolver nada', function () {
    $p = packageManual($this);
    ($this->refund)($p, '450000');
    expect(packageOf($p))->toBe(['refunded', 0])->and(packageCharges($this)[0]->status)->toBe('refunded')->and(packageMoney($this))->toBe('0.00')->and(paidAudits($this, 'package.refunded'))->toHaveCount(1);
    $q = packageManual($this, contact: $this->luis);
    ($this->refund)($q, '0');
    expect(packageOf($q))->toBe(['refunded', 0])->and(packageMoney($this))->toBe('450000.00');
    // Uno que no contaba guarda lo que se devolvió sin mover ninguna cifra.
    $old = packageManual($this, ['counts' => false, 'amount' => '300000']);
    ($this->refund)($old, '300000');
    expect($old->refresh()->refunded_amount)->toBe('300000.00')->and(packageMoney($this))->toBe('450000.00');
});

it('un pago que llegó y la compra no vio, o una devolución, los retoma la tarea de cada hora', function () {
    $sale = packageLink($this);
    // El pago quedó anotado, pero el trabajo que activa el paquete se perdió.
    PaymentLink::withoutWorkspaceScope()->whereKey($sale->link->id)->update(['status' => 'paid', 'paid_amount' => '450000', 'paid_at' => now(), 'updated_at' => now()->subMinutes(5)]);
    $this->artisan('igr:bookings:packages')->assertSuccessful();
    expect(packageOf($sale->purchase))->toBe(['active', 10]);
    bookingIn($this->ws, fn () => app(ReversePaymentLink::class)->byTeam($sale->link->refresh(), $this->owner->id));
    expect(packageOf($sale->purchase))->toBe(['refunded', 0]);
    bookingIn($this->ws, fn () => expect(app(PackageLedger::class)->open($sale->purchase, now()))->toBeFalse());
});
