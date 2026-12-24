<?php

use App\Domain\Inbox\Actions\SendTextParts;
use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Support\LongText;

/*
 * Un texto que no cabe en un mensaje del canal, en partes (0.84.0): se corta donde lo cortaría una persona (párrafo, renglón,
 * frase, palabra), nunca a media letra ni a medio enlace, y no se pierde nada. Los casos los lee también el editor del chat
 * (`features/inbox/textParts.test.ts`), que dice en cuántos mensajes saldrá (0.85.0): si una de las dos cuentas cambia, falla
 * aquí o allá.
 */

/** @return array{parts: list<array<string, mixed>>, plan: list<array<string, mixed>>} */
function longTextCases(): array
{
    return json_decode((string) file_get_contents(base_path('tests/fixtures/inbox/long-text.json')), true, flags: JSON_THROW_ON_ERROR);
}

/** @param string|list<array{0: string, 1: int}> $text */
function longText(string|array $text): string
{
    return is_string($text) ? $text : implode('', array_map(fn (array $c) => str_repeat($c[0], $c[1]), $text));
}

it('corta cada caso compartido donde lo corta el editor', function () {
    foreach (longTextCases()['parts'] as $case) {
        [$max, $bytes] = [$case['max'], $case['bytes'] ?? false];
        $parts = LongText::parts(longText($case['text']), $max, $bytes, $case['limit'] ?? PHP_INT_MAX);
        expect($parts)->toBe(array_map(longText(...), $case['parts']), $case['name']);
        foreach (array_slice($parts, 0, $case['limit'] ?? null) as $part) {
            expect($bytes ? strlen($part) : mb_strlen($part))->toBeLessThanOrEqual($max, $case['name']);
        }
    }
});

it('sale en tantos mensajes como dice el editor, y dice cuánto sobra cuando son más de cinco', function () {
    foreach (longTextCases()['plan'] as $case) {
        $caps = new ChannelCapabilities(
            official: true, marketing: true, templates: true, freeText: true, buttons: true, lists: true, templateButtons: true, templateMediaHeader: true,
            media: ChannelCapabilities::MEDIA_TYPES, location: true, contactCard: true, reactions: true, window24h: true, maxText: $case['max_text'], ratePerSecond: 1,
            maxCaption: $case['max_caption'] ?? null, textBytes: $case['text_bytes'] ?? false,
        );
        [$text, $file] = [longText($case['text']), $case['file'] ?? null];
        expect(SendTextParts::over($caps, $text, $file))->toBe($case['over'], $case['name']);
        if ($case['over'] === 0) {
            expect(1 + count(SendTextParts::cut($caps, $text, $file)[1]))->toBe($case['messages'], $case['name']);
        }
    }
});

it('juntas dicen lo mismo, ninguna se pasa y ninguna queda vacía', function () {
    $text = trim(str_repeat('La limpieza facial incluye extracción, mascarilla e hidratación según tu piel 😊. Pregunta por https://tienda.test/limpieza ', 30));
    foreach ([[999, true], [160, false], [70, true]] as [$max, $bytes]) {
        $parts = LongText::parts($text, $max, $bytes);
        foreach ($parts as $part) {
            expect($bytes ? strlen($part) : mb_strlen($part))->toBeLessThanOrEqual($max)->and(mb_check_encoding($part, 'UTF-8'))->toBeTrue()->and($part)->not->toBe('');
        }
        expect(preg_replace('/\s+/u', ' ', implode(' ', $parts)))->toBe($text);
    }
});

it('lo que falta después de las primeras partes vuelve como se escribió', function () {
    $text = "Gracias.\n\nHola, Ana:\n\nTe cuento cómo va tu pedido. Gracias.\n\nGracias.";
    $parts = LongText::parts($text, 12);
    foreach (range(0, count($parts) - 1) as $sent) {
        expect(LongText::after($text, array_slice($parts, 0, $sent)))->toBe(last(LongText::parts($text, 12, limit: $sent)), (string) $sent);
    }
    // El primero de un archivo cuyo texto sale aparte va vacío.
    expect(LongText::after('Te comparto la lista', ['']))->toBe('Te comparto la lista');
});

it('quitar del final las letras que sobran alcanza', function () {
    $caps = ChannelCapabilities::basic(true, 1, 300);
    $text = trim(str_repeat("Hola, Ana. ¿Cómo vas con el pedido?\nTe cuento: ya está listo 😊.\n\nPasa cuando quieras, estamos hasta las 6. ", 30));
    $over = SendTextParts::over($caps, $text);
    expect($over)->toBeGreaterThan(0)
        ->and(SendTextParts::over($caps, mb_substr($text, 0, -$over)))->toBe(0)
        ->and(SendTextParts::over($caps, mb_substr($text, 0, -$over + 1)))->toBe(1);
});
