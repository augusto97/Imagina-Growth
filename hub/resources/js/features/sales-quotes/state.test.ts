import { describe, expect, it } from 'vitest';
import { cans, row } from './fixtures';
import { amountOf, chargeKey, isDraft, isWaiting, quickActions, stateLine } from './state';
import type { QuoteMoneyNow, QuoteRow } from './types';

/* En qué va una cotización y qué sigue (0.92.0): una sola regla para la franja del chat, el lead, el perfil, la lista y la cotización abierta. */

const NOW = new Date('2027-01-04T14:00:00Z');
const money = (more: Partial<QuoteMoneyNow> = {}): QuoteMoneyNow => ({ paid: '0.00', left: '2000000.00', kind: 'deposit', next: '600000.00', processing: false, paid_at: null, link: null, blocked: null, ...more });
const waiting = (more: Partial<QuoteRow> = {}) => row({ state: 'viewed', viewed_at: '2027-01-04T12:50:00Z', can: cans({ remind: true, charge: true, pay: true }), money: money(), ...more });
const accepted = (more: Partial<QuoteRow> = {}) => row({ state: 'accepted', accepted_at: '2027-01-04T12:00:00Z', can: cans({ pay: true, charge: true, edit: false }), money: money(), ...more });

describe('qué sigue', () => {
    it('un borrador se sigue escribiendo', () => {
        expect(quickActions(row(), NOW)).toEqual([{ key: 'continue' }]);
        expect(isDraft(row())).toBe(true);
    });

    it('la que espera respuesta se recuerda primero y después se cobra', () => {
        expect(quickActions(waiting(), NOW)).toEqual([{ key: 'remind', task: 'recordar' }, { key: 'chargeDeposit', task: 'cobrar' }]);
        expect(isWaiting(waiting())).toBe(true);
        // Sin una pasarela no se le puede mandar un enlace para pagar: pagar por fuera es aceptarla, y eso se anota dentro.
        expect(quickActions(waiting({ can: cans({ remind: true, charge: false, pay: true }) }), NOW).map((a) => a.key)).toEqual(['remind']);
    });

    it('a quien se la acaban de mandar, la acaba de abrir o ya se la recordaron no se le insiste', () => {
        const keys = (q: QuoteRow) => quickActions(q, NOW).map((a) => a.key);
        const none = { charge: false, pay: false };
        expect(keys(row({ state: 'sent', sent_at: '2027-01-04T13:30:00Z', can: cans({ remind: true, ...none }) }))).toEqual([]);
        expect(keys(row({ state: 'sent', sent_at: '2027-01-04T13:00:00Z', can: cans({ remind: true, ...none }) }))).toEqual(['remind']);
        expect(keys(waiting({ sent_at: '2027-01-02T13:00:00Z', viewed_at: '2027-01-04T13:55:00Z' }))).toEqual(['chargeDeposit']);
        expect(keys(waiting({ sent_at: '2027-01-02T13:00:00Z', viewed_at: '2027-01-02T14:00:00Z', reminded_at: '2027-01-04T13:55:00Z' }))).toEqual(['chargeDeposit']);
    });

    it('la aceptada se cobra: el anticipo, lo que falta o todo', () => {
        expect(quickActions(accepted(), NOW).map((a) => a.key)).toEqual(['chargeDeposit']);
        expect(chargeKey(accepted({ money: money({ kind: 'payment', paid: '600000.00', left: '1400000.00', next: '1400000.00' }) }))).toBe('chargeLeft');
        expect(chargeKey(accepted({ money: money({ kind: 'payment', next: '2000000.00' }) }))).toBe('charge');
        // También sin pasarela: se anota lo que pagó por fuera.
        expect(chargeKey(accepted({ can: cans({ pay: true, charge: false }) }))).toBe('chargeDeposit');
    });

    it('con un pago en camino, pagada o sin permiso no se le vuelve a cobrar', () => {
        expect(quickActions(accepted({ money: money({ processing: true }) }), NOW)).toEqual([]);
        expect(quickActions(accepted({ money: money({ kind: null, paid: '2000000.00', left: '0.00', next: '0.00' }) }), NOW)).toEqual([]);
        expect(quickActions(accepted({ can: cans() }), NOW)).toEqual([]);
        expect(quickActions(accepted({ money: null }), NOW)).toEqual([]);
    });

    it('la vencida se renueva; la que no aceptó o se retiró solo se mira', () => {
        expect(quickActions(row({ state: 'expired', can: cans({ renew: true, remind: true }) }), NOW)).toEqual([{ key: 'renew', task: 'renovar' }]);
        expect(quickActions(row({ state: 'expired' }), NOW)).toEqual([]);
        expect(quickActions(row({ state: 'declined' }), NOW)).toEqual([]);
        expect(quickActions(row({ state: 'cancelled' }), NOW)).toEqual([]);
    });
});

describe('cuánto es', () => {
    it('sin ningún precio no dice «$0»: no es gratis, falta escribirlos', () => {
        expect(amountOf(row({ total: '0.00', missing: 1 }), 'es-CO')).toBeNull();
        expect(amountOf(row({ total: '340000.00', missing: 1 }), 'es-CO')).toBe('$340.000');
        expect(amountOf(row({ total: '0.00', missing: 0 }), 'es-CO')).toBe('$0'); // una con el 100 % de descuento
    });
});

describe('en qué va, en una frase', () => {
    it('lo último que importa', () => {
        expect(stateLine(row({ missing: 2 }))).toEqual({ key: 'draftMissing', count: 2 });
        expect(stateLine(row())).toEqual({ key: 'draft', ago: '2027-01-04T13:00:00Z' });
        expect(stateLine(row({ state: 'sent', sent_at: '2027-01-04T11:00:00Z' }))).toEqual({ key: 'sent', ago: '2027-01-04T11:00:00Z' });
        expect(stateLine(waiting())).toEqual({ key: 'viewed', ago: '2027-01-04T12:50:00Z' });
        expect(stateLine(row({ state: 'expired', valid_until: '2027-01-03' }))).toEqual({ key: 'expired', day: '2027-01-03' });
        expect(stateLine(row({ state: 'declined', decline: { reason: 'price', label: 'Es caro', note: null, at: '2027-01-04T10:00:00Z' } }))).toEqual({ key: 'declined', ago: '2027-01-04T10:00:00Z' });
        expect(stateLine(row({ state: 'cancelled' }))).toEqual({ key: 'cancelled' });
    });

    it('de una aceptada, cómo va el dinero', () => {
        expect(stateLine(accepted())).toEqual({ key: 'accepted', ago: '2027-01-04T12:00:00Z' });
        expect(stateLine(accepted({ money: money({ processing: true }) }))).toEqual({ key: 'processing' });
        expect(stateLine(accepted({ money: money({ kind: 'payment', paid: '600000.00' }) }))).toEqual({ key: 'partlyPaid' });
        expect(stateLine(accepted({ money: money({ kind: null, paid: '2000000.00', left: '0.00', paid_at: '2027-01-04T12:30:00Z' }) }))).toEqual({ key: 'paid', ago: '2027-01-04T12:30:00Z' });
    });
});
