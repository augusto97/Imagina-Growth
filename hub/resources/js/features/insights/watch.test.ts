import { describe, expect, it } from 'vitest';
import type { InsightsSummary } from './api';
import { showSummary, watchedCategories } from './watch';

const meta = (patch: Partial<InsightsSummary> = {}): InsightsSummary => ({
    open: 0,
    impact_open: 0,
    actioned_month: 0,
    impact_actioned_month: 0,
    snoozed: 0,
    by_category: { conversations: 0, sales: 0, customers: 0, messaging: 0, measurement: 0, services: 0 },
    ...patch,
});

describe('Recomendaciones sin nada abierto (0.61.0)', () => {
    it('revisa los temas del negocio: ventas en la tienda, contactos y citas en servicios', () => {
        expect(watchedCategories({ store: true, services: false })).toEqual(['conversations', 'sales', 'customers', 'messaging', 'measurement']);
        expect(watchedCategories({ store: false, services: true })).toEqual(['conversations', 'customers', 'messaging', 'measurement', 'services']);
        expect(watchedCategories({ store: true, services: true })).toHaveLength(6);
    });

    it('sin los pedidos de la tienda no dice que revisa las ventas ni quién vuelve a comprar (0.95.0)', () => {
        expect(watchedCategories({ store: true, services: true }, false)).toEqual(['conversations', 'messaging', 'measurement', 'services']);
    });

    it('no muestra una fila de ceros: las cifras van cuando hay algo abierto, atendido o pospuesto', () => {
        expect(showSummary(meta(), 'open', 0)).toBe(false);
        expect(showSummary(meta({ actioned_month: 2 }), 'open', 0)).toBe(true);
        expect(showSummary(meta({ snoozed: 1 }), 'open', 0)).toBe(true);
        expect(showSummary(meta(), 'actioned', 0)).toBe(true);
        expect(showSummary(meta({ open: 3, impact_open: 1000 }), 'open', 3)).toBe(true);
        expect(showSummary(undefined, 'open', 0)).toBe(false);
    });
});
