<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Watches\WatchedMoments;
use Carbon\CarbonImmutable;
use Tests\Feature\Flows\Support\WaitingFlows;

require_once __DIR__.'/../Cases/CaseFixtures.php';

uses(WaitingFlows::class);

/*
 * «A un caso le falta un día para vencerse» (0.93.0, docs/diseno/reglas-y-ritmo.md §2.1): en días hábiles y desde las nueve de la mañana, como
 * los avisos de los casos. Es el lunes 4 de enero de 2027; el lunes 11 es festivo.
 */

beforeEach(fn () => $this->waitingWorld('2027-01-04 08:00:00'));

/** Se va a esa hora de Bogotá y corre el programador. */
function wcsAt($test, string $at): void
{
    $test->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));
    $test->later(0);
}

it('entra a las nueve del último día hábil, con lo que dice el caso', function () {
    $this->waitingFlow($this->watchOf('case_due_soon', 1, 'days'));
    $case = casOpen($this); // 15 días hábiles: se vence el martes 26
    expect($case->due_at->setTimezone('America/Bogota')->toDateString())->toBe('2027-01-26');

    wcsAt($this, '2027-01-22 18:00:00');
    wcsAt($this, '2027-01-24 12:00:00'); // domingo
    wcsAt($this, '2027-01-25 08:40:00');
    expect($this->entered())->toBe([]);
    wcsAt($this, '2027-01-25 09:20:00');

    expect($this->entered())->toBe([$case->id])
        ->and($this->runs()[0]->context['props'])->toEqual(['case_id' => $case->publicId(), 'number' => $case->number, 'kind' => 'claim', 'via' => 'team', 'order_id' => null, 'appointment_id' => null, 'due_at' => $case->due_at->toIso8601ZuluString()]);
});

it('cuenta los días hábiles: con un festivo en la mitad avisa antes', function () {
    $this->waitingFlow($this->watchOf('case_due_soon', 2, 'days'));
    $case = casOpen($this);
    $this->inside(fn () => SupportCase::query()->whereKey($case->id)->update(['days' => 5, 'due_at' => CarbonImmutable::parse('2027-01-12 23:59:59', 'America/Bogota')->utc()]));

    wcsAt($this, '2027-01-06 12:00:00');
    expect($this->entered())->toBe([]);
    wcsAt($this, '2027-01-07 09:20:00'); // el jueves 7 le faltan dos: el viernes 8 y el martes 12

    expect($this->entered())->toBe([$case->id]);
});

it('no le toca al que nunca tuvo más días que esos: se acaba de abrir', function () {
    $this->waitingFlow($this->watchOf('case_due_soon', 3, 'days'));
    $case = casOpen($this);
    $this->inside(fn () => SupportCase::query()->whereKey($case->id)->update(['days' => 3, 'due_at' => CarbonImmutable::parse('2027-01-07 23:59:59', 'America/Bogota')->utc()]));

    wcsAt($this, '2027-01-04 09:20:00');
    wcsAt($this, '2027-01-05 09:20:00');

    expect($this->entered())->toBe([]);
});

it('no espera el que ya se respondió ni el de un proveedor', function (string $what) {
    $this->waitingFlow($this->watchOf('case_due_soon', 1, 'days'));
    $case = casOpen($this);
    match ($what) {
        'resuelto' => $this->inside(fn () => SupportCase::query()->whereKey($case->id)->update(['status' => 'resolved', 'resolved_at' => now()])),
        'cancelado' => $this->inside(fn () => SupportCase::query()->whereKey($case->id)->update(['status' => 'cancelled'])),
        'de un proveedor' => $this->contact->forceFill(['relationship' => 'supplier'])->save(),
    };

    wcsAt($this, '2027-01-25 09:20:00');

    expect($this->entered())->toBe([]);
})->with(['resuelto', 'cancelado', 'de un proveedor']);

it('si le dan más tiempo termina, y vuelve a entrar cuando le vuelve a faltar un día', function () {
    $this->waitingFlow($this->watchOf('case_due_soon', 1, 'days'), [$this->waitStep(2), $this->messageStep()]);
    $case = casOpen($this);
    wcsAt($this, '2027-01-25 09:20:00');
    expect($this->entered())->toBe([$case->id]);

    casDo($this, fn (CaseDesk $d) => $d->extend($case->refresh(), '2027-01-29', 'Falta que llegue la pieza', $this->owner->id));
    wcsAt($this, '2027-01-25 11:30:00');
    [$run] = $this->runs();
    expect([$run->status, $run->exit_reason])->toBe([FlowRun::EXITED, 'not_needed'])->and(array_filter($this->sent->dispatched, fn ($m) => $m->sourceType === 'flow'))->toBe([]);

    wcsAt($this, '2027-01-28 09:20:00');
    expect($this->entered())->toBe([$case->id, $case->id]);
});

it('solo mira los tipos que se eligieron, de los que usa el negocio', function () {
    $this->waitingFlow($this->watchOf('case_due_soon', 1, 'days', ['kinds' => ['return']]));
    casOpen($this);
    $return = casOpen($this, ['kind' => 'return']);
    wcsAt($this, '2027-01-25 09:20:00');

    expect($this->entered())->toBe([$return->id]);
    expect(array_diff(['claim', 'return'], $this->inside(fn () => CaseSettings::kinds($this->ws))))->toBe([]);
    expect(fn () => $this->waitingFlow($this->watchOf('case_due_soon', 1, 'days', ['kinds' => ['otro']])))->toThrow(InvalidFlow::class, 'ya no se usa en tu negocio');
});

it('se ofrece a quien ya tuvo un caso', function () {
    $offered = fn (): bool => $this->inside(fn () => app(WatchedMoments::class)->get('case_due_soon')->available($this->ws));

    expect($offered())->toBeFalse();
    casOpen($this);
    expect($offered())->toBeTrue();
});
