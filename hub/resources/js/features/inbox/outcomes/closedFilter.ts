import type { TFunction } from 'i18next';
import { parseApiDate } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import type { ListFilters } from '../api';
import type { CloseSettings, Outcome } from './types';

/*
 * La lista de chats por cómo terminaron (0.88.0, docs/diseno/equipo-en-orden.md §4): el filtro «Cómo terminó» y lo que abre una cifra de
 * «Cómo terminaron los chats», en Métricas. Lógica pura, con pruebas en `closedFilter.test.tsx`.
 */

/** Se cerraron sin decir cómo terminaron. */
export const NO_RESULT = 'none';

/** ¿Se está mirando cómo terminaron? Casi todos esos chats están cerrados. */
export function endedOnly(f: ListFilters): boolean {
    return Boolean(f.outcome) || Boolean(f.closed_by) || Boolean(f.closed_from);
}

/**
 * ¿Se está mirando algo que también está en chats cerrados? Cómo terminaron, «Te nombraron» (el chat pudo cerrarse antes de que lo viera) y los
 * que escriben por lo mismo (0.93.0): a unos ya los atendieron.
 */
export function showsClosed(f: ListFilters): boolean {
    return endedOnly(f) || f.view === 'mentioned' || Boolean(f.incident);
}

/** Lo que solo puede poner una cifra de Métricas: quién los cerró y cuándo. */
export function dropClosedFigure(f: ListFilters): void {
    delete f.closed_by;
    delete f.closedByName;
    delete f.closed_from;
    delete f.closed_to;
}

/**
 * Al pedir cómo terminaron o «Te nombraron», la lista pasa de «Abiertas» a «Todas», y al dejar de pedirlo vuelve, igual que al buscar: con
 * las abiertas saldría vacía o a medias. Un estado que eligió la persona se respeta.
 */
export function statusForClosed(before: ListFilters, next: ListFilters): ListFilters {
    const asked = showsClosed(next);
    if (asked === showsClosed(before)) return next;
    if (asked) return next.status === 'open' ? { ...next, status: 'all', widened: true } : next;
    if (!next.widened || next.q.trim() !== '') return next;
    const back: ListFilters = { ...next, status: 'open' };
    delete back.widened;
    return back;
}

export interface OutcomeChoices {
    active: Outcome[];
    archived: Outcome[];
    /** «Sin resultado». */
    none: boolean;
}

/** Los que ofrece el filtro: solo los que ya tiene algún chat y el elegido, en el orden de la lista del negocio y con su nombre de hoy. */
export function outcomeChoices(close: CloseSettings | undefined, available: readonly string[] | undefined, selected: string | undefined): OutcomeChoices {
    const has = (key: string) => key === selected || (available?.includes(key) ?? false);
    return { active: (close?.outcomes ?? []).filter((o) => has(o.key)), archived: (close?.archived ?? []).filter((o) => has(o.key)), none: has(NO_RESULT) };
}

export interface FilterChip {
    key: string;
    label: string;
    clear: Partial<ListFilters>;
}

/** «24 de nov»: así cabe en la lista. Con el año solo si no es el de hoy. Es un día del calendario, sin zona horaria. */
function shortDay(day: string, locale: string): string {
    const date = parseApiDate(day);
    const thisYear = date.getUTCFullYear() === new Date().getFullYear();
    return dateTimeFormat(locale, { day: 'numeric', month: 'short', ...(thisYear ? {} : { year: 'numeric' }), timeZone: 'UTC' }).format(date);
}

/** Encima de la lista, lo que la recorta cuando se llega desde una cifra de Métricas. Cada uno se quita con un toque. */
export function closedChips(f: ListFilters, t: TFunction, locale: string): FilterChip[] {
    const chips: FilterChip[] = [];
    if (!f.closed_from && !f.closed_by) return chips;
    if (f.outcome) {
        const label = f.outcome === NO_RESULT ? t('closeChat.noResult') : t('closeChat.filter.ended', { name: f.outcomeName ?? f.outcome });
        chips.push({ key: 'outcome', label, clear: { outcome: undefined } });
    }
    if (f.closed_by) {
        const label = f.closed_by === 'ai' || f.closed_by === 'system' ? t(`closeChat.filter.by_${f.closed_by}`) : f.closedByName ? t('closeChat.filter.by', { name: f.closedByName }) : t('closeChat.filter.bySomeone');
        chips.push({ key: 'closed_by', label, clear: { closed_by: undefined, closedByName: undefined } });
    }
    if (f.closed_from) {
        const [from, to] = [shortDay(f.closed_from, locale), shortDay(f.closed_to ?? f.closed_from, locale)];
        const label = from === to ? t('closeChat.filter.day', { day: to }) : t('closeChat.filter.days', { from, to });
        chips.push({ key: 'closed_days', label, clear: { closed_from: undefined, closed_to: undefined } });
    }
    return chips;
}
