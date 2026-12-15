import { describe, expect, it } from 'vitest';
import { commandFilter, FALLBACK_HIT, fold, matchScore, SCORES, SERVER_HIT } from './commandSearch';

describe('cómo busca ⌘K (0.59.0)', () => {
    it('compara sin tildes ni mayúsculas', () => {
        expect(fold('  Plan y  FACTURACIÓN ')).toBe('plan y facturacion');
        expect(matchScore('facturacion', 'Plan y facturación')).toBe(SCORES.word);
    });

    it('ordena por la calidad: el nombre exacto, el comienzo, una palabra, varias palabras, por dentro y las de apoyo', () => {
        expect(matchScore('bandeja', 'Bandeja')).toBe(SCORES.exact);
        expect(matchScore('band', 'Bandeja')).toBe(SCORES.prefix);
        expect(matchScore('factur', 'Plan y facturación')).toBe(SCORES.word);
        expect(matchScore('plan y fact', 'Plan y facturación')).toBe(SCORES.prefix);
        expect(matchScore('plan fact', 'Plan y facturación')).toBe(SCORES.words);
        expect(matchScore('fact plan', 'Plan y facturación')).toBe(SCORES.words);
        expect(matchScore('turac', 'Plan y facturación')).toBe(SCORES.inside);
        expect(matchScore('flujos', 'Automatizaciones', 'Estrategias flujos carrito abandonado')).toBe(SCORES.support);
        const order = [SCORES.exact, SCORES.prefix, SCORES.word, SCORES.words, SCORES.inside, SCORES.support];
        expect([...order].sort((a, b) => b - a)).toEqual(order);
    });

    it('no deja pasar letras sueltas en orden: «factur» no encuentra «Páginas de captura»', () => {
        expect(matchScore('factur', 'Páginas de captura', 'Estrategias Captar contactos landing página de captura formulario qr enlace en tu web')).toBe(0);
        expect(matchScore('pdc', 'Páginas de captura')).toBe(0);
        // Por dentro solo desde 3 letras.
        expect(matchScore('ur', 'Páginas de captura')).toBe(0);
    });

    it('«Preguntar a la IA» sale siempre, de último, salvo que lo escrito sea su nombre', () => {
        const ai = (q: string) => commandFilter(`${FALLBACK_HIT}preguntar`, q, ['Pregúntale a la IA']);
        expect(ai('cuánto vendí ayer')).toBe(SCORES.fallback);
        expect(ai('factur')).toBeLessThan(commandFilter('pantalla:billing', 'factur', ['Plan y facturación']));
        expect(ai('factur')).toBeGreaterThan(0);
        expect(ai('pregunt')).toBe(SCORES.prefix);
        expect(ai('')).toBe(1);
    });

    it('lo que encontró el servidor (contactos) no se vuelve a filtrar', () => {
        expect(commandFilter(`${SERVER_HIT}ctc_1`, 'ana')).toBe(SCORES.server);
        // Una entrada sin palabras se busca por su valor.
        expect(commandFilter('Cambiar a tema claro', 'tema')).toBe(SCORES.word);
    });
});
