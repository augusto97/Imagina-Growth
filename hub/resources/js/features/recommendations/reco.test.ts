import { describe, expect, it } from 'vitest';
import type { RecoOverview } from './api';
import { recoCoverage } from './reco';

/* Recomendaciones sin ceros sueltos (0.61.0): sin calcular, sin ventas o con algo con qué recomendar. */

const stats = (over: Partial<NonNullable<RecoOverview['stats']>> = {}): NonNullable<RecoOverview['stats']> => ({
    products: 54,
    in_stock: 49,
    with_sales_90d: 0,
    trending: 0,
    rules: 0,
    products_with_rules: 0,
    stats_computed_at: null,
    rules_computed_at: null,
    ...over,
});

describe('recoCoverage', () => {
    it('sin calcular, los ceros se deben a eso', () => {
        expect(recoCoverage(stats())).toBe('never');
        expect(recoCoverage(stats({ with_sales_90d: 3 }))).toBe('never');
    });

    it('calculado sin ventas, tendencia ni reglas: muestra productos con stock', () => {
        expect(recoCoverage(stats({ stats_computed_at: '2026-12-15T08:41:00Z' }))).toBe('noSales');
    });

    it('con ventas, tendencia o reglas ya hay con qué recomendar', () => {
        expect(recoCoverage(stats({ stats_computed_at: '2026-12-15T08:41:00Z', with_sales_90d: 12 }))).toBe('ready');
        expect(recoCoverage(stats({ stats_computed_at: '2026-12-15T08:41:00Z', rules: 2, products_with_rules: 2 }))).toBe('ready');
    });
});
