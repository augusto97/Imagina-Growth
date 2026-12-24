import { describe, expect, it } from 'vitest';
import cases from '../../../../../tests/fixtures/inbox/chat-search.json';
import { fold, marksAcross, marksIn, searchWords } from './fold';

/* Los mismos ejemplos los comprueba el hub (`tests/Unit/Inbox/SearchTermTest.php`): él dice qué mensajes son y aquí se resaltan. */
describe('buscar en un chat: la misma regla que el hub (0.88.0)', () => {
    it.each(cases.fold as [string, string][])('lee «%s» sin tildes, mayúsculas ni puntos en los números', (text, folded) => {
        expect(fold(text)).toBe(folded);
    });

    it.each(cases.match as [string, string, string[] | null][])('«%s» en «%s»', (typed, text, marks) => {
        const words = searchWords(typed);
        const found = marksIn(text, words).map(([a, b]) => text.slice(a, b));
        // Si no están todas las palabras, el hub no lo devuelve: aquí no se llega a resaltar.
        if (marks === null) expect(words.length === 0 || words.some((w) => marksIn(text, [w]).length === 0)).toBe(true);
        else expect(found).toEqual(marks);
    });

    it('resalta la letra completa aunque la tilde vaya aparte o el texto traiga emojis antes', () => {
        const apart = 'El cafe\u0301 👩‍👩‍👧 y el CAFÉ';
        expect(marksIn(apart, searchWords('café')).map(([a, b]) => apart.slice(a, b))).toEqual(['cafe\u0301', 'CAFÉ']);
        expect(marksIn('', ['a'])).toEqual([]);
        expect(marksIn('Hola', [])).toEqual([]);
        // Dos palabras pegadas se resaltan como una sola.
        expect(marksIn('azulceleste', ['azul', 'celeste'])).toEqual([[0, 11]]);
    });

    it('en un texto con negritas o enlaces resalta en cada pedazo lo suyo, también si la palabra queda partida', () => {
        const pieces = ['El pin', 'tor', ' llega con la pintura azul'];
        const cut = marksAcross(pieces, searchWords('pintor')).map((marks, i) => marks.map(([a, b]) => pieces[i]?.slice(a, b)));
        expect(cut).toEqual([['pin'], ['tor'], []]);
        expect(marksAcross(['azul ', 'rey'], searchWords('azul rey'))).toEqual([[[0, 5]], [[0, 3]]]);
        expect(marksAcross([], ['azul'])).toEqual([]);
    });
});
