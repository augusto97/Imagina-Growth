import type { TFunction } from 'i18next';
import { formatNumber, formatPercent } from '@/lib/format';
import { dateLabel, hourLabel, whenLabel } from '../sendWindow';

/*
 * El ritmo de una campaña (0.93.0, docs/diseno/reglas-y-ritmo.md §5) en palabras. Cuándo termina lo calcula el servidor
 * (`Pace\PaceForecast`), una sola cuenta para «¿Cuándo?», la revisión y la página de la campaña: aquí solo se escribe.
 */

export type PaceHours = 'legal' | 'team' | { from: string; to: string };

/** Cuántas personas por tanda, cada cuántos minutos, en qué horario y con cuántos chats esperando se detiene (null: tandas fijas). */
export interface Pace {
    size: number;
    every: number;
    hours: PaceHours;
    pause_at: number | null;
    resume_at: number | null;
}

export type PaceWait = 'hours' | 'legal' | 'limit' | 'warmup' | 'ab';

export interface PaceForecast {
    people: number;
    /** Todavía no hay una revisión: a quiénes les llega de verdad puede cambiar. */
    estimated: boolean;
    /** Con cuántas por tanda alcanzan todas antes de la hora límite; null si ya alcanzan o si no hay cómo. */
    fits_with: number | null;
    per_day: number | null;
    starts_at: string | null;
    ends_at: string | null;
    batches: number;
    days: { date: string; people: number }[];
    left_out: number;
    because: PaceWait[];
    waits_for: PaceWait | 'between' | null;
    closed_days: { date: string; holiday: string | null }[];
    too_long: boolean;
}

/** De dónde sale lo que se propone. */
export interface PaceBasis {
    campaigns: number;
    sent: number;
    replied: number;
    reply_rate: number | null;
    per_hour: number | null;
    hours: number;
    /** Con la IA atendiendo, qué parte de los chats le toca a una persona. */
    to_people: number | null;
    chats_per_hour: number | null;
}

/** `plain`: solo faltan los que esperan a que Meta apruebe el mensaje sin cupón. */
export type PaceState = 'not_started' | 'sending' | 'between' | 'chats' | 'plain' | 'paused' | 'done' | PaceWait;

export interface PaceStatus {
    state: PaceState;
    next_at: string | null;
    /** Los que esperan respuesta ahora; null con tandas fijas. */
    chats: number | null;
    waiting: { since: string; chats: number } | null;
    ignoring: boolean;
    batch: { n: number; sent: number; at: string } | null;
    pauses: { count: number; last: { from: string; to: string; chats: number } | null };
    left_out: number;
    forecast: PaceForecast | null;
}

/** GET campaigns/{id}/pace */
export interface PaceView {
    pace: Pace | null;
    status: PaceStatus | null;
    proposal: { pace: Pace; basis: PaceBasis; forecast: PaceForecast | null };
    chats: number;
    /** El horario de atención en palabras; null si no hay. */
    team_hours: string | null;
}

export const EVERY = [5, 10, 15, 20, 30, 60, 120, 240, 1440] as const;

/** Los tamaños del control: los que se entienden de un vistazo. Uno propuesto por el servidor siempre está entre ellos. */
export const SIZES = [10, 20, 30, 50, 75, 100, 150, 200, 300, 500, 750, 1000, 1500, 2000, 3000, 5000] as const;

export const MAX_CHATS = 500;

/** El lugar del control que más se acerca a ese tamaño. */
export function sizeIndex(size: number): number {
    let best = 0;
    SIZES.forEach((s, i) => {
        if (Math.abs(s - size) < Math.abs((SIZES[best] ?? 0) - size)) best = i;
    });
    return best;
}

/** Con cuántos chats sigue si se detiene con esos: dos de cada tres, y siempre menos (lo mismo que el servidor). */
export function resumeFor(pauseAt: number): number {
    return Math.max(0, Math.min(pauseAt - 1, Math.floor((pauseAt * 2) / 3)));
}

export function samePace(a: Pace | null | undefined, b: Pace | null | undefined): boolean {
    if (!a || !b) return !a && !b;
    const hours = (p: Pace) => (typeof p.hours === 'string' ? p.hours : `${p.hours.from}-${p.hours.to}`);
    return a.size === b.size && a.every === b.every && a.pause_at === b.pause_at && a.resume_at === b.resume_at && hours(a) === hours(b);
}

/** ¿La franja propia está al revés o incompleta? */
export function hoursProblem(hours: PaceHours): boolean {
    return typeof hours !== 'string' && (hours.from === '' || hours.to === '' || hours.from >= hours.to);
}

/** «50 personas cada 10 minutos, de 8:00 a 18:00». */
export function paceSummary(t: TFunction, pace: Pace, locale: string): string {
    const vars = { n: formatNumber(pace.size, locale), every: t(`campaignPace.everyOption.${pace.every}`) };
    if (typeof pace.hours === 'string') return t(`campaignPace.summary.${pace.hours}`, vars);
    return t('campaignPace.summary.between', { ...vars, from: hourLabel(pace.hours.from), to: hourLabel(pace.hours.to) });
}

/** «…: terminas mañana a las 11:00 a. m.», lo que se lee de primero. */
export function paceHeadline(t: TFunction, pace: Pace, forecast: PaceForecast, locale: string, timeZone: string, now?: Date): string {
    const summary = paceSummary(t, pace, locale);
    if (forecast.too_long) return t('campaignPace.headline.tooLong', { summary });
    if (forecast.ends_at === null) return t('campaignPace.headline.nobody', { summary });
    const when = whenLabel(t, forecast.ends_at, locale, timeZone, now);
    return forecast.batches === 1 && forecast.left_out === 0 ? t('campaignPace.headline.one', { when }) : t('campaignPace.headline.ends', { summary, when });
}

/** «Empieza mañana a las 8:00 a. m.», cuando no empieza ya; en una que ya va saliendo, cuándo sale la siguiente tanda. */
export function startNote(t: TFunction, forecast: PaceForecast, locale: string, timeZone: string, running = false, now: Date = new Date()): string[] {
    if (forecast.starts_at === null || new Date(forecast.starts_at).getTime() - now.getTime() < 5 * 60_000) return [];
    return [t(running ? 'campaignPace.page.between' : 'campaignPace.startsAt', { when: whenLabel(t, forecast.starts_at, locale, timeZone, now) })];
}

/** «50 cada 10 minutos», donde no cabe más. */
export function paceShort(t: TFunction, pace: Pace, locale: string): string {
    return t('campaignPace.summary.short', { n: formatNumber(pace.size, locale), every: t(`campaignPace.everyOption.${pace.every}`) });
}

/** Lo que ya cuenta la hora de terminar y los días en que no sale nadie. */
export function forecastNotes(t: TFunction, forecast: PaceForecast, locale: string): string[] {
    const list = new Intl.ListFormat(locale, { type: 'conjunction' });
    const out: string[] = [];
    if (forecast.because.length > 0) {
        out.push(t('campaignPace.counts', { list: list.format(forecast.because.map((b) => t(`campaignPace.because.${b}`, { perDay: formatNumber(forecast.per_day ?? 0, locale) }))) }));
    }
    // Un domingo se sabe; un festivo no siempre.
    const holiday = forecast.closed_days.find((d) => d.holiday !== null);
    if (holiday) out.push(t('campaignPace.closedHoliday', { day: dateLabel(holiday.date, locale), name: holiday.holiday }));
    if (forecast.days.length > 1 && forecast.days.length <= 7) {
        const day = (date: string) => new Intl.DateTimeFormat(locale, { weekday: 'long', timeZone: 'UTC' }).format(new Date(`${date}T12:00:00Z`));
        out.push(t('campaignPace.byDay', { list: list.format(forecast.days.map((d) => t('campaignPace.byDayItem', { day: day(d.date), n: formatNumber(d.people, locale) }))) }));
    }
    return out;
}

/** De dónde sale lo que se propone, con las cifras del negocio; null cuando son tandas fijas por correo o SMS. */
export function basisText(t: TFunction, basis: PaceBasis, locale: string): string {
    const vars = {
        rate: formatNumber(Math.round((basis.reply_rate ?? 0) * 1000) / 10, locale),
        perHour: formatNumber(basis.per_hour ?? 0, locale),
        chats: formatNumber(Math.max(1, Math.round(basis.chats_per_hour ?? 0)), locale),
    };
    const key = basis.reply_rate !== null ? (basis.per_hour !== null ? 'both' : 'rate') : basis.per_hour !== null ? 'team' : 'none';
    const text = t(`campaignPace.basis.${key}`, vars);
    return key === 'both' && basis.to_people !== null ? `${text} ${t('campaignPace.basis.ai', { pct: formatPercent(basis.to_people, locale) })}` : text;
}
