import { parseMoney } from '@/lib/money';
import type { AgencyEarningsAccount, ClientEarnings, Every, PriceTerms } from './api';

/** Cada cuántos meses se cobra. */
const EVERY: Record<Every, number> = { month: 1, quarter: 3, year: 12 };
export const EVERY_OPTIONS = Object.keys(EVERY) as Every[];

const pad = (n: number) => String(n).padStart(2, '0');

/** Ese día en ese mes (AAAA-MM); en uno más corto, el último. */
export function dayIn(day: number, month: string): string {
    const last = new Date(Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5, 7)), 0)).getUTCDate();
    return `${month}-${pad(Math.min(day, last))}`;
}

/** El mes de antes (AAAA-MM). */
export const monthBefore = (month: string): string => (month.slice(5) === '01' ? `${Number(month.slice(0, 4)) - 1}-12` : `${month.slice(0, 5)}${pad(Number(month.slice(5)) - 1)}`);

/** Los meses en que se cobra (1 a 12): por trimestre, cuatro; por año, uno. */
export function chargeMonths(every: Every, month: number): number[] {
    const step = EVERY[every];
    const first = ((month - 1) % step) + 1;
    return Array.from({ length: 12 / step }, (_, i) => first + i * step);
}

/** El mes del próximo cobro si el día es ese: este o, si ya pasó, el que sigue. */
export function nextMonth(day: number, today: string): number {
    const now = Number(today.slice(5, 7));
    return dayIn(day, today.slice(0, 7)) >= today ? now : (now % 12) + 1;
}

const most = <T>(values: T[]): T | undefined => {
    const times = new Map<T, number>();
    for (const v of values) times.set(v, (times.get(v) ?? 0) + 1);
    return [...times].sort((a, b) => b[1] - a[1])[0]?.[0];
};

/**
 * Con qué empieza el formulario: lo que tiene o, si nadie lo ha puesto, lo que la agencia repite con los demás (la moneda si usa una sola en dos
 * o más, y el día que más usa).
 */
export function startTerms(account: AgencyEarningsAccount, client: ClientEarnings): PriceTerms {
    const { price } = client;
    if (price) {
        return { amount: price.amount, currency: price.currency, every: price.every, day: price.day, month: price.month };
    }
    const prices = account.clients.flatMap((c) => (c.state === 'priced' && c.price ? [c.price] : []));
    const currencies = new Set(prices.map((p) => p.currency));
    return { amount: '', currency: prices.length > 1 && currencies.size === 1 ? (prices[0]?.currency ?? client.currency) : client.currency, every: 'month', day: most(prices.map((p) => p.day)) ?? 1, month: null };
}

/** Lo que dejaría ese precio al mes, para verlo mientras se escribe. Lo guardado lo calcula el hub. Null si falta el valor o la tasa. */
export function wouldLeave(account: AgencyEarningsAccount, client: ClientEarnings, terms: PriceTerms): number | null {
    const amount = parseMoney(terms.amount);
    const rate = Number(client.cost.total) === 0 ? 0 : account.rates[terms.currency];
    return amount === null || rate === undefined ? null : amount / EVERY[terms.every] - Number(client.cost.total) * rate;
}

/** ¿Es el mismo precio? Un trimestre que toca en marzo es el mismo que toca en junio. */
export function sameTerms(a: PriceTerms, b: PriceTerms): boolean {
    const key = (t: PriceTerms) => JSON.stringify([t.amount === '' ? '' : Number(t.amount), t.currency, t.every, t.day, t.every === 'month' || t.month === null ? null : chargeMonths(t.every, t.month)]);
    return key(a) === key(b);
}

/** ¿Hay que preguntar si el precio nuevo vale también para el cobro de este mes? Solo si ya pasó con otro precio. Devuelve qué día fue. */
export function passedCharge(account: AgencyEarningsAccount, client: ClientEarnings): string | null {
    if (client.state !== 'priced' || !client.price || client.price.saved_today || !client.counts) return null;
    const on = dayIn(client.price.day, account.month);
    return on < account.today ? on : null;
}
