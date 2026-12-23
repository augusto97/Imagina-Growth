import { describe, expect, it } from 'vitest';
import { cohortsReturn } from './conclusions';
import { makeFormatters } from './format';

/* Los títulos que concluyen (conclusions.ts): cuentan solo con lo que ya se sabe. */

describe('cuántos vuelven al mes siguiente de su primera compra (0.84.0, auditoría 84 R33)', () => {
    const fmt = makeFormatters('es-CO', 'COP');
    const rest = Array.from({ length: 10 }, () => null);
    const row = (cohort: string, rate: number | null, running: number) => ({ cohort, customers: 100, retention: [rate, ...rest], running });

    it('no promedia la del mes pasado, porque su mes siguiente es este y va a medias', () => {
        const cohorts = [row('2026-09', 0.05, 3), row('2026-10', 0.042, 2), row('2026-11', 0.01, 1), row('2026-12', null, 0)];
        expect(cohortsReturn(cohorts, fmt)?.values.rate).toBe(fmt.percent(0.046, 1));
    });

    it('si esa es la única con dato, todavía no se concluye nada', () => {
        expect(cohortsReturn([row('2026-11', 0.01, 1), row('2026-12', null, 0)], fmt)).toBeNull();
    });
});
