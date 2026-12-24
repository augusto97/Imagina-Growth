import { dateTimeFormat } from '@/lib/intlCache';
import { formatMoney } from '@/lib/format';
import { LIST_PERIODS, LIST_STATES, type ListPeriod, type ListState, type QuoteListPage, type QuoteSum } from './types';

/* Embudo → Cotizaciones (0.92.0): qué se filtra y qué cifras se muestran. Lo que suma cada una lo cuenta el hub, con los mismos filtros de las filas. */

export const DEFAULT_STATE: ListState = 'waiting';
export const DEFAULT_PERIOD: ListPeriod = 'month';

/** Lo que está por hacer sale siempre completo: el periodo es para mirar hacia atrás. */
export const TODO_STATES: readonly ListState[] = ['waiting', 'expiring', 'sent', 'viewed', 'draft'];

export const parseState = (value: string | null): ListState => LIST_STATES.find((s) => s === value) ?? DEFAULT_STATE;
export const parsePeriod = (value: string | null): ListPeriod => LIST_PERIODS.find((p) => p === value) ?? DEFAULT_PERIOD;

/** Los que siempre se ofrecen; los demás, cuando hay alguna o es el que se está viendo. */
const ALWAYS: readonly ListState[] = ['waiting', 'accepted', 'all'];

export function visibleStates(totals: QuoteListPage['totals'] | undefined, current: ListState): ListState[] {
    return LIST_STATES.filter((s) => ALWAYS.includes(s) || s === current || (totals?.[s].count ?? 0) > 0);
}

/** «$12.500.000» o, con dos monedas, «$12.500.000 + US$300»: nunca se suman entre sí. */
export function sumText(sum: QuoteSum | undefined, currency: string, locale: string): string {
    const amounts = sum?.amounts ?? [];
    return amounts.length === 0 ? formatMoney('0', currency, locale) : amounts.map((a) => formatMoney(a.amount, a.currency, locale)).join(' + ');
}

/** «enero», el mes de hoy en el negocio. */
export const monthName = (locale: string, timeZone: string, now: Date = new Date()): string => dateTimeFormat(locale, { month: 'long', timeZone }).format(now);
