import { describe, expect, it } from 'vitest';
import type { AgencyEarningsAccount, ClientEarnings, PriceTerms } from './api';
import { chargeMonths, dayIn, monthBefore, nextMonth, passedCharge, sameTerms, startTerms, wouldLeave } from './model';
import { earningsAccount, earningsClient, priceOf } from './fixtures';

/* Las cuentas de «Lo que ganas con tus clientes» que hace el panel mientras se escribe; lo guardado lo calcula el hub. */

const terms = (over: Partial<PriceTerms> = {}): PriceTerms => ({ amount: '400000', currency: 'COP', every: 'month', day: 5, month: null, ...over });
const account = (over: Partial<AgencyEarningsAccount> = {}) => earningsAccount(over);
const client = (over: Partial<ClientEarnings> = {}) => earningsClient('Café Sierra', over);

describe('los días y los meses del cobro', () => {
    it('el 31 en un mes más corto es el último día', () => {
        expect([dayIn(31, '2026-11'), dayIn(31, '2027-02'), dayIn(31, '2028-02'), dayIn(5, '2026-12')]).toEqual(['2026-11-30', '2027-02-28', '2028-02-29', '2026-12-05']);
        expect([monthBefore('2027-01'), monthBefore('2026-12')]).toEqual(['2026-12', '2026-11']);
    });

    it('un trimestre toca en cuatro meses y un año en uno', () => {
        expect([chargeMonths('quarter', 12), chargeMonths('quarter', 4), chargeMonths('year', 3)]).toEqual([[3, 6, 9, 12], [1, 4, 7, 10], [3]]);
        // El próximo: este mes si el día no ha pasado; si no, el que sigue.
        expect([nextMonth(10, '2026-12-10'), nextMonth(5, '2026-12-10'), nextMonth(31, '2026-11-30')]).toEqual([12, 1, 11]);
    });

    it('un trimestre que toca en marzo es el mismo que toca en junio', () => {
        expect(sameTerms(terms({ every: 'quarter', month: 3 }), terms({ every: 'quarter', month: 6, amount: '400000.00' }))).toBe(true);
        expect(sameTerms(terms({ every: 'year', month: 3 }), terms({ every: 'year', month: 6 }))).toBe(false);
        expect(sameTerms(terms({ amount: '' }), terms({ amount: '' }))).toBe(true);
        expect(sameTerms(terms({ amount: '' }), terms({ amount: '0' }))).toBe(false);
    });
});

describe('con qué empieza el formulario', () => {
    it('sin precio, con lo que la agencia repite: su moneda si es una sola y el día que más usa', () => {
        const usd = client({ currency: 'USD' });
        expect(startTerms(account({ clients: [usd] }), usd)).toEqual({ amount: '', currency: 'USD', every: 'month', day: 1, month: null });
        const others = [15, 15, 1].map((day, i) => earningsClient(`Cliente ${i}`, { state: 'priced', price: priceOf({ day }) }));
        expect(startTerms(account({ clients: [usd, ...others] }), usd)).toMatchObject({ currency: 'COP', day: 15 });
        // Si cobra en varias, la de cada negocio.
        const mixed = [...others, earningsClient('Otro', { state: 'priced', price: priceOf({ currency: 'MXN' }) })];
        expect(startTerms(account({ clients: [usd, ...mixed] }), usd)).toMatchObject({ currency: 'USD' });
    });

    it('con precio o en pausa, con el que tiene', () => {
        const paused = client({ state: 'paused', price: priceOf({ amount: '900000.00', every: 'quarter', month: 2, day: 31 }) });
        expect(startTerms(account(), paused)).toEqual({ amount: '900000.00', currency: 'COP', every: 'quarter', day: 31, month: 2 });
    });
});

describe('lo que quedaría', () => {
    it('la parte de un mes menos lo que cuesta, en la moneda del precio', () => {
        const c = client({ cost: { currency: 'COP', plan: '48750.00', ai: '0.00', total: '48750.00' } });
        const a = account({ rates: { COP: 1, USD: 0.00025 } });
        expect(wouldLeave(a, c, terms())).toBe(351250);
        expect(wouldLeave(a, c, terms({ amount: '900000', every: 'quarter' }))).toBe(251250);
        expect(wouldLeave(a, c, terms({ amount: '120', currency: 'USD' }))).toBeCloseTo(107.81, 2);
        expect(wouldLeave(a, c, terms({ amount: '' }))).toBeNull();
        // Sin tasa no se inventa; si no cuesta nada, no hace falta.
        expect(wouldLeave(a, c, terms({ currency: 'MXN' }))).toBeNull();
        expect(wouldLeave(a, client({ cost: { currency: 'COP', plan: '0.00', ai: '0.00', total: '0.00' } }), terms({ currency: 'MXN', amount: '3000' }))).toBe(3000);
    });
});

describe('el cobro de este mes', () => {
    it('se pregunta por él si ya pasó con otro precio, no antes ni el mismo día', () => {
        const priced = (over: Parameters<typeof priceOf>[0]) => client({ state: 'priced', counts: true, price: priceOf(over) });
        const a = account({ today: '2026-12-10', month: '2026-12' });
        expect(passedCharge(a, priced({ day: 5 }))).toBe('2026-12-05');
        expect(passedCharge(a, priced({ day: 10 }))).toBeNull();
        expect(passedCharge(a, priced({ day: 20 }))).toBeNull();
        expect(passedCharge(a, priced({ day: 5, saved_today: true }))).toBeNull();
        expect(passedCharge(a, client({ state: 'paused', price: priceOf({ day: 5 }) }))).toBeNull();
    });
});
