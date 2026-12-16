import type { FlowStatus, FlowSummary } from './types';

/** Los filtros de la lista de automatizaciones (0.61.0): todas o por estado. */
export type StatusFilter = 'all' | Exclude<FlowStatus, 'archived'>;

export const STATUS_FILTERS: readonly StatusFilter[] = ['all', 'active', 'paused', 'draft'];

/** Cuántas hay en cada filtro, para el número de cada botón. */
export function statusCounts(list: readonly Pick<FlowSummary, 'status'>[]): Record<StatusFilter, number> {
    const counts: Record<StatusFilter, number> = { all: list.length, active: 0, paused: 0, draft: 0 };
    for (const f of list) {
        if (f.status !== 'archived') {
            counts[f.status] += 1;
        }
    }
    return counts;
}

/** Minúsculas y sin tildes: «Recuperación» se encuentra escribiendo «recuperacion». */
export function plain(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .trim();
}

/** Las del filtro y la búsqueda (por nombre o por lo que hace), en el orden de la lista. */
export function filterFlows<T extends Pick<FlowSummary, 'status' | 'name' | 'description'>>(list: readonly T[], status: StatusFilter, query: string): T[] {
    const q = plain(query);
    return list.filter((f) => (status === 'all' || f.status === status) && (q === '' || plain(`${f.name} ${f.description ?? ''}`).includes(q)));
}

/**
 * La variación frente al mismo tramo del mes anterior, como fracción (0,12 = +12 %). Sin dato del mes anterior, o si
 * entonces fue cero, no hay con qué comparar: null (la tarjeta no muestra flecha).
 */
export function changeVs(current: number, previous: number | null | undefined): number | null {
    if (previous === null || previous === undefined || !Number.isFinite(previous) || previous <= 0) {
        return null;
    }
    return (current - previous) / previous;
}

/** La minigráfica de 30 días tiene algo que mostrar (al menos un día con gente). */
export function hasTrend(daily: readonly number[] | null | undefined): daily is number[] {
    return daily !== null && daily !== undefined && daily.some((v) => v > 0);
}

/** Los últimos `days` días de la serie diaria sumados («entraron en los últimos 7 días»). */
export function lastDays(daily: readonly number[] | null | undefined, days: number): number {
    if (!daily) {
        return 0;
    }
    return daily.slice(-days).reduce<number>((acc, v) => acc + v, 0);
}
