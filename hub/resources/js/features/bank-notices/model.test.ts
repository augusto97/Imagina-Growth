import { describe, expect, it } from 'vitest';
import { asOf, bankFilter, fieldAt, gapOf, looksLikeSender, needs, oneTouch, proposedOf, touchWord, viewOf, viewParam } from './model';
import type { BankCandidate, BankPayment } from './types';

/*
 * La lógica de «Avisos del banco» (0.96.0): qué se confirma con un toque, qué hay que decidir antes y cómo se marcan las palabras.
 */

const candidate = (over: Partial<BankCandidate> = {}): BankCandidate => ({
    kind: 'order',
    id: 'ord_1',
    label: 'Pedido #1043',
    contact: null,
    expects: '120000.00',
    since: null,
    difference: null,
    name: 'same',
    receipt: null,
    paid: false,
    agreed: true,
    blocked: null,
    message: null,
    ...over,
});
const payment = (over: Partial<BankPayment> = {}) => ({ amount: '120000.00', match: 'one' as const, candidates: [candidate()], maybe_same: null, ...over });

describe('avisos del banco: la lógica', () => {
    it('solo se confirma con un toque el que no deja nada por decidir', () => {
        expect(oneTouch(payment())?.id).toBe('ord_1');
        expect(oneTouch(payment({ match: 'several', candidates: [candidate(), candidate({ id: 'ord_2' })] }))).toBeNull();
        expect(oneTouch(payment({ amount: '60000.00' }))).toBeNull();
        expect(oneTouch(payment({ candidates: [candidate({ blocked: 'Tu tienda no está conectada.' })] }))).toBeNull();
        expect(oneTouch(payment({ candidates: [candidate({ paid: true })] }))).toBeNull();
        expect(oneTouch(payment({ maybe_same: { id: 'bpa_2', state: 'open', paid_at: '2026-12-18T10:42:00Z' } }))).toBeNull();
    });

    it('con varios nunca viene uno marcado', () => {
        expect(proposedOf(payment({ match: 'several', candidates: [candidate(), candidate({ id: 'ord_2' })] }))).toBeNull();
        expect(proposedOf(payment({ match: 'none', candidates: [] }))).toBeNull();
    });

    it('dice cuánto falta o sobra, y pregunta si es una parte solo donde nadie lleva la cuenta', () => {
        expect(gapOf('60000.00', candidate())).toBe('60000.00');
        expect(gapOf('120000.10', candidate())).toBe('-0.10');
        expect(gapOf('5.00', candidate({ expects: null }))).toBeNull();
        expect(needs('60000.00', candidate())).toBe('part');
        expect(needs('60000.00', candidate({ kind: 'link' }))).toBe('part');
        expect(needs('60000.00', candidate({ kind: 'quote' }))).toBeNull();
        expect(needs('60000.00', candidate({ kind: 'balance' }))).toBeNull();
        expect(needs('120000.00', candidate({ paid: true }))).toBe('already');
        expect(asOf('part', null)).toBeUndefined();
        expect(asOf('part', 'whole')).toBe('whole');
        expect(asOf('already', null)).toBe('already');
        expect(asOf(null, 'part')).toBeUndefined();
    });

    it('el valor es una palabra; el nombre va de la primera a la última', () => {
        expect(touchWord({}, 'amount', 7)).toEqual({ amount: [7, 7] });
        expect(touchWord({ amount: [7, 7] }, 'amount', 9)).toEqual({ amount: [9, 9] });
        expect(touchWord({ amount: [7, 7] }, 'amount', 7)).toEqual({});
        const one = touchWord({ amount: [7, 7] }, 'payer', 10);
        expect(touchWord(one, 'payer', 12)).toEqual({ amount: [7, 7], payer: [10, 12] });
        expect(touchWord({ payer: [10, 12] }, 'payer', 11)).toEqual({ payer: [11, 11] });
        expect(touchWord({ payer: [10, 10] }, 'payer', 8)).toEqual({ payer: [8, 10] });
        expect(touchWord({ payer: [10, 10] }, 'payer', 10)).toEqual({});
        expect(fieldAt({ payer: [10, 12] }, 11)).toBe('payer');
        expect(fieldAt({ payer: [10, 12] }, 13)).toBeNull();
    });

    it('la dirección dice qué se ve, y el filtro lleva solo lo que escribe el banco', () => {
        expect(viewOf('confirmados')).toBe('confirmed');
        expect(viewOf('otra')).toBe('open');
        expect(viewParam('dismissed')).toBe('descartados');
        expect(bankFilter(' Avisos@Banco.example ')).toBe('from:(avisos@banco.example)');
        expect(looksLikeSender('avisos@banco.example')).toBe(true);
        expect(looksLikeSender('@banco.example')).toBe(true);
        expect(looksLikeSender('mi banco')).toBe(false);
    });
});
