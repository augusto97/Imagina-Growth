import type { TFunction } from 'i18next';
import { describeTargeting, rulesSentence } from './rules';
import type { OnsiteOptions, WidgetSummary } from './types';

/*
 * La lista de widgets de un vistazo (0.59.0): filtrar por estado con su cuenta y, en cada fila, cuándo se muestra en
 * palabras. Lógica pura con pruebas (`list.test.ts`).
 */

export type ListFilter = 'all' | 'live' | 'scheduled' | 'paused' | 'draft';

/** En qué filtro cae: activo y a la vista, activo pero fuera de sus fechas («Programado»), en pausa o borrador. */
export function filterOf(w: Pick<WidgetSummary, 'status' | 'live'>): Exclude<ListFilter, 'all'> | null {
    if (w.status === 'active') return w.live ? 'live' : 'scheduled';
    if (w.status === 'paused') return 'paused';
    if (w.status === 'draft') return 'draft';
    return null;
}

/** Los filtros que vale la pena mostrar: «Todos» y los que tienen al menos uno, con su cuenta. */
export function filterCounts(rows: Pick<WidgetSummary, 'status' | 'live'>[]): { filter: ListFilter; count: number }[] {
    const order: Exclude<ListFilter, 'all'>[] = ['live', 'scheduled', 'paused', 'draft'];
    const counts = order.map((filter) => ({ filter, count: rows.filter((w) => filterOf(w) === filter).length })).filter((c) => c.count > 0);
    return [{ filter: 'all', count: rows.length }, ...counts];
}

export function filterRows<T extends Pick<WidgetSummary, 'status' | 'live'>>(rows: T[], filter: ListFilter): T[] {
    return filter === 'all' ? rows : rows.filter((w) => filterOf(w) === filter);
}

/** Cuándo se muestra, en una frase (la misma del editor); vacío si el hub aún no manda las reglas en la lista. */
export function listRule(w: Pick<WidgetSummary, 'kind' | 'targeting'>, t: TFunction, options?: Pick<OnsiteOptions, 'segments'>): string {
    return w.targeting ? rulesSentence(describeTargeting(w.kind, w.targeting, t, options)) : '';
}
