import type { CampaignSummary } from '@/features/campaigns/types';
import type { CalendarMoment } from './types';

/*
 * El calendario por mes (0.34.0, revisión de módulos M13): la cuadrícula de lunes a domingo, las fechas comerciales que
 * caen en cada día, el día ideal para enviar cada una y las campañas del negocio. Lógica pura con pruebas (month.test.ts).
 */

/** Las vistas del calendario: la lista de fechas (la de siempre) o el mes. */
export type CalendarView = 'lista' | 'mes';

export function calendarView(raw: string | null): CalendarView {
    return raw === 'mes' ? 'mes' : 'lista';
}

/** Lo que una campaña muestra en el mes: las borradas o canceladas no. */
const SHOWN: readonly CampaignSummary['status'][] = ['draft', 'scheduled', 'preparing', 'sending', 'sent', 'paused', 'awaiting_meta'];

export interface MonthCell {
    /** Y-m-d. */
    date: string;
    day: number;
    /** Un día del mes anterior o del siguiente que completa la semana. */
    outside: boolean;
}

export interface DayEvents {
    /** Fechas comerciales que ocurren ese día (de `date` a `ends`). */
    moments: CalendarMoment[];
    /** Fechas cuyo día ideal para enviar la campaña es ese. */
    sendDays: CalendarMoment[];
    /** Campañas del negocio que salen (o salieron) ese día, en la zona del negocio. */
    campaigns: CampaignSummary[];
}

const pad = (n: number) => String(n).padStart(2, '0');
const ymd = (d: Date) => `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}`;

/** «2026-12» → el primer día del mes a mediodía UTC (sin saltos por horario de verano). */
function firstOf(ym: string): Date {
    const [y, m] = ym.split('-').map(Number);
    return new Date(Date.UTC(y ?? 2026, (m ?? 1) - 1, 1, 12));
}

/** El mes de una fecha Y-m-d («2026-12-24» → «2026-12»). */
export function monthOf(date: string): string {
    return date.slice(0, 7);
}

/** Mover el mes: shiftMonth('2026-12', 1) = '2027-01'. */
export function shiftMonth(ym: string, delta: number): string {
    const d = firstOf(ym);
    d.setUTCMonth(d.getUTCMonth() + delta);
    return ymd(d).slice(0, 7);
}

/** Las semanas del mes, de lunes a domingo, con los días de los meses vecinos para completar la primera y la última. */
export function monthGrid(ym: string): MonthCell[][] {
    const first = firstOf(ym);
    // getUTCDay: 0 = domingo. Lunes primero, como se usa en Colombia, México y Venezuela.
    const lead = (first.getUTCDay() + 6) % 7;
    const start = new Date(first);
    start.setUTCDate(start.getUTCDate() - lead);
    const weeks: MonthCell[][] = [];
    const cursor = new Date(start);
    do {
        const week: MonthCell[] = [];
        for (let i = 0; i < 7; i++) {
            const date = ymd(cursor);
            week.push({ date, day: cursor.getUTCDate(), outside: monthOf(date) !== ym });
            cursor.setUTCDate(cursor.getUTCDate() + 1);
        }
        weeks.push(week);
    } while (monthOf(ymd(cursor)) === ym);
    return weeks;
}

/** El día (Y-m-d) de un instante ISO en la zona del negocio. */
export function localDay(iso: string, timeZone: string): string {
    return new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(iso));
}

/** El día de una campaña: cuándo sale si está programada, o cuándo empezó a salir. */
export function campaignDay(c: CampaignSummary, timeZone: string): string | null {
    const at = c.started_at ?? c.send_at;
    return at ? localDay(at, timeZone) : null;
}

/**
 * Si el nombre de una fecha comercial se escribe ese día: el día en que empieza o, si empezó antes, el primero del mes.
 * Los demás días de una temporada solo se marcan, para que la cuadrícula no repita el nombre 24 veces.
 */
export function spanStart(m: CalendarMoment, date: string): boolean {
    return m.date === date || (m.date < date && date.endsWith('-01'));
}

/** Lo que pasa cada día del mes (solo los días con algo). */
export function monthEvents(ym: string, moments: readonly CalendarMoment[], campaigns: readonly CampaignSummary[], timeZone: string): Map<string, DayEvents> {
    const out = new Map<string, DayEvents>();
    const at = (date: string): DayEvents => {
        let day = out.get(date);
        if (!day) {
            day = { moments: [], sendDays: [], campaigns: [] };
            out.set(date, day);
        }
        return day;
    };
    for (const week of monthGrid(ym)) {
        for (const cell of week) {
            if (cell.outside) continue;
            for (const m of moments) {
                if (m.date <= cell.date && cell.date <= m.ends) at(cell.date).moments.push(m);
                if (m.send_on === cell.date) at(cell.date).sendDays.push(m);
            }
        }
    }
    for (const c of campaigns) {
        if (!SHOWN.includes(c.status)) continue;
        const day = campaignDay(c, timeZone);
        if (day !== null && monthOf(day) === ym) at(day).campaigns.push(c);
    }
    return out;
}

/**
 * Entre qué meses se puede mover: hacia atrás hasta la primera campaña (para ver lo que ya salió) y hacia adelante hasta la
 * última fecha comercial que llegó o la última campaña programada; siempre incluye el mes actual.
 */
export function monthBounds(
    today: string,
    moments: readonly CalendarMoment[],
    campaigns: readonly CampaignSummary[],
    timeZone: string,
): { min: string; max: string } {
    let min = monthOf(today);
    let max = min;
    for (const m of moments) {
        if (monthOf(m.ends) > max) max = monthOf(m.ends);
    }
    for (const c of campaigns) {
        if (!SHOWN.includes(c.status)) continue;
        const day = campaignDay(c, timeZone);
        if (day === null) continue;
        if (monthOf(day) < min) min = monthOf(day);
        if (monthOf(day) > max) max = monthOf(day);
    }
    return { min, max };
}

/** El mes pedido en la URL (`?mes=2027-01`) dentro de los límites; si no, el actual. */
export function clampMonth(raw: string | null, today: string, bounds: { min: string; max: string }): string {
    if (raw === null || !/^\d{4}-(0[1-9]|1[0-2])$/.test(raw)) return monthOf(today);
    if (raw < bounds.min) return bounds.min;
    if (raw > bounds.max) return bounds.max;
    return raw;
}

/** La agenda del mes en orden: cada día con algo y los festivos (0.81.0), para el celular y el lector de pantalla. */
export function agenda(events: Map<string, DayEvents>, holidays: ReadonlyMap<string, string> = new Map()): { date: string; events: DayEvents }[] {
    const days = [...new Set([...events.keys(), ...holidays.keys()])].sort((a, b) => a.localeCompare(b));
    return days.map((date) => ({ date, events: events.get(date) ?? { moments: [], sendDays: [], campaigns: [] } }));
}

/** Los nombres cortos de los días, de lunes a domingo («lun», «mar»…), en el idioma del negocio. */
export function weekdayNames(locale: string): string[] {
    // El 7 de diciembre de 2026 es lunes.
    return Array.from({ length: 7 }, (_, i) =>
        new Intl.DateTimeFormat(locale, { weekday: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 11, 7 + i, 12))),
    );
}
