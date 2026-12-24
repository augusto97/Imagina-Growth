import type { FlowHealthState, FlowStatus, FlowSummary } from './types';

/** Cómo está una automatización (0.89.0): las activas, por su estado en palabras; las demás, pausada o borrador. */
export type FlowCondition = FlowHealthState | Exclude<FlowStatus, 'active'>;

/** Los filtros de la lista: todas o por cómo están, primero lo que necesita atención. */
export type StatusFilter = 'all' | Exclude<FlowCondition, 'archived'>;

export const STATUS_FILTERS: readonly StatusFilter[] = ['all', 'stopped', 'review', 'working', 'waiting', 'paused', 'draft'];

/** El estado de cada una. Una activa sin revisar todavía (acaba de encenderse) está esperando a la primera persona. */
export function conditionOf(flow: Pick<FlowSummary, 'status' | 'health'>): FlowCondition {
    return flow.status === 'active' ? (flow.health?.state ?? 'waiting') : flow.status;
}

export function isStatusFilter(value: string | null): value is StatusFilter {
    return value !== null && (STATUS_FILTERS as readonly string[]).includes(value);
}

/** Cuántas hay en cada filtro, para el número de cada botón. */
export function statusCounts(list: readonly Pick<FlowSummary, 'status' | 'health'>[]): Record<StatusFilter, number> {
    const counts: Record<StatusFilter, number> = { all: list.length, stopped: 0, review: 0, working: 0, waiting: 0, paused: 0, draft: 0 };
    for (const f of list) {
        const condition = conditionOf(f);
        if (condition !== 'archived') {
            counts[condition] += 1;
        }
    }
    return counts;
}

/** Primero las que no están enviando y después las que hay que revisar; las demás, en el orden de la lista. */
export function byAttention<T extends Pick<FlowSummary, 'status' | 'health'>>(list: readonly T[]): T[] {
    const rank = (f: T): number => ({ stopped: 0, review: 1 })[conditionOf(f) as string] ?? 2;
    return [...list].sort((a, b) => rank(a) - rank(b));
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
export function filterFlows<T extends Pick<FlowSummary, 'status' | 'health' | 'name' | 'description'>>(list: readonly T[], status: StatusFilter, query: string): T[] {
    const q = plain(query);
    return list.filter((f) => (status === 'all' || conditionOf(f) === status) && (q === '' || plain(`${f.name} ${f.description ?? ''}`).includes(q)));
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
