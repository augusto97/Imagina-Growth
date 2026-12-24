<?php

use Carbon\CarbonImmutable;
use Tests\Feature\Flows\Support\WaitingFlows;

uses(WaitingFlows::class);

/*
 * El reloj de «Cuando algo no pasa» contando solo el horario del negocio (0.93.0): el fin de semana, un festivo, un sábado que cierra a mediodía,
 * quien no ha puesto su horario y quien lo tiene sin ningún día abierto. El viernes 13 de noviembre de 2026 a las 5:45 de la tarde alguien
 * escribe; el lunes 16 es festivo en Colombia. Prefijo: «wck».
 */

/** Escribe a esa hora y, con «30 minutos de tu horario», ¿a qué hora entra? */
function wckEnters($test, string $writes, ?array $hours): string
{
    $test->waitingWorld($writes);
    $test->ws->forceFill(['settings' => ['business_hours' => $hours] + (array) $test->ws->fresh()->settings])->save();
    if ($hours === null) {
        $test->ws->forceFill(['settings' => array_diff_key((array) $test->ws->settings, ['business_hours' => 1])])->save();
    }
    $test->waitingFlow($test->watchOf('chat_unanswered', 30, 'minutes', hours: true));
    $test->waitingChat();
    $at = CarbonImmutable::parse($writes, 'America/Bogota');
    // De media en media hora hasta que entra y, desde ahí, el minuto exacto.
    for ($i = 0; $i < 220 && $test->runs() === []; $i++) {
        $at = $at->addMinutes(30);
        $test->travelTo($at);
        $test->artisan('igr:flows:watch')->assertSuccessful();
    }
    $run = $test->runs()[0] ?? null;

    return $run === null ? 'nunca' : CarbonImmutable::parse($run->started_at)->setTimezone('America/Bogota')->format('D H:i').' tras '.intdiv((int) $run->context['watch']['waited'], 60);
}

$week = array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri'], '08:00-18:00');

it('solo corre cuando el negocio está abierto', function (string $writes, ?array $hours, string $enters) {
    expect(wckEnters($this, $writes, $hours))->toBe($enters);
})->with([
    'el fin de semana y el lunes festivo no cuentan' => ['2026-11-13 17:45:00', $week + ['sat' => null, 'sun' => null, 'closed_holidays' => true], 'Tue 08:15 tras 30'],
    'si abre los festivos, el lunes sí cuenta' => ['2026-11-13 17:45:00', $week + ['sat' => null, 'sun' => null, 'closed_holidays' => false], 'Mon 08:15 tras 30'],
    'el sábado cierra a mediodía' => ['2026-11-14 11:45:00', $week + ['sat' => '09:00-12:00', 'sun' => null, 'closed_holidays' => false], 'Mon 08:15 tras 30'],
    'sin horario puesto, lunes a viernes de 8 a 6 y sin festivos' => ['2026-11-13 17:45:00', null, 'Tue 08:15 tras 30'],
    'sin ningún día abierto, corre siempre' => ['2026-11-13 17:45:00', array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], null), 'Fri 18:15 tras 30'],
]);
