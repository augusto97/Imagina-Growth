import { describe, expect, it } from 'vitest';
import { addDays, dayName, daysTo, today } from './dates';
import { monthName, parsePeriod, parseState, sumText, visibleStates } from './list';
import { LIST_STATES, type QuoteListPage, type QuoteSum } from './types';

/* Los filtros, las cifras y las fechas de Embudo → Cotizaciones (0.92.0). */

const flat = (text: string) => text.replace(/\u00a0/g, ' ');
const sum = (count: number, amounts: QuoteSum['amounts'] = []): QuoteSum => ({ count, amounts });
const totals = (some: Partial<QuoteListPage['totals']>): QuoteListPage['totals'] => ({ ...(Object.fromEntries(LIST_STATES.map((s) => [s, sum(0)])) as QuoteListPage['totals']), ...some });

describe('los filtros', () => {
    it('empieza en las que esperan respuesta, y una dirección rara no rompe nada', () => {
        expect(parseState(null)).toBe('waiting');
        expect(parseState('viewed')).toBe('viewed');
        expect(parseState('nada')).toBe('waiting');
        expect(parsePeriod('365')).toBe('365');
        expect(parsePeriod('nada')).toBe('month');
    });

    it('un estado sin ninguna no ocupa lugar, salvo el que se está viendo', () => {
        expect(visibleStates(undefined, 'waiting')).toEqual(['waiting', 'accepted', 'all']);
        expect(visibleStates(totals({ draft: sum(2), expired: sum(1) }), 'declined')).toEqual(LIST_STATES.filter((s) => ['waiting', 'draft', 'accepted', 'declined', 'expired', 'all'].includes(s)));
    });
});

describe('las cifras', () => {
    it('nunca suman dos monedas entre sí', () => {
        expect(flat(sumText(undefined, 'COP', 'es-CO'))).toMatch(/^\$ ?0$/);
        const both = flat(sumText(sum(3, [{ currency: 'COP', amount: '12500000.00' }, { currency: 'USD', amount: '300.00' }]), 'COP', 'es-CO'));
        expect(both).toMatch(/^\$ ?12\.500\.000 \+ .*300/);
    });

    it('el mes es el del negocio', () => {
        // En Bogotá todavía es 31 de enero.
        expect(monthName('es-CO', 'America/Bogota', new Date('2027-02-01T03:00:00Z'))).toBe('enero');
    });
});

describe('las fechas son días del calendario del negocio', () => {
    const night = new Date('2027-01-05T03:30:00Z'); // 4 de enero, 10:30 p. m. en Bogotá

    it('hoy, dentro de quince días y cuánto falta', () => {
        expect(today('America/Bogota', night)).toBe('2027-01-04');
        expect(addDays('2027-01-04', 15)).toBe('2027-01-19');
        expect(addDays('2027-02-27', 3)).toBe('2027-03-02');
        expect(daysTo('2027-01-04', 'America/Bogota', night)).toBe(0);
        expect(daysTo('2027-01-05', 'America/Bogota', night)).toBe(1);
        expect(daysTo('2027-01-01', 'America/Bogota', night)).toBe(-3);
    });

    it('se leen con el mes en palabras, y con el año si es otro', () => {
        expect(dayName('2027-01-19', 'es-CO', night)).toBe('19 de enero');
        expect(dayName('2028-01-19', 'es-CO', night)).toBe('19 de enero de 2028');
    });
});
