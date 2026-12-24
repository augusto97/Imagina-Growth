<?php

declare(strict_types=1);

use App\Domain\Inbox\Search\SearchTerm;

/*
 * La regla de «Buscar en este chat» (0.88.0, docs/diseno/equipo-en-orden.md §8.3). Los mismos ejemplos los lee la pantalla
 * (`resources/js/features/inbox/search/fold.test.ts`): el hub dice qué mensajes son y ella resalta las palabras.
 */
$cases = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/fixtures/inbox/chat-search.json'), true);

it('lee igual con tildes, mayúsculas, puntos en los números y letras de adorno', function (string $text, string $folded): void {
    expect(SearchTerm::fold($text))->toBe($folded);
})->with($cases['fold']);

it('encuentra lo que tiene todas las palabras', function (string $typed, string $text, ?array $marks): void {
    expect(SearchTerm::of($typed)?->in($text) ?? false)->toBe($marks !== null);
})->with($cases['match']);

it('una letra sola no se busca', function (): void {
    expect(SearchTerm::of('a'))->toBeNull()->and(SearchTerm::of(' ¿? '))->toBeNull()->and(SearchTerm::of('ñ'))->toBeNull()
        ->and(SearchTerm::of('sí')?->words)->toBe(['si'])->and(SearchTerm::of('El  AZUL, el azul')?->words)->toBe(['el', 'azul']);
});
