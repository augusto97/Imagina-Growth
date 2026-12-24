<?php

declare(strict_types=1);

use App\Domain\Flows\Health\FlowRhythm;
use Carbon\CarbonImmutable;

/*
 * El ritmo de una automatización (0.89.0, docs/diseno/se-mantiene-solo.md §3.2): cuánto silencio es normal en cada una. Lo que más
 * importa: que ninguna de estas alarme cuando no pasó nada raro.
 */

/** @param list<string> $times */
function rhythm(array $times, ?int $people = null, ?string $since = null, bool $regular = true): ?FlowRhythm
{
    $entries = array_map(fn (string $t): int => CarbonImmutable::parse($t, 'America/Bogota')->getTimestamp(), $times);
    sort($entries);

    return FlowRhythm::of($entries, $people ?? count($entries), $since !== null ? CarbonImmutable::parse($since, 'America/Bogota')->getTimestamp() : null, 'America/Bogota', $regular);
}

/** Tantos días después de la última entrada. */
function after(FlowRhythm $r, float $days): int
{
    return (int) round($r->last + $days * 86_400);
}

/** @return list<string> una entrada cada `$every` días desde `$from`, `$count` veces */
function every(int $every, int $count, string $from = '2026-10-01 10:00', int $perDay = 1): array
{
    $out = [];
    for ($i = 0; $i < $count; $i++) {
        for ($k = 0; $k < $perDay; $k++) {
            $out[] = CarbonImmutable::parse($from)->addDays($i * $every)->addSeconds($k * ($perDay > 10 ? 40 : 5700))->toDateTimeString();
        }
    }

    return $out;
}

it('con carritos todos los días avisa al cuarto día sin nadie', function () {
    $r = rhythm(every(1, 45, perDay: 3));
    expect($r)->not->toBeNull()
        ->and($r->broke(after($r, 2.9)))->toBeFalse()
        ->and($r->broke(after($r, 3.1)))->toBeTrue();
});

it('con dos por semana espera más del doble del hueco más largo', function () {
    // Martes y viernes: huecos de 3 y 4 días.
    $times = [];
    for ($w = 0; $w < 8; $w++) {
        $times[] = CarbonImmutable::parse('2026-10-06 10:00')->addWeeks($w)->toDateTimeString();
        $times[] = CarbonImmutable::parse('2026-10-09 10:00')->addWeeks($w)->toDateTimeString();
    }
    $r = rhythm($times);
    expect($r->broke(after($r, 7)))->toBeFalse()->and($r->broke(after($r, 8)))->toBeFalse()->and($r->broke(after($r, 8.2)))->toBeTrue();
});

it('si los huecos son disparejos exige además que por azar casi nunca pase', function () {
    // Dos por semana en promedio, sin orden: a veces un día, a veces ocho.
    $r = rhythm(['2026-10-01', '2026-10-02', '2026-10-06', '2026-10-13', '2026-10-14', '2026-10-15', '2026-10-21', '2026-10-28', '2026-10-29', '2026-11-05', '2026-11-06', '2026-11-13', '2026-11-20', '2026-11-21']);
    expect($r->broke(after($r, 15)))->toBeFalse()->and($r->broke(after($r, 40)))->toBeTrue();
});

it('los cumpleaños con huecos de diez días no alarman a los doce', function () {
    $r = rhythm(every(10, 7), 8);
    expect($r->broke(after($r, 12)))->toBeFalse()->and($r->broke(after($r, 19)))->toBeFalse();
});

it('una vez al mes no alcanza para conocer su ritmo', function () {
    expect(rhythm([...every(1, 1, '2026-10-01 09:00', 20), ...every(1, 1, '2026-11-01 09:00', 20)]))->toBeNull();
});

it('un lote que entró de golpe no es un ritmo', function () {
    expect(rhythm(every(1, 2, perDay: 400)))->toBeNull();
});

it('con menos de ocho personas no se sabe todavía', function () {
    expect(rhythm(every(3, 7)))->toBeNull()->and(rhythm(every(3, 12), people: 5))->toBeNull();
});

it('el hueco desde que se activó también cuenta', function () {
    // Se activó el 1 y la primera persona entró el 11: diez días sin nadie ya le habían pasado.
    $r = rhythm(every(1, 12, '2026-10-11 10:00'), since: '2026-10-01 10:00');
    expect($r->broke(after($r, 19)))->toBeFalse()->and($r->broke(after($r, 21)))->toBeTrue();
});

it('de lunes a viernes, un fin de semana largo no alarma', function () {
    $times = [];
    for ($d = CarbonImmutable::parse('2026-09-07 15:00'); $d->lte(CarbonImmutable::parse('2026-11-06 15:00')); $d = $d->addDay()) {
        if (! $d->isWeekend()) {
            $times[] = $d->toDateTimeString();
        }
    }
    $r = rhythm($times); // la última, un viernes a las 3
    expect($r->broke(after($r, 3.8)))->toBeFalse()->and($r->broke(after($r, 5)))->toBeFalse()
        // Una semana de trabajo entera sin nadie, sí.
        ->and($r->broke(after($r, 8.5)))->toBeTrue();
});

it('los días cerrados del negocio no cuentan', function () {
    $r = rhythm(every(1, 45, perDay: 3));
    $closed = ['2026-11-15' => 1, '2026-11-16' => 1, '2026-11-17' => 1, '2026-11-18' => 1, '2026-11-19' => 1];
    expect($r->broke(after($r, 7.5), $closed))->toBeFalse()->and($r->broke(after($r, 7.5)))->toBeTrue()->and($r->broke(after($r, 8.5), $closed))->toBeTrue();
});

it('si se volvió a encender hace poco, el silencio cuenta desde ese día', function () {
    $r = rhythm(every(1, 45, perDay: 3));
    $open = after($r, 6);
    expect($r->broke(after($r, 8), open: $open))->toBeFalse()
        ->and($r->broke(after($r, 9.1), open: $open))->toBeTrue();
});

it('lo que hace el equipo o llega de otro sistema espera al menos una semana', function () {
    $r = rhythm(every(1, 45, perDay: 3));
    expect($r->broke(after($r, 6.9), minHours: 168))->toBeFalse()
        ->and($r->broke(after($r, 7.1), minHours: 168))->toBeTrue();
});

it('un grupo nunca se da por parejo: que nadie entre también es normal', function () {
    $r = rhythm(every(7, 9, perDay: 2));
    $group = rhythm(every(7, 9, perDay: 2), regular: false);
    expect($r->broke(after($r, 15)))->toBeTrue()->and($group->broke(after($r, 15)))->toBeFalse()->and($group->broke(after($r, 60)))->toBeTrue();
});

it('con llegadas al azar durante un año casi nunca alarma', function (float $perDay) {
    mt_srand(23);
    $day = 86_400;
    $alarms = 0;
    for ($flow = 0; $flow < 30; $flow++) {
        $entries = [];
        for ($at = 0; $at < 425 * $day;) {
            $at += (int) ceil(-log(mt_rand(1, 1_000_000) / 1_000_000) / $perDay * $day);
            $entries[] = $at;
        }
        // Lo peor de cada hueco: justo antes de que entre la siguiente persona.
        foreach ($entries as $i => $last) {
            if (! isset($entries[$i + 1]) || $last < 61 * $day || 3 * $day > $entries[$i + 1] - $last) {
                continue;
            }
            $window = array_values(array_filter(array_slice($entries, max(0, $i - 400), min($i, 400) + 1), fn (int $e): bool => $e >= $last - 60 * $day));
            $alarms += FlowRhythm::of($window, count($window), $window[0], 'UTC')?->broke($entries[$i + 1] - 1) === true ? 1 : 0;
        }
    }
    // Treinta años de una automatización que funciona: como mucho una falsa alarma. El doble del hueco, solo, daba de 3 a 25.
    expect($alarms)->toBeLessThanOrEqual(1);
})->with(['cinco por día' => 5.0, 'una por día' => 1.0, 'dos por semana' => 2 / 7, 'una por semana' => 1 / 7]);
