<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * El plazo de un caso y su reloj (0.91.0): días hábiles con los festivos del país, un aviso de cada cosa y nunca de noche ni en domingo.
 */

beforeEach(fn () => casSetup($this));

/** Corre el reloj a esa hora de Bogotá y dice de qué avisó. */
function casTick($test, string $at): array
{
    $test->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));

    return casMoves(fn () => $test->artisan('igr:cases:tick')->assertSuccessful());
}

it('cuenta los días hábiles del país del negocio, desde el día siguiente y hasta el final del último', function () {
    $due = fn (string $from, int $days) => CaseDeadline::local($this->ws, CaseDeadline::due($this->ws, CarbonImmutable::parse($from, $this->ws->timezone), $days))->toDateTimeString();
    expect($due('2027-01-04 08:00', 1))->toBe('2027-01-05 23:59:59')
        ->and($due('2027-01-08 23:50', 1))->toBe('2027-01-12 23:59:59', 'el lunes 11 es festivo en Colombia')
        ->and($due('2027-01-09 10:00', 2))->toBe('2027-01-13 23:59:59', 'un sábado')
        ->and($due('2027-01-29 10:00', 1))->toBe('2027-02-01 23:59:59')
        ->and(CaseDeadline::left($this->ws, CarbonImmutable::parse('2027-01-12 20:00', 'America/Bogota'), CarbonImmutable::parse('2027-01-08 09:00', 'America/Bogota')))->toBe(1)
        ->and(CaseDeadline::left($this->ws, CarbonImmutable::parse('2027-01-08 20:00', 'America/Bogota'), CarbonImmutable::parse('2027-01-12 09:00', 'America/Bogota')))->toBe(-1);

    $this->ws->forceFill(['country' => 'MX', 'timezone' => 'America/Mexico_City'])->save();
    expect($due('2027-01-08 10:00', 1))->toBe('2027-01-11 23:59:59')->and($due('2027-01-29 10:00', 1))->toBe('2027-02-02 23:59:59', 'el 1 de febrero es festivo en México');
    expect(casOpen($this)->days)->toBe(10, 'en México el plazo lo pone el negocio');
});

it('avisa tres días hábiles antes, el día antes y cuando se vence: una vez cada cosa', function () {
    $case = casOpen($this); // vence el martes 26 de enero
    expect(casTick($this, '2027-01-20 10:00'))->toBe([])
        ->and(casTick($this, '2027-01-21 08:45'))->toBe([], 'todavía no son las nueve')
        ->and(casTick($this, '2027-01-21 09:00'))->toBe(['soon'])
        ->and(casTick($this, '2027-01-21 09:15'))->toBe([])
        ->and(casTick($this, '2027-01-23 10:00'))->toBe([], 'sábado')
        ->and(casTick($this, '2027-01-25 09:00'))->toBe(['tomorrow'])
        ->and(casTick($this, '2027-01-26 09:00'))->toBe([])
        ->and(casTick($this, '2027-01-27 09:00'))->toBe(['late'])
        ->and(casTick($this, '2027-02-10 09:00'))->toBe([])
        ->and(casNow($this, $case)->late())->toBeTrue();

    // Con otra fecha vuelve a avisar.
    casDo($this, fn (CaseDesk $d) => $d->extend($case, '2027-02-19', 'Falta la respuesta de la fábrica.', $this->owner->id));
    expect(casTick($this, '2027-02-16 09:00'))->toBe(['soon']);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Listo.', [], true, $this->owner->id));
    expect(casTick($this, '2027-02-22 09:00'))->toBe([]);
});

it('si estuvo parado avisa solo de lo último, y no avisa el mismo día en que entra', function () {
    casOpen($this);
    expect(casTick($this, '2027-01-28 11:00'))->toBe(['late']);

    casSettings($this, ['kinds' => ['request' => ['days' => 1], 'complaint' => ['days' => 2]]]);
    $this->travelTo(CarbonImmutable::parse('2027-02-02 08:00', 'America/Bogota'));
    casOpen($this, ['kind' => 'request']); // el miércoles 3
    casOpen($this, ['kind' => 'complaint']); // el jueves 4
    expect(casTick($this, '2027-02-02 09:00'))->toBe([])
        ->and(casTick($this, '2027-02-03 09:00'))->toBe(['tomorrow', 'tomorrow'], 'uno se vence hoy y el otro mañana')
        ->and(casTick($this, '2027-02-04 09:00'))->toBe(['late']);
});

it('dice el color con el que se ve en la lista', function () {
    $case = casOpen($this);
    $tone = fn (string $at) => casIn($this, fn () => CaseDeadline::tone($this->ws, casNow($this, $case), CarbonImmutable::parse($at, 'America/Bogota')));
    expect([$tone('2027-01-20 10:00'), $tone('2027-01-21 10:00'), $tone('2027-01-26 10:00'), $tone('2027-01-27 00:00')])->toBe(['ok', 'soon', 'today', 'late']);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Listo.', [], false, $this->owner->id));
    expect($tone('2027-01-27 10:00'))->toBeNull();
});

it('el que esperaba vuelve a revisión el día que se dijo, o el siguiente hábil', function () {
    $friday = casOpen($this);
    $saturday = casOpen($this);
    casDo($this, fn (CaseDesk $d) => $d->wait($friday, 'other', '2027-01-08', $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->wait($saturday, 'customer', '2027-01-09', $this->owner->id));

    expect(casTick($this, '2027-01-08 08:00'))->toBe([])
        ->and(casTick($this, '2027-01-08 09:00'))->toBe(['reviewing', 'check'])
        ->and(casNow($this, $friday)->only(['status', 'waiting_on', 'check_on']))->toBe(['status' => 'reviewing', 'waiting_on' => null, 'check_on' => null])
        ->and(casTick($this, '2027-01-11 10:00'))->toBe([], 'festivo')
        ->and(casTick($this, '2027-01-12 09:00'))->toBe(['reviewing', 'check'])
        ->and(casNow($this, $saturday)->status)->toBe('reviewing');
});

it('manda lo que se quedó a medias, y pasado un día ya no', function () {
    $case = casOpen($this);
    $old = casOpen($this);
    DB::table('support_case_events')->update(['sent_by' => 'pending', 'message_id' => null]);
    $this->mailer = FakeMessageDispatcher::install();
    casTick($this, '2027-01-04 08:02');
    expect($this->mailer->dispatched)->toBe([], 'puede estar saliendo todavía');
    DB::table('support_case_events')->where('case_id', $old->id)->update(['created_at' => now()->subHours(25)]);
    casTick($this, '2027-01-04 08:04');
    casTick($this, '2027-01-04 08:19');

    expect($this->mailer->dispatched)->toHaveCount(1)->and(casLast($case, 'opened')->sent_by)->toBe('email')->and(casLast($old, 'opened')->sent_by)->toBe('page');
});

it('uno con un problema no deja a los demás sin su mensaje ni su aviso', function () {
    $bad = casOpen($this);
    casDo($this, fn (CaseDesk $d) => $d->tell($bad, 'Hola.', [], $this->owner->id));
    $good = casOpen($this);
    DB::table('support_case_events')->where('case_id', $bad->id)->where('kind', 'told')->update(['sent_by' => 'pending', 'body' => 'esto no se puede descifrar']);
    DB::table('support_case_events')->where('case_id', $good->id)->update(['sent_by' => 'pending']);
    $this->mailer = FakeMessageDispatcher::install();

    expect(casTick($this, '2027-01-21 09:00'))->toBe(['soon', 'soon']);
    DB::table('support_case_events')->where('sent_by', 'page')->update(['sent_by' => 'pending', 'created_at' => now()->subMinutes(10)]);
    casTick($this, '2027-01-21 09:15');
    expect($this->mailer->dispatched)->toHaveCount(1)->and(casLast($good, 'opened')->sent_by)->toBe('email');
});

it('uno de quien borró sus datos no avisa a nadie', function () {
    casOpen($this);
    DB::table('support_cases')->update(['contact_id' => null]);
    expect(casTick($this, '2027-01-27 09:00'))->toBe([])->and(SupportCase::withoutWorkspaceScope()->value('warned'))->toBeNull();
});
