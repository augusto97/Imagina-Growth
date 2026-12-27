<?php

use App\Domain\Messaging\Email\Mailbox\MailRhythm;
use Carbon\CarbonImmutable;

/*
 * ¿Es raro que a una dirección no le llegue nada? (0.96.0, docs/diseno/correo-que-entra.md §2) Lo dicen sus propias semanas: el 24 de septiembre
 * de 2026 es jueves y en Colombia no hay festivos ese mes.
 */

beforeEach(function () {
    $this->today = CarbonImmutable::parse('2026-09-24', 'America/Bogota');
    $this->from = $this->today->subWeeks(MailRhythm::WEEKS);
    /**
     * Los días en que llegó algo, desde hace cuatro semanas.
     *
     * @param  list<int>  $weekdays  1, lunes … 7, domingo
     * @param  list<string>  $missed  los que faltó
     */
    $this->days = function (string $last, array $weekdays = [1, 2, 3, 4, 5], array $missed = [], ?string $from = null): array {
        $out = [];
        for ($day = CarbonImmutable::parse($from ?? $this->from->toDateString(), 'America/Bogota'); $day->toDateString() <= $last; $day = $day->addDay()) {
            if (in_array($day->dayOfWeekIso, $weekdays, true) && ! in_array($day->toDateString(), $missed, true)) {
                $out[$day->toDateString()] = true;
            }
        }

        return $out;
    };
    $this->rhythm = fn (array $got, array $closed = [], ?string $from = null, ?string $today = null): ?MailRhythm => MailRhythm::of($got, array_fill_keys($closed, true),
        $from !== null ? CarbonImmutable::parse($from, 'America/Bogota') : $this->from, $today !== null ? CarbonImmutable::parse($today, 'America/Bogota') : $this->today);
});

it('a la que le llega todos los días hábiles le bastan dos completos sin nada; hoy no cuenta', function () {
    expect(($this->rhythm)(($this->days)('2026-09-24')))->toBeNull()                     // hoy
        ->and(($this->rhythm)(($this->days)('2026-09-23')))->toBeNull()                  // ayer
        ->and(($this->rhythm)(($this->days)('2026-09-22')))->quiet->toBe(1)->odd()->toBeFalse()
        ->and(($this->rhythm)(($this->days)('2026-09-21')))->quiet->toBe(2)->odd()->toBeTrue()
        ->and(($this->rhythm)(($this->days)('2026-09-21'))->since->toDateString())->toBe('2026-09-22');
});

it('el fin de semana y los días cerrados no cuentan', function () {
    $friday = ($this->days)('2026-09-18');
    // Lunes en la mañana: pasaron el sábado y el domingo.
    expect(($this->rhythm)($friday, today: '2026-09-20'))->toBeNull()
        ->and(($this->rhythm)($friday, today: '2026-09-21'))->toBeNull()
        ->and(($this->rhythm)($friday, today: '2026-09-22')?->quiet)->toBe(1)
        ->and(($this->rhythm)($friday, today: '2026-09-23')?->odd())->toBeTrue()
        // El lunes fue festivo, y el martes la agenda estaba cerrada.
        ->and(($this->rhythm)($friday, ['2026-09-21'], today: '2026-09-23')?->odd())->toBeFalse()
        ->and(($this->rhythm)($friday, ['2026-09-21', '2026-09-22'], today: '2026-09-23'))->toBeNull();
});

it('a la que también le llega el fin de semana le faltan dos días hábiles de todos modos', function () {
    $all = ($this->days)('2026-09-18', [1, 2, 3, 4, 5, 6, 7]);
    expect(($this->rhythm)($all, today: '2026-09-21'))->quiet->toBe(2)->odd()->toBeFalse()      // sábado y domingo
        ->and(($this->rhythm)($all, today: '2026-09-22'))->quiet->toBe(3)->odd()->toBeFalse()
        ->and(($this->rhythm)($all, today: '2026-09-23'))->quiet->toBe(4)->odd()->toBeTrue();
});

it('si ya había pasado dos días sin nada, se esperan más; nunca más que una semana de trabajo', function () {
    // Una semana le faltaron el martes y el miércoles.
    $some = ($this->days)('2026-09-18', missed: ['2026-09-08', '2026-09-09']);
    expect(($this->rhythm)($some, today: '2026-09-23'))->quiet->toBe(2)->normal->toBe(3)->odd()->toBeFalse()
        ->and(($this->rhythm)($some, today: '2026-09-24'))->quiet->toBe(3)->odd()->toBeTrue();
    // Se apagó una semana entera, se arregló y se volvió a apagar.
    $broke = ($this->days)('2026-09-17', missed: ['2026-09-03', '2026-09-04', '2026-09-07', '2026-09-08', '2026-09-09']);
    expect(($this->rhythm)($broke, today: '2026-09-25'))->quiet->toBe(5)->normal->toBe(5)->odd()->toBeTrue();
});

it('la que recibe de vez en cuando no tiene un silencio raro, ni la que lleva poco', function () {
    expect(($this->rhythm)(($this->days)('2026-09-15', [2, 4])))->toBeNull()                    // martes y jueves
        ->and(($this->rhythm)(($this->days)('2026-09-16', missed: ['2026-08-28', '2026-09-01', '2026-09-03', '2026-09-07', '2026-09-09', '2026-09-11', '2026-09-14'])))->toBeNull()
        ->and(($this->rhythm)(($this->days)('2026-09-18', from: '2026-09-09'), from: '2026-09-09'))->toBeNull()
        ->and(($this->rhythm)([]))->toBeNull();
});

it('un negocio que abre de martes a sábado tiene su propia semana', function () {
    $shop = ($this->days)('2026-09-19', [2, 3, 4, 5, 6]);   // el último, un sábado
    expect(($this->rhythm)($shop, today: '2026-09-22'))->toBeNull()                             // domingo y lunes no abre
        ->and(($this->rhythm)($shop, today: '2026-09-24'))->quiet->toBe(2)->odd()->toBeTrue();
});
