<?php

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Exceptions\BookingNotAllowed;
use App\Domain\Bookings\Exceptions\PackageExpires;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackageLedger;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Services\Leads\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/PackageFixtures.php';
require_once __DIR__.'/BookingRulesFixtures.php';

/*
 * Usar un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §4): cada cita gasta una sesión al agendarse, cancelar a tiempo la devuelve,
 * mover no gasta otra y nadie usa el paquete de otra persona.
 */
beforeEach(function () {
    packageSetup($this);
    $this->decide = fn (string $identity = 'link', ?string $place = 'link', $service = null, $contact = null): BookingDecision => bookingIn($this->ws,
        fn () => app(BookingRules::class)->decide($this->ws, $service ?? $this->service, $contact ?? $this->ana, $identity, $place));
    $this->change = fn () => app(ChangeAppointment::class);
    $this->cancel = fn (Appointment $a, string $by = 'contact') => bookingIn($this->ws, fn () => ($this->change)()->cancel($this->ws, $a->refresh(), $by));
    $this->reason = function (Closure $do): ?string {
        try {
            $do();
        } catch (BookingNotAllowed $e) {
            return $e->decision->reason;
        }

        return null;
    };
});

it('agendar gasta una sesión, no cobra, no crea un lead y dice cuántas quedan', function () {
    $this->service->forceFill(['payment_mode' => 'before'])->save();
    $p = packageManual($this);
    $before = packageMoney($this);
    $outcome = packageBook($this);
    expect($outcome->kind)->toBe('booked');
    $a = packageAppointment($this, $outcome);
    expect($a->only(['status', 'payment_status', 'package_purchase_id', 'price', 'currency', 'payment_link_id', 'total', 'lead_id']))
        ->toBe(['status' => 'booked', 'payment_status' => 'package', 'package_purchase_id' => $p->id, 'price' => null, 'currency' => null, 'payment_link_id' => null, 'total' => null, 'lead_id' => null])
        ->and(packageOf($p))->toBe(['active', 9])->and(packageMoney($this))->toBe($before)
        ->and(bookingIn($this->ws, fn () => [Lead::query()->where('origin', 'booking')->count(), BookingHold::query()->count()]))->toBe([0, 0]);
    $booked = json_decode($this->chRows($this->ws, "SELECT toJSONString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'appointment.booked'")[0]['p'], true);
    $used = json_decode($this->chRows($this->ws, "SELECT toJSONString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'package.used'")[0]['p'], true);
    expect($booked)->toMatchArray(['package_id' => $this->package->publicId(), 'sessions_left' => 9])->not->toHaveKeys(['paid', 'price'])
        ->and($used)->toMatchArray(['purchase_id' => $p->publicId(), 'appointment_id' => $a->publicId(), 'sessions_left' => 9]);
});

it('lo que alguien escribe en la página nunca usa el paquete de otra persona', function () {
    packageManual($this);
    $decision = ($this->decide)('typed', 'page');
    expect($decision->payment)->toBe('none')->and($decision->package())->toBeNull();
    $a = packageAppointment($this, packageBook($this, request: ['identity' => 'typed', 'channel' => 'page']));
    expect($a->payment_status)->toBeNull()->and($a->package_purchase_id)->toBeNull();
    // Ni Luis usa el de Ana, aunque sepamos quién es.
    expect(($this->decide)(contact: $this->luis)->payment)->toBe('none');
    foreach (['chat' => 'chat', 'link' => 'link', 'team' => 'panel'] as $identity => $place) {
        expect(($this->decide)($identity, $place)->payment)->toBe('package', $identity);
    }
});

it('va después de «No lo pagan» y antes de «Se paga antes»; con la restricción o los cobros caídos, igual sirve', function () {
    $this->service->forceFill(['payment_mode' => 'before', 'free_rule' => ['tags' => ['vip']]])->save();
    packageManual($this);
    $d = ($this->decide)();
    expect([$d->allowed, $d->payment, $d->otherwise->payment, $d->otherwise->amount])->toBe([true, 'package', 'before', '50000.00']);
    // Los cobros se desconectaron: ella ya pagó su sesión.
    $this->account->forceFill(['status' => 'disabled'])->save();
    expect(($this->decide)()->allowed)->toBeTrue()->and(($this->decide)(contact: $this->luis)->reason)->toBe('payment_off');
    bookingIn($this->ws, fn () => $this->ana->forceFill(['tags' => ['vip']])->save());
    expect(($this->decide)()->payment)->toBe('free', 'a quien no paga no se le gasta una sesión');
    bookingIn($this->ws, fn () => $this->ana->forceFill(['tags' => []])->save());

    $this->service->forceFill(['access' => 'restricted', 'access_rule' => ['tags' => ['socios']], 'on_page' => false])->save();
    expect([($this->decide)()->allowed, ($this->decide)(contact: $this->luis)->reason])->toBe([true, 'restricted']);
    $this->service->forceFill(['on_chat' => false])->save();
    expect(($this->decide)('chat', 'chat')->reason)->toBe('place')->and(($this->decide)()->allowed)->toBeTrue();
    $this->service->forceFill(['active' => false])->save();
    expect(($this->decide)()->reason)->toBe('inactive');
});

it('un máximo «una sola vez» no frena las sesiones que ya pagó; uno por días sí', function () {
    $this->service->forceFill(['max_per_contact' => 1])->save();
    packageManual($this);
    packageBook($this);
    expect(packageBook($this, $this->at->addDay())->kind)->toBe('booked');
    // Y las del paquete no le gastan la suelta.
    expect(bookingIn($this->ws, fn () => app(BookingRules::class)->reachedMax($this->service, $this->ana)))->toBeFalse();
    $this->service->forceFill(['max_per_contact_days' => 7])->save();
    expect(($this->reason)(fn () => packageBook($this, $this->at->addDays(2))))->toBe('max_reached');
});

it('con dos paquetes, primero el que vence antes; uno de otro servicio, vencido o devuelto no sirve', function () {
    $later = packageManual($this, ['alreadyUsed' => 8]);
    $sooner = packageManual($this, ['alreadyUsed' => 9, 'expiresOn' => CarbonImmutable::parse('2027-02-01')]);
    $never = packageManual($this, ['alreadyUsed' => 9], packageFor($this, ['name' => 'Sin fecha', 'valid_days' => null]));
    $massage = bookingService($this->ws, ['name' => 'Masaje', 'slug' => 'masaje', 'price' => '90000']);
    $other = packageManual($this, [], packageFor($this, ['name' => '4 masajes', 'sessions' => 4], $massage));
    $used = [];
    foreach (range(0, 3) as $i) {
        $used[] = packageAppointment($this, packageBook($this, $this->at->addHours(-$i)))->package_purchase_id;
    }
    expect($used)->toBe([$sooner->id, $later->id, $later->id, $never->id])->and(packageOf($other))->toBe(['active', 4]);
    // Sin ninguno que sirva, agenda como siempre.
    expect(packageAppointment($this, packageBook($this, $this->at->addDay()))->payment_status)->toBeNull();

    $fresh = packageManual($this);
    bookingIn($this->ws, fn () => app(PackageLedger::class)->refund($fresh, '0'));
    expect(($this->decide)()->payment)->toBe('none');
    packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-01-10')]);
    expect(($this->decide)()->payment)->toBe('package');
    $this->travelTo(CarbonImmutable::parse('2027-01-11 00:00', 'America/Bogota')); // venció y la tarea de cada hora no ha pasado
    expect(($this->decide)()->payment)->toBe('none');
});

it('no deja agendar después de que vence, salvo que el negocio lo permita o lo decida el equipo', function () {
    $p = packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-01-07')]);
    $late = CarbonImmutable::parse('2027-01-08 10:00', 'America/Bogota');
    expect(($this->decide)()->bookableUntil()->toIso8601ZuluString())->toBe('2027-01-08T04:59:59Z')
        ->and(($this->reason)(fn () => packageBook($this, $late)))->toBe('package_expires')->and(packageOf($p))->toBe(['active', 10])->and(paidAppointments($this))->toBe([]);
    // «Sin usar el paquete» se agenda como si no lo tuviera.
    expect(packageAppointment($this, packageBook($this, $late, ['usePackage' => false]))->payment_status)->toBeNull()->and(packageOf($p))->toBe(['active', 10]);
    // El equipo, de todas formas.
    $forced = packageAppointment($this, packageBook($this, $late->addHours(2), ['identity' => 'team', 'channel' => 'manual', 'userId' => $this->owner->id, 'teamSlots' => true, 'skipRule' => true]));
    expect($forced->payment_status)->toBe('package')->and(packageOf($p))->toBe(['active', 9]);

    // Con dos, el que manda para saber hasta cuándo es el que vence de último.
    $longer = packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-01-08')]);
    $d = ($this->decide)()->at(CarbonImmutable::parse('2027-01-12 10:00', 'America/Bogota'));
    expect([$d->allowed, $d->reason, $d->lastPackage()->id])->toBe([false, 'package_expires', $longer->id]);

    $open = packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-01-07')], packageFor($this, ['name' => 'Flexible', 'book_after_expiry' => true]), $this->luis);
    expect(($this->decide)(contact: $this->luis)->bookableUntil())->toBeNull()
        ->and(packageAppointment($this, packageBook($this, $late->addHours(4), contact: $this->luis))->package_purchase_id)->toBe($open->id);
});

it('si usaron la última mientras tanto, la cita no queda; si tiene otro paquete, usa ese', function () {
    $p = packageManual($this, ['alreadyUsed' => 9]);
    $rules = app(BookingRules::class);
    $stale = ($this->decide)();
    packageBook($this);
    // La decisión que se tomó antes todavía ve una sesión.
    $this->app->instance(BookingRules::class, new class($stale) extends BookingRules
    {
        public function __construct(private BookingDecision $stale) {}

        public function decide($ws, $service, $contact, string $identity, ?string $place = null): BookingDecision
        {
            return $this->stale;
        }

        public function reachedMax($service, $contact): bool
        {
            return false;
        }
    });
    expect(($this->reason)(fn () => packageBook($this, $this->at->addDay())))->toBe('package_used')
        ->and(paidAppointments($this))->toHaveCount(1)->and(packageOf($p))->toBe(['used', 0]);
    $this->app->instance(BookingRules::class, $rules);
    expect(packageEvents($this))->toContain('package.finished');
});

it('si la hora ya no está, no se gasta ninguna', function () {
    $p = packageManual($this);
    packageBook($this, contact: $this->luis);
    expect(fn () => packageBook($this))->toThrow(SlotTaken::class)->and(packageOf($p))->toBe(['active', 10])->and(packageLedgerOf($p))->toBe([['purchase', 10]]);
});

it('cancelar: la sesión vuelve según quién y cuándo', function (string $by, int $hoursBefore, ?int $rule, bool $returns) {
    $this->package->forceFill(['return_hours' => $rule])->save();
    $p = packageManual($this);
    $a = packageAppointment($this, packageBook($this));
    // Cambiar la regla después no toca lo vendido.
    $this->package->forceFill(['return_hours' => 720])->save();
    $this->travelTo($this->at->subHours($hoursBefore)->subMinute());
    ($this->cancel)($a, $by);
    ($this->cancel)($a, $by); // dos toques
    expect($a->refresh()->only(['status', 'payment_status']))->toBe(['status' => 'cancelled', 'payment_status' => 'package'])
        ->and(packageOf($p))->toBe(['active', $returns ? 10 : 9])->and(packageMoney($this))->toBe('450000.00');
})->with([
    'el cliente a tiempo' => ['contact', 24, 24, true],
    'el cliente tarde' => ['contact', 3, 24, false],
    'el cliente, si la regla es «no la recupera»' => ['contact', 40, null, false],
    'el cliente, si la regla es a cualquier hora' => ['contact', 0, 0, true],
    'el negocio, a última hora' => ['staff', 0, null, true],
]);

it('mover no gasta otra; el cliente no la puede llevar después de que vence y el equipo sí', function () {
    $p = packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-01-07')]);
    $a = packageAppointment($this, packageBook($this));
    $move = fn (CarbonImmutable $to, string $by, bool $team = false) => bookingIn($this->ws, fn () => ($this->change)()->reschedule($this->ws, $a->refresh(), $to, $by, team: $team));
    $move($this->at->addDay(), 'contact');
    expect(packageOf($p))->toBe(['active', 9])->and(packageLedgerOf($p))->toBe([['purchase', 10], ['use', -1]]);
    expect(fn () => $move($this->at->addDays(2), 'contact'))->toThrow(PackageExpires::class, 'Tu paquete vence el 7 de enero. Elige una fecha antes.')
        ->and($a->refresh()->starts_at->toIso8601ZuluString())->toBe('2027-01-07T20:00:00Z');
    $move($this->at->addDays(2), 'staff', true);
    // Y desde ahí el cliente la puede acercar, aunque siga después del vencimiento.
    $move($this->at->addDays(2)->subHours(2), 'contact');
    expect($a->refresh()->starts_at->toIso8601ZuluString())->toBe('2027-01-08T18:00:00Z')->and(packageOf($p))->toBe(['active', 9]);
});

it('no asistir gasta la sesión y cumplirla no cambia nada', function () {
    $p = packageManual($this);
    [$a, $b] = [packageAppointment($this, packageBook($this)), packageAppointment($this, packageBook($this, $this->at->addDay()))];
    $this->travelTo($this->at->addDays(2));
    bookingIn($this->ws, function () use ($a, $b): void {
        ($this->change)()->mark($this->ws, $a, 'no_show');
        ($this->change)()->mark($this->ws, $b, 'completed');
    });
    expect(packageOf($p))->toBe(['active', 8])->and(packageMoney($this))->toBe('450000.00');
});

it('agendar sin cobrar o a quien no paga no gasta su paquete', function () {
    $this->service->forceFill(['payment_mode' => 'before'])->save();
    $p = packageManual($this);
    $a = packageAppointment($this, packageBook($this, request: ['identity' => 'team', 'channel' => 'manual', 'userId' => $this->owner->id, 'teamSlots' => true, 'waive' => true, 'waiveReason' => 'Cortesía']));
    expect($a->only(['payment_status', 'package_purchase_id']))->toBe(['payment_status' => 'waived', 'package_purchase_id' => null])->and(packageOf($p))->toBe(['active', 10]);
    // Sin usar el paquete, paga antes como los demás.
    expect(packageBook($this, $this->at->addDay(), ['usePackage' => false])->kind)->toBe('held')->and(packageOf($p))->toBe(['active', 10]);
});

it('cambiar o archivar el paquete no toca lo vendido', function () {
    $p = packageManual($this);
    $massage = bookingService($this->ws, ['name' => 'Masaje', 'slug' => 'masaje']);
    $this->package->forceFill(['name' => 'Otro', 'sessions' => 2, 'service_ids' => [$massage->id], 'archived_at' => now(), 'active' => false])->save();
    expect(packageBook($this)->kind)->toBe('booked')->and(packageOf($p))->toBe(['active', 9])->and(($this->decide)()->package()->name)->toBe('10 clases de yoga')
        ->and(($this->decide)(service: $massage)->payment)->toBe('none');
});

it('sin paquetes, las decisiones y las citas son las mismas y no se hace ninguna consulta de más a los movimientos', function () {
    $this->service->forceFill(['payment_mode' => 'before'])->save();
    DB::enableQueryLog();
    $d = ($this->decide)();
    $outcome = packageBook($this);
    $log = collect(DB::getQueryLog())->pluck('query');
    expect([$d->payment, $d->packages, $d->otherwise, $d->bookableUntil()])->toBe(['before', [], null, null])->and($outcome->kind)->toBe('held')
        ->and($log->filter(fn (string $q) => str_contains($q, 'package_movements'))->all())->toBe([])
        ->and(bookingIn($this->ws, fn () => PackagePurchase::query()->count()))->toBe(0)->and(packageEvents($this))->toBe([]);
});
