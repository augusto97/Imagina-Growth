import type { TFunction } from 'i18next';
import { tightCurrency } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import type { Appointment, AppointmentAction, AppointmentDetail, AppointmentPayment, AppointmentReturnable, AppointmentStatus, AvailabilityException, AvailabilityRow, BookingBalance, BookingHold, PaymentCounts, Question, Service, Staff } from './types';

/*
 * Lógica pura de la agenda (M18, rediseño 0.59.0): fechas en la zona del negocio, rangos de cada vista (día, semana,
 * mes y próximas), la rejilla del mes, dónde va cada cita en la rejilla por horas, colores por servicio o persona,
 * filtros y el horario semanal editable. Todo con pruebas en `agenda.test.ts`.
 */

export type CalendarView = 'day' | 'week' | 'month' | 'list';
export type ColorBy = 'service' | 'staff';

/** Alto de una hora en la rejilla, en px. */
export const HOUR_PX = 48;

/** Fecha local (YYYY-MM-DD) de un instante en una zona horaria. */
export function localDate(iso: string, tz: string): string {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: tz,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).formatToParts(new Date(iso));
    const get = (type: string) => parts.find((p) => p.type === type)?.value ?? '';
    return `${get('year')}-${get('month')}-${get('day')}`;
}

/** Hora local «9:00 a. m.» de un instante. */
export function localTime(iso: string, tz: string, locale = 'es-CO'): string {
    return dateTimeFormat(locale, {
        timeZone: tz,
        hour: 'numeric',
        minute: '2-digit',
    }).format(new Date(iso));
}

/** La hora sin «a. m.» ni «p. m.» («8:00», «4:30»), para los bloques del calendario: el eje ya dice la parte del día. */
export function clockTime(iso: string, tz: string, locale = 'es-CO'): string {
    return new Intl.DateTimeFormat(locale, { timeZone: tz, hour: 'numeric', minute: '2-digit' })
        .formatToParts(new Date(iso))
        .filter((p) => p.type === 'hour' || p.type === 'minute' || (p.type === 'literal' && p.value.trim() === ':'))
        .map((p) => p.value.trim())
        .join('');
}

/** Hora corta de 24 horas («9:00», «15:30») para la vista del mes y los resúmenes apretados. */
export function shortTime(iso: string, tz: string): string {
    return new Intl.DateTimeFormat('en-GB', { timeZone: tz, hour: 'numeric', minute: '2-digit', hourCycle: 'h23' }).format(new Date(iso)).replace(/^0(?=\d:)/, '');
}

/** El nombre de un día para el lector de pantalla: empieza por lo que se ve (0.84.0), «mar 8 de diciembre» o «8 de diciembre, martes». */
export function dayName(date: string, locale: string, shows: 'weekday' | 'number'): string {
    const fmt = (opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(locale, { timeZone: 'UTC', ...opts }).format(new Date(`${date}T12:00:00Z`));
    const day = fmt({ day: 'numeric', month: 'long' });
    return shows === 'weekday' ? `${fmt({ weekday: 'short' }).replace('.', '')} ${day}` : `${day}, ${fmt({ weekday: 'long' })}`;
}

/** Suma días a una fecha YYYY-MM-DD (sin zona: calendario puro). */
export function addDays(date: string, days: number): string {
    const d = new Date(`${date}T12:00:00Z`);
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
}

/** El primer día del mes de `date`, movido `months` meses. */
export function addMonths(date: string, months: number): string {
    const [y, m] = date.split('-').map(Number);
    const d = new Date(Date.UTC(y ?? 2000, (m ?? 1) - 1 + months, 1, 12));
    return d.toISOString().slice(0, 10);
}

/** Lunes de la semana de una fecha (semana ISO). */
export function weekStart(date: string): string {
    return addDays(date, -isoWeekday(date) + 1);
}

/** Día de la semana ISO: lunes = 1 … domingo = 7. */
export function isoWeekday(date: string): number {
    const d = new Date(`${date}T12:00:00Z`).getUTCDay();
    return d === 0 ? 7 : d;
}

/** Desplazamiento (en minutos) de una zona horaria en un instante: Bogotá = -300. */
export function tzOffsetMinutes(tz: string, at: Date): number {
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone: tz,
        hourCycle: 'h23',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    }).formatToParts(at);
    const n = (type: string) => Number(parts.find((p) => p.type === type)?.value ?? 0);
    const asUtc = Date.UTC(n('year'), n('month') - 1, n('day'), n('hour'), n('minute'), n('second'));
    return Math.round((asUtc - at.getTime()) / 60000);
}

/** Instante UTC (ISO con Z) de un minuto del día local en una zona horaria (0 = medianoche). */
export function localToUtc(date: string, minutes: number, tz: string): string {
    const guess = new Date(Date.parse(`${date}T00:00:00Z`) + minutes * 60000);
    const offset = tzOffsetMinutes(tz, guess);
    return new Date(guess.getTime() - offset * 60000).toISOString().replace('.000Z', 'Z');
}

/** Instante UTC (ISO con Z) del comienzo de un día local en una zona horaria. */
export function dayStartUtc(date: string, tz: string): string {
    return localToUtc(date, 0, tz);
}

/** Las semanas (lunes a domingo) que muestra el mes de `date`: de 4 a 6 filas de 7 fechas. */
export function monthGrid(date: string): string[][] {
    const first = addMonths(date, 0);
    const last = addDays(addMonths(date, 1), -1);
    const weeks: string[][] = [];
    for (let start = weekStart(first); start <= last; start = addDays(start, 7)) {
        weeks.push(Array.from({ length: 7 }, (_, i) => addDays(start, i)));
    }
    return weeks;
}

/** Días que cubre la lista de «Próximas»: desde `date`. */
export const LIST_DAYS = 60;

/** Rango [desde, hasta) en UTC y los días de la vista: un día, la semana, el mes completo (con sus bordes) o las próximas. */
export function viewRange(view: CalendarView, date: string, tz: string): { from: string; to: string; days: string[] } {
    let days: string[];
    if (view === 'day') days = [date];
    else if (view === 'week') days = Array.from({ length: 7 }, (_, i) => addDays(weekStart(date), i));
    else if (view === 'month') days = monthGrid(date).flat();
    else days = Array.from({ length: LIST_DAYS }, (_, i) => addDays(date, i));
    const first = days[0] ?? date;
    const last = days[days.length - 1] ?? date;
    return { from: dayStartUtc(first, tz), to: dayStartUtc(addDays(last, 1), tz), days };
}

/** La fecha a la que lleva «anterior» (-1) o «siguiente» (1) en cada vista. */
export function shiftDate(view: CalendarView, date: string, dir: 1 | -1): string {
    if (view === 'day') return addDays(date, dir);
    if (view === 'week') return addDays(date, 7 * dir);
    if (view === 'month') return addMonths(date, dir);
    return addDays(date, LIST_DAYS * dir);
}

/** Citas agrupadas por día local, en orden. */
export function groupByDay(items: Appointment[], tz: string): Record<string, Appointment[]> {
    const out: Record<string, Appointment[]> = {};
    for (const a of [...items].sort((x, y) => x.starts_at.localeCompare(y.starts_at))) {
        const key = localDate(a.starts_at, tz);
        (out[key] ??= []).push(a);
    }
    return out;
}

/** Minutos desde la medianoche local de un instante (9:30 a. m. = 570). */
export function minutesOfDay(iso: string, tz: string): number {
    const parts = new Intl.DateTimeFormat('en-US', { timeZone: tz, hourCycle: 'h23', hour: '2-digit', minute: '2-digit' }).formatToParts(new Date(iso));
    const n = (type: string) => Number(parts.find((p) => p.type === type)?.value ?? 0);
    return n('hour') * 60 + n('minute');
}

/** «09:30» → 570. */
export function hhmmToMinutes(value: string): number {
    const [h, m] = value.split(':').map(Number);
    return (h ?? 0) * 60 + (m ?? 0);
}

/** 570 → «09:30». */
export function minutesToHhmm(minutes: number): string {
    const m = Math.max(0, Math.min(24 * 60 - 1, Math.round(minutes)));
    return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
}

/** El minuto del día que se tocó en la rejilla por horas, redondeado hacia abajo a `snap` minutos. */
export function clickMinutes(offsetY: number, hourPx = HOUR_PX, snap = 15): number {
    const raw = (Math.max(0, offsetY) / hourPx) * 60;
    return Math.min(24 * 60 - snap, Math.floor(raw / snap) * snap);
}

/**
 * Las franjas abiertas de un día (minutos), con las excepciones de esa fecha: lo de afuera se ve sombreado en la
 * rejilla. Sin filtro de persona, el horario del negocio y el de todas las personas juntos; con filtro, el de cada
 * persona elegida (o el del negocio si no tiene uno propio).
 */
export function openRanges(rows: AvailabilityRow[], date: string, staffIds: string[] = []): [number, number][] {
    // Con filtro, cada persona con su horario propio o, si no tiene, con el del negocio.
    const owners = [...new Set(staffIds.length === 0 ? rows.map((r) => r.staff_id ?? '') : staffIds.map((id) => (rows.some((r) => r.staff_id === id) ? id : '')))];
    // Un cierre del negocio cierra también a quien tiene horario propio, salvo que esa fecha sea especial para esa persona (0.78.0).
    const shut = rows.some((r) => r.staff_id === null && r.exceptions.some((e) => e.date === date && e.closed === true));
    const ranges: [number, number][] = [];
    for (const owner of owners) {
        const own = rows.filter((r) => (r.staff_id ?? '') === owner);
        // Como el servidor (SlotFinder::windows): un día cerrado gana; si no, las franjas especiales de esa fecha.
        const special = own.flatMap((r) => r.exceptions).filter((e) => e.date === date);
        if (special.some((e) => e.closed === true)) continue;
        const hours = special.filter((e) => e.start !== undefined && e.end !== undefined);
        if (hours.length > 0) {
            for (const e of hours) ranges.push([hhmmToMinutes(e.start ?? '00:00'), hhmmToMinutes(e.end ?? '00:00')]);
            continue;
        }
        if (shut) continue;
        for (const r of own.filter((x) => x.weekday === isoWeekday(date))) ranges.push([hhmmToMinutes(r.start), hhmmToMinutes(r.end)]);
    }
    ranges.sort((a, b) => a[0] - b[0]);
    const merged: [number, number][] = [];
    for (const r of ranges) {
        const prev = merged[merged.length - 1];
        if (prev && r[0] <= prev[1]) prev[1] = Math.max(prev[1], r[1]);
        else merged.push([r[0], r[1]]);
    }
    return merged;
}

/**
 * A qué hora abre la rejilla por horas al entrar: la primera hora del horario de atención o de una cita de los días a la
 * vista (lo que sea antes), una hora antes para dar contexto; las 8 si no hay nada.
 */
export function firstHour(rows: AvailabilityRow[], days: string[], items: Pick<Appointment, 'starts_at'>[], tz: string, staffIds: string[] = []): number {
    let first = 24 * 60;
    for (const d of days) {
        const open = openRanges(rows, d, staffIds)[0];
        if (open) first = Math.min(first, open[0]);
    }
    for (const a of items) first = Math.min(first, minutesOfDay(a.starts_at, tz));
    return first === 24 * 60 ? 8 : Math.max(0, Math.floor(first / 60) - 1);
}

export interface PlacedAppointment {
    appointment: Appointment;
    /** Minutos desde la medianoche. */
    top: number;
    /** Minutos de alto (al menos 20, para que se pueda tocar). */
    height: number;
    /** Carril dentro de un grupo de citas que se cruzan, y cuántos carriles tiene ese grupo. */
    lane: number;
    lanes: number;
}

/** Dónde va cada cita de un día en la rejilla: arriba y alto en minutos desde la medianoche, y las que se cruzan lado a lado. */
export function placeDay(items: Appointment[], tz: string): PlacedAppointment[] {
    const sorted = [...items].sort((x, y) => x.starts_at.localeCompare(y.starts_at) || x.ends_at.localeCompare(y.ends_at));
    const placed: PlacedAppointment[] = [];
    let group: PlacedAppointment[] = [];
    let laneEnds: number[] = [];
    let groupEnd = -1;
    const close = () => {
        for (const p of group) p.lanes = laneEnds.length;
        group = [];
        laneEnds = [];
    };
    for (const a of sorted) {
        const from = minutesOfDay(a.starts_at, tz);
        const sameDay = localDate(a.starts_at, tz) === localDate(a.ends_at, tz);
        const to = sameDay ? Math.max(from, minutesOfDay(a.ends_at, tz)) : 24 * 60;
        const bottom = Math.max(to, from + 20);
        if (from >= groupEnd) close();
        let lane = laneEnds.findIndex((e) => e <= from);
        if (lane === -1) {
            lane = laneEnds.length;
            laneEnds.push(bottom);
        } else {
            laneEnds[lane] = bottom;
        }
        groupEnd = Math.max(groupEnd, bottom);
        const p: PlacedAppointment = { appointment: a, top: from, height: bottom - from, lane, lanes: 1 };
        group.push(p);
        placed.push(p);
    }
    close();
    return placed;
}

/** Colores de la agenda cuando el servicio o la persona no tienen uno propio. */
export const PALETTE = ['#6366f1', '#0ea5e9', '#10b981', '#f59e0b', '#f43f5e', '#8b5cf6', '#14b8a6', '#f97316', '#ec4899', '#64748b'] as const;

const HEX = /^#[0-9a-fA-F]{6}$/;

/** El color propio (si es válido) o uno de la paleta, fijo para el mismo ID. */
export function colorFor(id: string | null | undefined, own: string | null | undefined): string {
    if (own && HEX.test(own)) return own;
    if (!id) return '#64748b';
    let hash = 0;
    for (const ch of id) hash = (hash * 31 + ch.charCodeAt(0)) >>> 0;
    return PALETTE[hash % PALETTE.length] ?? '#6366f1';
}

/** El color de una cita en el calendario: el de su servicio o el de quien atiende. */
export function appointmentColor(a: Appointment, by: ColorBy, staff: Pick<Staff, 'id' | 'color'>[]): string {
    if (by === 'staff') {
        const s = staff.find((x) => x.id === a.staff_id);
        return colorFor(a.staff_id ?? 'negocio', s?.color ?? null);
    }
    return colorFor(a.service?.id, a.service?.color ?? null);
}

/** Estados de la cita en el filtro: pendientes (agendadas o reprogramadas sin confirmar), confirmadas, asistió, no asistió y canceladas. */
export const STATUS_FILTERS = ['pending', 'confirmed', 'completed', 'no_show', 'cancelled'] as const;
export type StatusFilter = (typeof STATUS_FILTERS)[number];

export function statusGroup(status: AppointmentStatus): StatusFilter {
    return status === 'booked' || status === 'rescheduled' ? 'pending' : status;
}

export interface CalendarFilters {
    /** IDs de personas a la vista; vacío = todas. `''` es «sin persona» (el negocio). */
    staff: string[];
    services: string[];
    statuses: StatusFilter[];
}

/** De fábrica se ve todo menos lo cancelado. */
export const DEFAULT_FILTERS: CalendarFilters = { staff: [], services: [], statuses: ['pending', 'confirmed', 'completed', 'no_show'] };

export function applyFilters(items: Appointment[], f: CalendarFilters): Appointment[] {
    return items.filter(
        (a) =>
            (f.staff.length === 0 || f.staff.includes(a.staff_id ?? '')) &&
            (f.services.length === 0 || f.services.includes(a.service?.id ?? '')) &&
            f.statuses.includes(statusGroup(a.status)),
    );
}

/** Los filtros de los pagos por resolver (0.79.0), en el orden en que conviene atenderlos. */
export const PAYMENT_FILTERS = ['unplaced', 'refund_due', 'held', 'balance'] as const satisfies readonly (keyof PaymentCounts)[];

/** Una hora apartada como la pinta el calendario: ocupa su espacio igual que una cita. */
export function holdItem(h: BookingHold): Appointment {
    return {
        id: h.id, status: 'booked', channel: h.channel, starts_at: h.starts_at, ends_at: h.ends_at, service: h.service,
        staff_id: h.staff_id, contact: h.contact, lead_id: null, calendar_synced: false, hold: h,
    };
}

/** Hasta cuándo se guarda una hora: «10:45 a. m.» si es hoy, «7 ene, 10:45 a. m.» si es otro día. */
export function untilLabel(iso: string, tz: string, locale: string, now: Date = new Date()): { today: boolean; time: string } {
    const time = localTime(iso, tz, locale);
    if (localDate(iso, tz) === localDate(now.toISOString(), tz)) return { today: true, time };
    return { today: false, time: `${new Intl.DateTimeFormat(locale, { timeZone: tz, day: 'numeric', month: 'short' }).format(new Date(iso))}, ${time}` };
}

/** Cómo va el pago de una hora apartada, en palabras: «Espera el pago hasta las 10:45 a. m.». */
export function holdText(h: BookingHold, tz: string, locale: string, t: TFunction): string {
    if (h.status === 'unplaced') return t('agenda.pay.hold.unplaced', { amount: money(h.price, h.currency, locale) });
    if (h.processing) return t('agenda.pay.hold.processing');
    const { today, time } = untilLabel(h.pay_until, tz, locale);
    return t(today ? 'agenda.pay.hold.waits' : 'agenda.pay.hold.waitsDay', { time });
}

/** «Pagó $80.000 con Mercado Pago (PSE)»: lo que se sepa del pago. */
export function paidWith(p: AppointmentPayment, locale: string, t: TFunction): string {
    const paid = t('agenda.pay.paid', { amount: money(p.amount, p.currency ?? 'COP', locale) });
    if (p.provider === null) return paid;
    return `${paid} ${t('agenda.pay.with', { provider: p.provider })}${p.method !== null ? ` (${p.method})` : ''}`;
}

/** «Pagó $24.000 de $80.000 · Faltan $56.000» (0.82.0): lo dice el servidor, aquí no se resta nada. */
export function balanceText(b: BookingBalance, locale: string, t: TFunction): string {
    const [paid, total] = [money(b.paid, b.currency, locale), money(b.total, b.currency, locale)];
    if (Number(b.due) <= 0 && Number(b.paid) >= Number(b.total)) return t('agenda.pay.balance.all', { total });
    const rest = Number(b.due) > 0 ? dueText(b, locale, t) : Number(b.waived) > 0 ? t('agenda.pay.balance.waived', { amount: money(b.waived, b.currency, locale) }) : null;
    return [t('agenda.pay.balance.paidOf', { paid, total }), rest].filter((x) => x !== null).join(' · ');
}

/** «Faltan $56.000», o null si la cita no debe nada. */
export function dueText(b: BookingBalance | null | undefined, locale: string, t: TFunction): string | null {
    return b && Number(b.due) > 0 ? t('agenda.pay.balance.due', { due: money(b.due, b.currency, locale) }) : null;
}

/**
 * La cuenta de la devolución (0.85.0) de una cita que no se va a atender: en qué va y qué se puede anotar. La de una que sigue en pie
 * (`returnable`) solo dice cuánto se le devolvería si se cancela, así que aquí no cuenta.
 */
export function refundAccount(detail: AppointmentDetail | undefined): AppointmentReturnable | null {
    return detail !== undefined && (detail.payment_status === 'refund_due' || detail.status === 'cancelled') ? (detail.returnable ?? null) : null;
}

/** Al cancelarla se acordó devolverle solo una parte (0.85.0), y todavía falta algo de ella. */
export function agreedPart(account: AppointmentReturnable): boolean {
    return Number(account.due) > 0 && Number(account.due) < Number(account.left);
}

/**
 * De qué pagos sale lo que se devuelve y cuánto de cada uno (0.85.0), en el orden que manda el servidor (`returnable.payments`): del último
 * del saldo al que reservó la cita. Se cuenta en centavos para no arrastrar decimales.
 */
export function refundPlan<T extends { amount: string | null }>(payments: T[], amount: number): { payment: T; amount: number }[] {
    let rest = Math.round(amount * 100);
    return payments.flatMap((payment) => {
        const here = Math.min(rest, Math.round(Number(payment.amount ?? 0) * 100));
        rest -= here;
        return here > 0 ? [{ payment, amount: here / 100 }] : [];
    });
}

/** Pone o quita un valor de una lista de filtro. */
export function toggle<T>(list: T[], value: T): T[] {
    return list.includes(value) ? list.filter((x) => x !== value) : [...list, value];
}

const ACTIVE: AppointmentStatus[] = ['booked', 'confirmed', 'rescheduled'];

/** Qué se puede hacer con una cita según su estado y si ya pasó. */
export function actionsFor(a: Pick<Appointment, 'status' | 'starts_at'>, now = new Date()): AppointmentAction[] {
    if (!ACTIVE.includes(a.status)) return [];
    const started = new Date(a.starts_at) <= now;
    const out: AppointmentAction[] = [];
    if (!started && a.status !== 'confirmed') out.push('confirm');
    if (started) out.push('complete', 'no-show');
    if (!started) out.push('reschedule', 'cancel');
    return out;
}

export function statusTone(status: AppointmentStatus): 'default' | 'success' | 'warning' | 'destructive' | 'outline' | 'secondary' | 'info' {
    switch (status) {
        case 'confirmed':
            return 'info';
        case 'completed':
            return 'success';
        case 'no_show':
            return 'destructive';
        case 'cancelled':
            return 'outline';
        default:
            return 'warning';
    }
}

/** Cifras rápidas de lo que está a la vista: total, por confirmar, confirmadas y canceladas. */
export function tally(items: Appointment[]): { total: number; pending: number; confirmed: number; cancelled: number } {
    let pending = 0;
    let confirmed = 0;
    let cancelled = 0;
    for (const a of items) {
        const g = statusGroup(a.status);
        if (g === 'pending') pending++;
        else if (g === 'confirmed') confirmed++;
        else if (g === 'cancelled') cancelled++;
    }
    return { total: items.length - cancelled, pending, confirmed, cancelled };
}

/** «1 h 30 min», «45 min», «2 h». */
export function durationLabel(minutes: number): string {
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    if (h === 0) return `${m} min`;
    return m === 0 ? `${h} h` : `${h} h ${m} min`;
}

export interface DayHours {
    weekday: number;
    open: boolean;
    ranges: { start: string; end: string }[];
}

/** Las filas de horario de una persona (o del negocio) como una semana editable de lunes a domingo. */
export function toWeek(rows: AvailabilityRow[], staffId: string | null): { week: DayHours[]; exceptions: AvailabilityException[] } {
    const mine = rows.filter((r) => r.staff_id === staffId);
    const week = [1, 2, 3, 4, 5, 6, 7].map((weekday) => {
        const ranges = mine
            .filter((r) => r.weekday === weekday)
            .map((r) => ({ start: r.start, end: r.end }))
            .sort((a, b) => a.start.localeCompare(b.start));
        return { weekday, open: ranges.length > 0, ranges: ranges.length > 0 ? ranges : [{ start: '09:00', end: '17:00' }] };
    });
    const exceptions = mine.flatMap((r) => r.exceptions).sort((a, b) => a.date.localeCompare(b.date));
    return { week, exceptions };
}

/** La semana editable de vuelta a filas para la API; valida que cada franja cierre después de abrir y no se solape. */
export function fromWeek(week: DayHours[]): {
    rows: { weekday: number; start: string; end: string }[];
    error: { weekday: number; message: 'order' | 'overlap' } | null;
} {
    const rows: { weekday: number; start: string; end: string }[] = [];
    for (const day of week) {
        if (!day.open) continue;
        const ranges = [...day.ranges].sort((a, b) => a.start.localeCompare(b.start));
        let previousEnd = '';
        for (const r of ranges) {
            if (r.end <= r.start) return { rows: [], error: { weekday: day.weekday, message: 'order' } };
            if (previousEnd !== '' && r.start < previousEnd) return { rows: [], error: { weekday: day.weekday, message: 'overlap' } };
            previousEnd = r.end;
            rows.push({ weekday: day.weekday, start: r.start, end: r.end });
        }
    }
    return { rows, error: null };
}

/** La franja que se agrega después de la última de un día: una hora después de que cierra, de 3 horas (sin pasar de la medianoche). */
export function nextRange(ranges: { start: string; end: string }[]): { start: string; end: string } {
    const last = [...ranges].sort((a, b) => a.start.localeCompare(b.start)).at(-1);
    if (!last) return { start: '09:00', end: '17:00' };
    const start = Math.min(hhmmToMinutes(last.end) + 60, 23 * 60);
    return { start: minutesToHhmm(start), end: minutesToHhmm(Math.min(start + 180, 23 * 60 + 59)) };
}

/** Copia el horario de un día a otros días de la semana. */
export function copyDay(week: DayHours[], from: number, to: number[]): DayHours[] {
    const source = week.find((d) => d.weekday === from);
    if (!source) return week;
    return week.map((d) => (to.includes(d.weekday) && d.weekday !== from ? { ...d, open: source.open, ranges: source.ranges.map((r) => ({ ...r })) } : d));
}

/** Un resumen corto del horario: «Lun a vie · 9:00 – 17:00» o, si cambia, cuántos días abre. */
export function weekSummary(week: DayHours[]): { days: number[]; same: { start: string; end: string }[] | null } {
    const open = week.filter((d) => d.open);
    const key = (d: DayHours) => d.ranges.map((r) => `${r.start}-${r.end}`).join(',');
    const first = open[0];
    const same = first && open.every((d) => key(d) === key(first)) ? first.ranges : null;
    return { days: open.map((d) => d.weekday), same };
}

/** Los servicios que atiende una persona (sin lista en el servicio, la atienden todas). */
export function servicesOf(staffId: string, services: Pick<Service, 'id' | 'staff_ids' | 'active'>[]): string[] {
    return services.filter((s) => s.active && (s.staff_ids.length === 0 || s.staff_ids.includes(staffId))).map((s) => s.id);
}

/** Precio con separador de miles colombiano: 80000 → «$80.000». */
export function money(amount: string | number | null, currency: string, locale = 'es-CO'): string {
    if (amount === null || amount === '') return '—';
    const value = typeof amount === 'string' ? Number(amount) : amount;
    return tightCurrency(
        new Intl.NumberFormat(locale, {
            style: 'currency',
            currency,
            maximumFractionDigits: currency === 'COP' ? 0 : 2,
        }).format(value),
    );
}

/** Duraciones sugeridas en el editor del servicio (también se escribe cualquier otra). */
export const DURATIONS = [15, 30, 45, 60, 90] as const;

/** Cada cuántos minutos se ofrecen las horas (el servidor acepta solo estos). */
export const INTERVALS = [5, 10, 15, 20, 30, 45, 60, 90, 120] as const;

/** Las preguntas listas para guardar: sin las vacías, sin espacios de sobra y con opciones solo en las de lista. */
export function cleanQuestions(list: Question[]): Question[] {
    return list
        .map((q) => ({
            ...q,
            label: q.label.trim(),
            options: q.type === 'select' ? q.options.map((o) => o.trim()).filter((o) => o !== '') : [],
        }))
        .filter((q) => q.label !== '');
}

/** La primera pregunta de lista sin opciones (el servidor la rechaza): para avisar antes de guardar. */
export function questionWithoutOptions(list: Question[]): number {
    return cleanQuestions(list).findIndex((q) => q.type === 'select' && q.options.length === 0);
}

/** Días seguidos en tramos: [1,2,3,4,5,7] → [[1,5],[7,7]], para «Lun – vie, dom». */
export function dayRuns(days: number[]): [number, number][] {
    const runs: [number, number][] = [];
    for (const d of [...days].sort((a, b) => a - b)) {
        const last = runs.at(-1);
        if (last && d === last[1] + 1) last[1] = d;
        else runs.push([d, d]);
    }
    return runs;
}

/** Una fecha con horario especial: cerrada o con una o varias franjas (Cal.com «date overrides»). */
export interface DateOverride {
    date: string;
    closed: boolean;
    ranges: { start: string; end: string }[];
}

/** Las excepciones guardadas (una entrada por franja) agrupadas por fecha y en orden. */
export function toOverrides(exceptions: AvailabilityException[]): DateOverride[] {
    const byDate = new Map<string, DateOverride>();
    for (const ex of exceptions) {
        const o = byDate.get(ex.date) ?? { date: ex.date, closed: false, ranges: [] };
        if (ex.closed === true) o.closed = true;
        else if (ex.start !== undefined && ex.end !== undefined) o.ranges.push({ start: ex.start, end: ex.end });
        byDate.set(ex.date, o);
    }
    return [...byDate.values()]
        .map((o) => (o.closed ? { ...o, ranges: [] } : { ...o, ranges: o.ranges.sort((a, b) => a.start.localeCompare(b.start)) }))
        .sort((a, b) => a.date.localeCompare(b.date));
}

/** Las fechas especiales de vuelta a excepciones para la API, con la misma validación de franjas que la semana. */
export function fromOverrides(list: DateOverride[]): { exceptions: AvailabilityException[]; error: { date: string; message: 'order' | 'overlap' | 'empty' } | null } {
    const exceptions: AvailabilityException[] = [];
    for (const o of [...list].sort((a, b) => a.date.localeCompare(b.date))) {
        if (o.closed) {
            exceptions.push({ date: o.date, closed: true });
            continue;
        }
        if (o.ranges.length === 0) return { exceptions: [], error: { date: o.date, message: 'empty' } };
        const ranges = [...o.ranges].sort((a, b) => a.start.localeCompare(b.start));
        let previousEnd = '';
        for (const r of ranges) {
            if (r.end <= r.start) return { exceptions: [], error: { date: o.date, message: 'order' } };
            if (previousEnd !== '' && r.start < previousEnd) return { exceptions: [], error: { date: o.date, message: 'overlap' } };
            previousEnd = r.end;
            exceptions.push({ date: o.date, start: r.start, end: r.end });
        }
    }
    return { exceptions, error: null };
}

const CITIES: Record<string, string> = { Bogota: 'Bogotá', 'Mexico City': 'Ciudad de México', Merida: 'Mérida', Cancun: 'Cancún' };

/** «America/Bogota» → «Bogotá», como lo dice la página de reservas (`PublicBooking::zone`). */
export function zoneCity(tz: string): string {
    const city = (tz.split('/').pop() ?? tz).replace(/_/g, ' ');
    return CITIES[city] ?? city;
}
