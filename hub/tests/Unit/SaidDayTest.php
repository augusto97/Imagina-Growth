<?php

use App\Domain\Services\Leads\Close\SaidDay;
use Carbon\CarbonImmutable;

/*
 * El día que hay en lo que se dijo en el chat (0.92.0, docs/diseno/venta-en-el-chat.md §6): se cuenta desde el día en que se dijo, y si no se sabe cuál
 * es, no hay día. Se dijo un jueves 24 de diciembre de 2026.
 */

it('lee el día como lo dice la gente', function (string $words, ?array $expected) {
    expect(SaidDay::read($words, CarbonImmutable::parse('2026-12-24 10:00', 'America/Bogota')))->toBe($expected);
})->with([
    ['hoy', ['day' => '2026-12-24', 'hour' => null, 'span' => 'day']],
    ['esta tarde', ['day' => '2026-12-24', 'hour' => null, 'span' => 'day']],
    ['mañana', ['day' => '2026-12-25', 'hour' => null, 'span' => 'day']],
    ['mañana en la mañana', ['day' => '2026-12-25', 'hour' => null, 'span' => 'day']],
    ['pasado mañana', ['day' => '2026-12-26', 'hour' => null, 'span' => 'day']],
    ['el lunes', ['day' => '2026-12-28', 'hour' => null, 'span' => 'day']],
    ['el próximo sábado', ['day' => '2026-12-26', 'hour' => null, 'span' => 'day']],
    ['el jueves', ['day' => '2026-12-31', 'hour' => null, 'span' => 'day']],
    ['mañana a las 3', ['day' => '2026-12-25', 'hour' => '15:00', 'span' => 'day']],
    ['el lunes a las 9:30 am', ['day' => '2026-12-28', 'hour' => '09:30', 'span' => 'day']],
    ['el lunes a las 8 de la noche', ['day' => '2026-12-28', 'hour' => '20:00', 'span' => 'day']],
    ['hoy a las 15:00', ['day' => '2026-12-24', 'hour' => '15:00', 'span' => 'day']],
    ['a las 4 pm', ['day' => '2026-12-24', 'hour' => '16:00', 'span' => 'day']],
    ['el 15', ['day' => '2027-01-15', 'hour' => null, 'span' => 'day']],
    ['el 28', ['day' => '2026-12-28', 'hour' => null, 'span' => 'day']],
    ['el 6 de enero', ['day' => '2027-01-06', 'hour' => null, 'span' => 'day']],
    ['el 5/01', ['day' => '2027-01-05', 'hour' => null, 'span' => 'day']],
    ['en 3 días', ['day' => '2026-12-27', 'hour' => null, 'span' => 'day']],
    ['en ocho días', ['day' => '2026-12-31', 'hour' => null, 'span' => 'day']],
    ['en dos semanas', ['day' => '2027-01-04', 'hour' => null, 'span' => 'week']],
    ['la próxima semana', ['day' => '2026-12-28', 'hour' => null, 'span' => 'week']],
    ['la semana que viene', ['day' => '2026-12-28', 'hour' => null, 'span' => 'week']],
    ['a fin de mes', ['day' => '2026-12-31', 'hour' => null, 'span' => 'month_end']],
    ['en enero', ['day' => '2027-01-01', 'hour' => null, 'span' => 'month']],
    ['el próximo mes', ['day' => '2027-01-01', 'hour' => null, 'span' => 'month']],
    // Nadie sabe qué día es.
    ['más adelante', null], ['cuando pueda', null], ['el otro lunes', null], ['en la quincena', null], ['el 31 de febrero', null], ['en la mañana', null], ['', null], ['el lunes o el martes', null],
]);
