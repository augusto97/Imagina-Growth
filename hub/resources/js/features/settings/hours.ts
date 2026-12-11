import type { TFunction } from 'i18next';

/*
 * El único horario de atención (Tu negocio, 0.34.0, A11): un horario por día y «cerrado en festivos», el mismo
 * `BusinessHours` del hub (`workspace.settings.business_hours`). Lógica pura, probada con Vitest; la comparten Tu
 * negocio, la bienvenida, el agente, el perfil de WhatsApp y el botón de WhatsApp.
 */

/** Las llaves guardadas, de lunes (1) a domingo (7). */
export const DAY_KEYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as const;
export type DayKey = (typeof DAY_KEYS)[number];

/** Cada día «HH:MM-HH:MM» o null (cerrado). */
export type BusinessHours = Record<DayKey, string | null> & { closed_holidays: boolean };

/** Una franja para todos los días, como se guardaba antes de la 0.34.0. */
export interface LegacyHours {
    days: number[];
    start: string;
    end: string;
}

export interface DayRange {
    start: string;
    end: string;
}

/** Una fila del editor: el día (1 … 7), si abre y su franja (se recuerda aunque esté cerrado). */
export interface HoursRow {
    day: number;
    open: boolean;
    start: string;
    end: string;
}

export interface HoursDraft {
    rows: HoursRow[];
    closedHolidays: boolean;
}

/** Lunes a viernes de 8:00 a 18:00; fines de semana y festivos cerrados. */
export const DEFAULT_HOURS: BusinessHours = {
    mon: '08:00-18:00',
    tue: '08:00-18:00',
    wed: '08:00-18:00',
    thu: '08:00-18:00',
    fri: '08:00-18:00',
    sat: null,
    sun: null,
    closed_holidays: true,
};

const TIME = /^([01]\d|2[0-3]):[0-5]\d$/;
const RANGE = /^(([01]\d|2[0-3]):[0-5]\d)-(([01]\d|2[0-3]):[0-5]\d)$/;

function range(value: unknown): string | null {
    if (typeof value !== 'string') return null;
    const m = RANGE.exec(value);
    return m && (m[1] ?? '') < (m[3] ?? '') ? `${m[1] ?? ''}-${m[3] ?? ''}` : null;
}

/** Lo guardado, de cualquier forma (por día o la de antes), como un horario por día; null si no es un horario. */
export function normalizeHours(raw: unknown): BusinessHours | null {
    if (typeof raw !== 'object' || raw === null || Array.isArray(raw)) return null;
    const value = raw as Record<string, unknown>;
    const closedHolidays = typeof value.closed_holidays === 'boolean' ? value.closed_holidays : true;
    const perDay = DAY_KEYS.some((k) => k in value);
    if (!perDay && Array.isArray(value.days)) {
        const days = value.days.filter((d): d is number => typeof d === 'number');
        const start = typeof value.start === 'string' && TIME.test(value.start) ? value.start : '08:00';
        const end = typeof value.end === 'string' && TIME.test(value.end) ? value.end : '18:00';
        const span = range(`${start}-${end}`);
        const out = { closed_holidays: closedHolidays } as BusinessHours;
        DAY_KEYS.forEach((k, i) => {
            out[k] = days.includes(i + 1) ? span : null;
        });
        return out;
    }
    const out = { closed_holidays: closedHolidays } as BusinessHours;
    DAY_KEYS.forEach((k) => {
        out[k] = range(value[k]);
    });
    return out;
}

/** El horario guardado en `workspace.settings.business_hours` (o el de fábrica, si todavía no se definió). */
export function hoursFromSettings(settings: unknown): { hours: BusinessHours; defined: boolean } {
    const raw = typeof settings === 'object' && settings !== null ? (settings as Record<string, unknown>).business_hours : undefined;
    const hours = normalizeHours(raw);
    return hours ? { hours, defined: true } : { hours: { ...DEFAULT_HOURS }, defined: false };
}

/** La franja de un día (1 = lunes … 7 = domingo), o null si cierra. */
export function dayRange(hours: BusinessHours, day: number): DayRange | null {
    const key = DAY_KEYS[day - 1];
    const value = key ? range(hours[key]) : null;
    if (!value) return null;
    const [start = '', end = ''] = value.split('-');
    return { start, end };
}

/** Los días que abre. */
export function openDays(hours: BusinessHours): number[] {
    return [1, 2, 3, 4, 5, 6, 7].filter((d) => dayRange(hours, d) !== null);
}

/** La apertura más temprana y el cierre más tarde de la semana (lo que entiende el botón de WhatsApp del plugin). */
export function hoursSpan(hours: BusinessHours): DayRange | null {
    const ranges = [1, 2, 3, 4, 5, 6, 7].map((d) => dayRange(hours, d)).filter((r): r is DayRange => r !== null);
    if (ranges.length === 0) return null;
    return {
        start: ranges.map((r) => r.start).sort()[0] ?? '',
        end: ranges
            .map((r) => r.end)
            .sort()
            .reverse()[0] ?? '',
    };
}

/** Los días abiertos agrupados por franja igual, en el orden del primer día de cada grupo. */
export function hoursGroups(hours: BusinessHours): { days: number[]; range: DayRange }[] {
    const groups: { days: number[]; range: DayRange }[] = [];
    for (const day of openDays(hours)) {
        const r = dayRange(hours, day);
        if (!r) continue;
        const same = groups.find((g) => g.range.start === r.start && g.range.end === r.end);
        if (same) same.days.push(day);
        else groups.push({ days: [day], range: r });
    }
    return groups;
}

/** Las filas del editor: los días cerrados recuerdan la franja más común para cuando se vuelvan a abrir. */
export function rowsFromHours(hours: BusinessHours): HoursDraft {
    const common = hoursGroups(hours).sort((a, b) => b.days.length - a.days.length)[0]?.range ?? { start: '08:00', end: '18:00' };
    return {
        rows: [1, 2, 3, 4, 5, 6, 7].map((day) => {
            const r = dayRange(hours, day);
            return { day, open: r !== null, start: r?.start ?? common.start, end: r?.end ?? common.end };
        }),
        closedHolidays: hours.closed_holidays,
    };
}

/** Lo que se guarda (`PATCH /api/w/{ws}` con `business_hours`). */
export function hoursFromRows(draft: HoursDraft): BusinessHours {
    const out = { closed_holidays: draft.closedHolidays } as BusinessHours;
    DAY_KEYS.forEach((k, i) => {
        const row = draft.rows[i];
        out[k] = row?.open ? `${row.start}-${row.end}` : null;
    });
    return out;
}

/** La franja de un día en todos los días que abren. */
export function copyToOpenDays(draft: HoursDraft, day: number): HoursDraft {
    const from = draft.rows.find((r) => r.day === day);
    if (!from) return draft;
    return { ...draft, rows: draft.rows.map((r) => (r.open ? { ...r, start: from.start, end: from.end } : r)) };
}

/** Qué falta antes de guardar: los días que cierran antes de abrir y si no abre ningún día. */
export function hoursProblems(draft: HoursDraft): { days: number[]; noDays: boolean } {
    return {
        days: draft.rows.filter((r) => r.open && !(TIME.test(r.start) && TIME.test(r.end) && r.start < r.end)).map((r) => r.day),
        noDays: !draft.rows.some((r) => r.open),
    };
}

const clock = (value: string) => value.replace(/^0(\d)/, '$1');

/**
 * Los días de un grupo en palabras («lunes a viernes», «sábado y domingo», «lunes, miércoles y viernes», «todos los
 * días») con los nombres de `business.hours.long`.
 */
export function daysWords(days: number[], t: TFunction): string {
    const name = (d: number) => t(`business.hours.long.${String(d)}`);
    if (days.length === 7) return t('business.hours.words.everyDay');
    const consecutive = days.length > 2 && days.every((d, i) => i === 0 || d === (days[i - 1] ?? 0) + 1);
    if (consecutive) return t('business.hours.words.range', { from: name(days[0] ?? 1), to: name(days[days.length - 1] ?? 7) });
    if (days.length === 1) return name(days[0] ?? 1);
    return t('business.hours.words.list', { list: days.slice(0, -1).map(name).join(', '), last: name(days[days.length - 1] ?? 7) });
}

/**
 * El horario en una línea: «lunes a viernes de 8:00 a 18:00; sábado de 9:00 a 13:00». Null si no abre ningún día.
 * Con `holidays`, agrega «festivos cerrado» o «abre los festivos».
 */
export function describeHours(hours: BusinessHours, t: TFunction, options: { holidays?: boolean } = {}): string | null {
    const groups = hoursGroups(hours);
    if (groups.length === 0) return null;
    const line = groups
        .map((g) => t('business.hours.words.group', { days: daysWords(g.days, t), start: clock(g.range.start), end: clock(g.range.end) }))
        .join('; ');
    if (!options.holidays) return line;
    return `${line}. ${t(hours.closed_holidays ? 'business.hours.words.holidaysClosed' : 'business.hours.words.holidaysOpen')}`;
}
