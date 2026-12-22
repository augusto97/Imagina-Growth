<?php

use App\Domain\Inbox\Tasks\SpokenMoment;
use App\Domain\Inbox\Tasks\TaskReplyReader;
use Carbon\CarbonImmutable;

/*
 * Lo que las acciones del chat entienden sin IA (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.6). Hoy es martes 22 de
 * diciembre de 2026, 10:00 a. m. en Bogotá.
 */
beforeEach(fn () => $this->now = CarbonImmutable::parse('2026-12-22 10:00', 'America/Bogota'));

it('entiende cuándo le sirve', function (string $says, ?string $date, string $part = 'any', ?string $time = null, ?string $until = null) {
    expect(SpokenMoment::read($says, $this->now))->date->toBe($date)->part->toBe($part)->time->toBe($time)->until->toBe($until);
})->with([
    ['El viernes en la tarde', '2026-12-25', 'afternoon'],
    ['mañana en la mañana', '2026-12-23', 'morning'],
    ['La mañana del viernes', '2026-12-25', 'morning'],
    ['pasado mañana a las 3', '2026-12-24', 'any', '15:00'],
    ['el 15 de enero a las 10', '2027-01-15', 'any', '10:00'],
    ['el 15', '2027-01-15'],
    ['a las 3:30 pm', null, 'any', '15:30'],
    ['a las 8 de la noche', null, 'any', '20:00'],
    ['en la noche', null, 'evening'],
    ['el martes', '2026-12-29'],
    ['esta semana', '2026-12-22', 'any', null, '2026-12-28'],
    ['la otra semana', '2026-12-28', 'any', null, '2027-01-04'],
    ['el jueves de la otra semana', '2026-12-31'],
]);

it('no adivina una fecha donde no la hay, y sabe cuándo nombra el día que no puede', function () {
    foreach (['me queda mejor saliendo del trabajo', '¿cuánto vale?', 'quiero 3 páginas', '31/02'] as $says) {
        expect(SpokenMoment::read($says, $this->now))->toBeNull();
    }
    expect(SpokenMoment::read('otro día', $this->now)?->others)->toBeTrue()
        ->and(SpokenMoment::refuses('el viernes no puedo'))->toBeTrue()
        ->and(SpokenMoment::refuses('el viernes sí puedo'))->toBeFalse();
});

it('una fecha que ya pasó se guarda con su día', function (string $says, ?string $date) {
    expect(SpokenMoment::date($says, $this->now))->toBe($date);
})->with([['ayer', '2026-12-21'], ['hace 3 días', '2026-12-19'], ['el lunes pasado', '2026-12-21'], ['el 15 de diciembre', '2026-12-15'], ['no sé', null]]);

it('sabe cuándo pide una persona o no quiere seguir, sin confundir la respuesta a una pregunta', function (string $says, ?string $booking, ?string $question) {
    expect(TaskReplyReader::clear($says))->toBe($booking)->and(TaskReplyReader::clear($says, whole: true))->toBe($question);
})->with([
    ['Quiero hablar con un asesor', 'person', 'person'],
    ['me pasas con una persona?', 'person', 'person'],
    ['ya no, gracias', 'not_now', 'not_now'],
    ['cancelar', 'not_now', 'not_now'],
    ['No gracias, por ahora no', 'not_now', null],
    // A «¿ya tienes dominio?» o «¿qué necesitas?», esto es la respuesta.
    ['No', 'not_now', null],
    ['por ahora no', 'not_now', null],
    ['quiero cancelar un pedido', null, null],
    ['necesito que me llame un asesor para una cotización', 'person', null],
    ['ya no carga el pago', null, null],
    ['el viernes', null, null],
]);

it('«sí» acepta la única hora ofrecida; una frase con más cosas, no', function () {
    foreach (['Sí', 'dale', 'sí, perfecto', 'esa me sirve', 'ok'] as $says) {
        expect(TaskReplyReader::accepts($says))->toBeTrue();
    }
    foreach (['sí, pero el jueves', 'no', '¿cuánto vale?'] as $says) {
        expect(TaskReplyReader::accepts($says))->toBeFalse();
    }
});
