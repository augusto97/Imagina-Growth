import { describe, expect, it } from 'vitest';
import { FAST_POLL_MS, SLOW_POLL_MS, isComputing, isSlow, pollInterval } from './computing';

const now = Date.parse('2026-12-16T15:00:00Z');
const ago = (ms: number) => new Date(now - ms).toISOString();
const group = (computed: boolean, updated: string | null = ago(10_000), kind: 'dynamic' | 'static' = 'dynamic') => ({
    kind,
    last_computed_at: computed ? ago(60_000) : null,
    updated_at: updated,
});

describe('grupos que se están calculando (0.61.0)', () => {
    it('solo un grupo dinámico sin su primer cálculo cuenta como pendiente', () => {
        expect(isComputing(group(false))).toBe(true);
        expect(isComputing(group(true))).toBe(false);
        expect(isComputing(group(false, null, 'static'))).toBe(false);
    });

    it('la lista se vuelve a pedir rápido al principio, después cada 30 s, y nunca si no hay pendientes', () => {
        expect(pollInterval([group(true), group(true)], now)).toBe(false);
        expect(pollInterval(undefined, now)).toBe(false);
        expect(pollInterval([group(true), group(false, ago(5_000))], now)).toBe(FAST_POLL_MS);
        expect(pollInterval([group(false, ago(10 * 60_000))], now)).toBe(SLOW_POLL_MS);
        // Con uno recién creado entre los viejos, manda el más nuevo.
        expect(pollInterval([group(false, ago(10 * 60_000)), group(false, ago(1_000))], now)).toBe(FAST_POLL_MS);
        // Sin fecha, se toma como recién creado (nunca deja de pedir).
        expect(pollInterval([group(false, null)], now)).toBe(FAST_POLL_MS);
    });

    it('dice que tarda más de lo normal después de tres minutos', () => {
        expect(isSlow(group(false, ago(60_000)), now)).toBe(false);
        expect(isSlow(group(false, ago(4 * 60_000)), now)).toBe(true);
        expect(isSlow(group(true, ago(4 * 60_000)), now)).toBe(false);
    });
});
