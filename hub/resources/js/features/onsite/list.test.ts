import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { filterCounts, filterOf, filterRows, listRule } from './list';
import type { Targeting, WidgetSummary } from './types';

/* La lista de widgets de un vistazo (0.59.0): filtros por estado con su cuenta y cuándo se muestra cada uno. */

const t = i18n.t.bind(i18n);
const row = (status: WidgetSummary['status'], live = status === 'active'): Pick<WidgetSummary, 'status' | 'live'> => ({ status, live });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

describe('la lista de widgets', () => {
    it('un activo fuera de sus fechas es «Programado»; los archivados no caen en ningún filtro', () => {
        expect(filterOf(row('active'))).toBe('live');
        expect(filterOf(row('active', false))).toBe('scheduled');
        expect(filterOf(row('paused'))).toBe('paused');
        expect(filterOf(row('draft'))).toBe('draft');
        expect(filterOf(row('archived'))).toBeNull();
    });

    it('cuenta por estado y solo ofrece los filtros con algo', () => {
        const rows = [row('active'), row('active'), row('draft'), row('active', false)];
        expect(filterCounts(rows)).toEqual([
            { filter: 'all', count: 4 },
            { filter: 'live', count: 2 },
            { filter: 'scheduled', count: 1 },
            { filter: 'draft', count: 1 },
        ]);
        expect(filterRows(rows, 'draft')).toEqual([row('draft')]);
        expect(filterRows(rows, 'all')).toBe(rows);
    });

    it('cada fila dice cuándo se muestra, con la misma frase del editor', () => {
        const targeting = {
            trigger: { type: 'exit_intent', value: null },
            pages: { include: [], exclude: [] },
            page_types: ['product'],
            devices: ['mobile'],
            new_visitors: null,
            utm: {},
            referral: false,
            countries: [],
            segments: [],
            cart_value_min: null,
            hide_for_subscribers: false,
            frequency: { max_views: 0, cooldown_days: 0 },
            hours: { mode: 'business' },
        } as Targeting;
        expect(listRule({ kind: 'popup', targeting }, t)).toBe('Cuando la persona va a salir de la página · en producto · en celular · en tu horario de atención · Sin límite de veces');
        expect(listRule({ kind: 'popup' }, t)).toBe('');
    });
});
