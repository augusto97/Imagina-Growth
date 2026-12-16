import { isComputing } from './computing';
import type { GroupFamily } from './look';
import type { SegmentSummary } from './types';

export type FamilyFilter = 'all' | GroupFamily;

type Section = { family: GroupFamily; items: SegmentSummary[] };

/** Las opciones del filtro por familia: «Todos» y solo las familias con grupos, con cuántos hay en cada una. */
export function familyOptions(sections: Section[]): { value: FamilyFilter; count: number }[] {
    const present = sections.filter((s) => s.items.length > 0);
    return [{ value: 'all', count: present.reduce((n, s) => n + s.items.length, 0) }, ...present.map((s) => ({ value: s.family, count: s.items.length }))];
}

/** Las secciones a la vista con el filtro elegido (si la familia ya no tiene grupos, se ven todas). */
export function filterSections(sections: Section[], filter: FamilyFilter): Section[] {
    const present = sections.filter((s) => s.items.length > 0);
    if (filter === 'all') {
        return present;
    }
    const only = present.filter((s) => s.family === filter);
    return only.length > 0 ? only : present;
}

/**
 * El grupo que se abre en el panel al llegar: el elegido si sigue a la vista; si no, el primero ya calculado que tenga
 * personas; si no, el primero de la lista. null si no hay ninguno.
 */
export function pickSelected(sections: Section[], current: string | null): string | null {
    const all = sections.flatMap((s) => s.items);
    if (current !== null && all.some((s) => s.id === current)) {
        return current;
    }
    const withPeople = all.find((s) => !isComputing(s) && s.member_count > 0);
    return (withPeople ?? all[0])?.id ?? null;
}

/** Cuántos grupos dinámicos se están calculando todavía (para un solo aviso arriba en lugar de uno por grupo). */
export function computingCount(segments: SegmentSummary[]): number {
    return segments.filter(isComputing).length;
}

/**
 * La serie del tamaño para la gráfica: un punto por día medido con su fecha. Sin fechas (respuestas anteriores a la
 * 0.61.0) no se inventan días: la gráfica pide al menos dos puntos fechados.
 */
export function sizeSeries(trend: SegmentSummary['trend']): { date: string; count: number }[] {
    if (!trend || !trend.dates || trend.dates.length !== trend.points.length) {
        return [];
    }
    const dates = trend.dates;
    return trend.points.map((count, i) => ({ date: dates[i] ?? '', count })).filter((p) => p.date !== '');
}

/** «12 dic.» o «12 de diciembre» de un día Y-m-d, sin correrse por la zona horaria (el día ya viene en la del negocio). */
export function dayLabel(date: string, locale: string, long = false): string {
    const at = new Date(`${date}T12:00:00Z`);
    if (Number.isNaN(at.getTime())) {
        return date;
    }
    return new Intl.DateTimeFormat(locale, { day: 'numeric', month: long ? 'long' : 'short', timeZone: 'UTC' }).format(at);
}
