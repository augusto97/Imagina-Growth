<?php

use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackageLedger;
use App\Domain\Bookings\Packages\RefundPackage;
use App\Domain\Segments\Actions\RecomputeSegment;
use App\Domain\Segments\Jobs\EvaluateContactSegmentsJob;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Support\DependencyIndex;
use App\Domain\Segments\Support\PendingSegmentEvaluation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

require_once dirname(__DIR__).'/Bookings/PackageFixtures.php';

/*
 * Grupos por paquetes de sesiones (0.83.0, M04, dentro de `type: service`): tiene uno vigente, cuántas le quedan, vence en N días o menos y
 * ya terminó el suyo. Se recalculan al momento, también cuando el equipo ajusta o devuelve (que no son eventos).
 */
beforeEach(function () {
    packageSetup($this);
    $this->rosa = bookingContact($this->ws, ['first_name' => 'Rosa', 'last_name' => 'Díaz', 'email' => 'rosa@example.com', 'phone' => '+573001112233']);
    $this->eva = bookingContact($this->ws, ['first_name' => 'Eva', 'last_name' => 'Paz', 'email' => 'eva@example.com', 'phone' => '+573001112244']);
    $this->group = fn (string $field, string $operator = 'is_true', mixed $value = null) => $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/segments/preview",
        ['definition' => ['op' => 'and', 'conditions' => [['type' => 'service', 'field' => $field, 'operator' => $operator] + ($value !== null ? ['value' => $value] : [])]]]);
    $this->who = function (string ...$c): array {
        [$field, $operator, $value] = $c + [1 => 'is_true', 2 => null];
        $names = array_column(($this->group)($field, $operator, $value !== null ? (int) $value : null)->assertOk()->json('sample'), 'name');
        sort($names);

        return array_map(fn (string $n) => explode(' ', $n)[0], $names);
    };
});

it('agrupa por paquete vigente, sesiones que quedan, vencimiento y paquete terminado', function () {
    packageManual($this, ['alreadyUsed' => 8]); // Ana: le quedan 2, vence en 90 días
    packageManual($this, ['alreadyUsed' => 9, 'expiresOn' => CarbonImmutable::parse('2027-01-11')], null, $this->luis); // Luis: 1, en 7 días…
    packageManual($this, [], packageFor($this, ['name' => 'Otro', 'valid_days' => null]), $this->luis); // …y ya compró otro: 11
    $rosa = packageManual($this, ['alreadyUsed' => 9], null, $this->rosa);
    packageBook($this, contact: $this->rosa); // Rosa: usó la última
    packageLink($this, null, $this->eva); // Eva no ha pagado

    expect(($this->who)('has_package'))->toBe(['Ana', 'Luis'])->and(($this->who)('has_package', 'is_false'))->toBe(['Eva', 'Rosa'])
        ->and(($this->who)('package_left', 'lte', '2'))->toBe(['Ana'], 'a Luis le quedan 11 entre los dos')
        ->and(($this->who)('package_left', 'eq', '11'))->toBe(['Luis'])->and(($this->who)('package_left', 'gte', '2'))->toBe(['Ana', 'Luis'])
        ->and(($this->who)('package_expires', 'within_next_days', '7'))->toBe(['Luis'])->and(($this->who)('package_expires', 'within_next_days', '6'))->toBe([])
        ->and(($this->who)('package_expires', 'within_next_days', '90'))->toBe(['Ana', 'Luis'])
        ->and(($this->who)('package_finished'))->toBe(['Rosa'])->and(($this->who)('package_finished', 'is_false'))->toBe(['Ana', 'Eva', 'Luis']);

    // Los dos de Luis: vence uno y todavía tiene otro. Ana deja de tener al vencer, aunque la tarea de cada hora no haya corrido.
    $this->travelTo(CarbonImmutable::parse('2027-04-05 00:05', 'America/Bogota'));
    expect(($this->who)('has_package'))->toBe(['Luis'])->and(($this->who)('package_finished'))->toBe(['Ana', 'Rosa'])->and(($this->who)('package_left', 'lte', '2'))->toBe([]);
    // Quien compró otro ya no «terminó su paquete»; al que se le devolvió, tampoco.
    packageManual($this, [], null, $this->rosa);
    expect(($this->who)('package_finished'))->toBe(['Ana'])->and($rosa->refresh()->status)->toBe('used');
});

it('pide el número y los días, y ofrece estas condiciones solo a quien usa paquetes', function () {
    foreach ([['package_left', 'lte', null], ['package_left', 'between', [1, 2]], ['package_expires', 'within_next_days', null], ['package_expires', 'before', '2027-01-01'], ['has_package', 'gte', 1]] as [$field, $operator, $value]) {
        ($this->group)($field, $operator, $value)->assertUnprocessable();
    }
    $offered = fn () => array_column($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/segments/options")->assertOk()->json('service_fields'), 'key');
    expect(array_slice($offered(), -4))->toBe(['has_package', 'package_left', 'package_expires', 'package_finished']);
    bookingIn($this->ws, fn () => BookingPackage::query()->delete());
    expect($offered())->toBe(['has_upcoming', 'has_appointment', 'appointment_status', 'service', 'booking_channel', 'starts_at']);
});

it('comprar, usar, ajustar, cambiar la fecha y devolver recalculan el grupo de esa persona', function () {
    $segment = bookingIn($this->ws, function () {
        $s = Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Con paquete', 'kind' => Segment::KIND_DYNAMIC, 'definition' => ['op' => 'and', 'conditions' => [['type' => 'service', 'field' => 'has_package', 'operator' => 'is_true']]]]);
        app(RecomputeSegment::class)->handle($s, false);

        return $s;
    });
    DependencyIndex::forget($this->ws->id);
    Queue::fake([EvaluateContactSegmentsJob::class]);
    $key = PendingSegmentEvaluation::key($this->ws->id, $this->ana->id);
    $after = function (callable $do) use ($key): array {
        Redis::connection()->command('del', [$key]);
        bookingIn($this->ws, $do);
        $pending = Redis::connection()->command('smembers', [$key]);

        return is_array($pending) ? $pending : [];
    };
    expect($after(fn () => packageManual($this)))->toBe([$segment->id]);
    $p = bookingIn($this->ws, fn () => PackagePurchase::query()->sole());
    $ledger = app(PackageLedger::class);
    $steps = [
        'usar' => fn () => packageBook($this),
        'ajustar' => fn () => $ledger->adjust($p, -1, 'Vino sin cita', $this->owner->id),
        'otra fecha' => fn () => $ledger->moveExpiry($p, null, 'Se enfermó', $this->owner->id),
        'devolver' => fn () => app(RefundPackage::class)->handle($this->ws, $p, '0', null, $this->owner->id),
    ];
    foreach ($steps as $name => $do) {
        expect($after($do))->toBe([$segment->id], $name);
    }
    // Los demás grupos no se tocan.
    expect(DependencyIndex::isRelevant([['id' => 'x', 'events' => [], 'kinds' => ['attribute', 'lead', 'purchase']]], 'package.used'))->toBeFalse()
        ->and($after(fn () => packageManual($this, [], null, $this->luis)))->toBe([]);
});
