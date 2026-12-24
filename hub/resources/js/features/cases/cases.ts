import type { TFunction } from 'i18next';
import { parseApiDate } from '@/lib/format';
import { dateTimeFormat, numberFormat } from '@/lib/intlCache';
import { recall, remember } from '@/lib/tabMemory';
import { CASE_PERIODS, CASE_STATES, type CaseAbout, type CaseDetail, type CaseEvent, type CaseLimits, type CasePeriod, type CaseRoute, type CaseRow, type CaseState, type CaseStatus, type CaseStep, type CaseTone } from './types';

/*
 * Los casos en palabras (0.91.0, docs/diseno/casos-pqr-ayuda.md §2): el plazo, en qué va, por dónde le llega al cliente y lo que se está
 * escribiendo. Los días hábiles y si va a tiempo los cuenta el hub (`CaseDeadline`): aquí solo se dicen. Lógica pura, con pruebas en `cases.test.ts`.
 */

export const DEFAULT_CASE_PERIOD: CasePeriod = 30;

/** El filtro de la dirección. Quien busca un número lo encuentra aunque ya se haya cerrado: sin elegir filtro, busca en todos. */
export function parseState(param: string | null, q: string): CaseState {
    return (CASE_STATES as readonly string[]).includes(param ?? '') ? (param as CaseState) : q !== '' ? 'all' : 'open';
}

export function parsePeriod(param: string | null): CasePeriod {
    const days = param === null || param === '' ? NaN : Number(param);
    return (CASE_PERIODS as readonly number[]).includes(days) ? (days as CasePeriod) : DEFAULT_CASE_PERIOD;
}

/** Cómo se escriben las fechas: el idioma y la zona del negocio, y la hora de ahora. */
export interface CaseClock {
    t: TFunction;
    locale: string;
    timeZone: string | undefined;
    now: Date;
}

const TEN_MONTHS = 10 * 30 * 86_400_000;

function dayText(at: Date, timeZone: string | undefined, { locale, now }: Pick<CaseClock, 'locale' | 'now'>): string {
    const far = Math.abs(at.getTime() - now.getTime()) > TEN_MONTHS;
    return dateTimeFormat(locale, { day: 'numeric', month: 'long', ...(far ? { year: 'numeric' } : {}), timeZone }).format(at);
}

/** «19 de enero», como en el mensaje que le llega al cliente (`CaseTexts::day`): con el año solo si queda a más de diez meses. */
export function caseDay(day: string, clock: Pick<CaseClock, 'locale' | 'now'>): string {
    const at = new Date(`${day}T12:00:00Z`);
    return Number.isNaN(at.getTime()) ? day : dayText(at, 'UTC', clock);
}

/** «24 de diciembre, 3:15 p. m.», en la hora del negocio. */
export function momentText(iso: string, clock: Pick<CaseClock, 'locale' | 'now' | 'timeZone'>): string {
    const at = parseApiDate(iso);
    if (Number.isNaN(at.getTime())) return '';
    return `${dayText(at, clock.timeZone, clock)}, ${dateTimeFormat(clock.locale, { hour: 'numeric', minute: '2-digit', timeZone: clock.timeZone }).format(at)}`;
}

/** Hoy, en la fecha del negocio: `2026-12-24`. */
export function businessDay({ now, timeZone }: Pick<CaseClock, 'now' | 'timeZone'>): string {
    const parts = dateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone }).formatToParts(now);
    const get = (type: string) => parts.find((p) => p.type === type)?.value ?? '';
    return `${get('year')}-${get('month')}-${get('day')}`;
}

/** El día de un momento, en la fecha del negocio. */
export const dayOf = (iso: string, timeZone: string | undefined): string => businessDay({ now: parseApiDate(iso), timeZone });

/** Ese momento como lo pide un campo de fecha y hora (`2026-12-24T15:04`), en la hora del negocio. */
export function localMinute({ now, timeZone }: Pick<CaseClock, 'now' | 'timeZone'>): string {
    const time = dateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone }).format(now);
    return `${businessDay({ now, timeZone })}T${time}`;
}

const plus = (day: string, days: number, months = 0): string => {
    const at = new Date(`${day}T12:00:00Z`);
    at.setUTCMonth(at.getUTCMonth() + months, at.getUTCDate() + days);
    return at.toISOString().slice(0, 10);
};

/** Más tiempo: desde el día siguiente al que tiene (o desde hoy, si ya pasó) y hasta seis meses (`CaseDesk::MAX_MONTHS`); se propone una semana, sin caer en fin de semana. */
export function extendDates(due: string, today: string): { min: string; value: string; max: string } {
    const from = due < today ? today : due;
    const week = plus(from, 7);
    const weekday = new Date(`${week}T12:00:00Z`).getUTCDay();
    return { min: due < today ? today : plus(due, 1), value: weekday === 6 ? plus(week, 2) : weekday === 0 ? plus(week, 1) : week, max: plus(today, -1, 6) };
}

export const tomorrow = (today: string): string => plus(today, 1);

/** El día para volver a mirar uno que espera a otra empresa. */
export function checkText(day: string, clock: CaseClock): { text: string; due: boolean } {
    const today = businessDay(clock);
    if (day === today) return { text: clock.t('cases.check.today'), due: true };
    return { text: clock.t(day < today ? 'cases.check.past' : 'cases.check.next', { day: caseDay(day, clock) }), due: day < today };
}

export const isOpen = (status: CaseStatus): boolean => status !== 'resolved' && status !== 'cancelled';

/** «en 4 días hábiles», «en un día hábil» o «el mismo día». */
export function tookText(days: number, t: TFunction): string {
    return days === 0 ? t('cases.deadline.sameDay') : t('cases.deadline.took', { count: days });
}

/** Cuánto falta para responder o hace cuánto se venció; de uno cerrado, cómo terminó. `tone` dice de qué color. */
export function deadline(c: Pick<CaseRow, 'status' | 'tone' | 'left' | 'due_on' | 'on_time' | 'took'>, clock: CaseClock): { text: string; tone: CaseTone } {
    const { t } = clock;
    if (c.status === 'cancelled') return { text: t('cases.deadline.cancelled'), tone: null };
    if (c.status === 'resolved') {
        if (c.took === null) return { text: t(c.on_time === false ? 'cases.deadline.wasLate' : 'cases.deadline.wasOnTime'), tone: c.on_time === false ? 'soon' : null };
        return { text: t(c.on_time === false ? 'cases.deadline.doneLate' : 'cases.deadline.doneOnTime', { took: tookText(c.took, t) }), tone: c.on_time === false ? 'soon' : null };
    }
    const left = c.left ?? 0;
    if (c.tone === 'late') {
        // Se venció un viernes y es sábado: todavía no pasa ningún día hábil.
        return { text: left === 0 ? t('cases.deadline.lateOn', { day: caseDay(c.due_on, clock) }) : t('cases.deadline.late', { count: Math.abs(left) }), tone: 'late' };
    }
    return { text: c.tone === 'today' ? t('cases.deadline.today') : t('cases.deadline.left', { count: left }), tone: c.tone };
}

export type StatusKey = 'received' | 'reviewing' | 'waiting_customer' | 'waiting_other' | 'resolved' | 'cancelled';

/** En qué va, diciendo a quién se espera. */
export function statusKey(c: Pick<CaseRow, 'status' | 'waiting_on'>): StatusKey {
    return c.status === 'waiting' ? (c.waiting_on === 'customer' ? 'waiting_customer' : 'waiting_other') : c.status;
}

/** Lo que pesa un archivo: «820 KB», «3,4 MB». */
export function weight(bytes: number, locale: string): string {
    const kb = bytes / 1024;
    return kb < 1024 ? `${Math.max(1, Math.round(kb))} KB` : `${numberFormat(locale, { maximumFractionDigits: 1 }).format(kb / 1024)} MB`;
}

export const stepsLeft = (steps: readonly Pick<CaseStep, 'done_at'>[]): number => steps.filter((s) => s.done_at === null).length;

/** El primer nombre; null si no hay o es un número (`shortName` de la bandeja). */
function firstName(name: string | null | undefined): string | null {
    const first = (name ?? '').trim().split(/\s+/)[0] ?? '';
    return first === '' || /^[+\d]/.test(first) ? null : first;
}

/** Cómo se le dice al cliente en los botones: «Ana», o «el cliente» si no hay nombre o es un número. */
export function customerName(c: { contact: { name: string | null } | null }, t: TFunction): string {
    return firstName(c.contact?.name) ?? t('cases.customer');
}

/** «a Ana» o «al cliente»: «Escribirle a Ana», «Enviarle al cliente». */
export function toCustomer(c: { contact: { name: string | null } | null }, t: TFunction): string {
    const name = firstName(c.contact?.name);
    return name !== null ? t('cases.toName', { name }) : t('cases.toCustomer');
}

/** El pedido que nombra en lo que dijo, si es uno solo de los suyos: «me llegó el 4461 golpeado». Un precio no cuenta. */
export function mentioned(text: string, about: readonly CaseAbout[]): string {
    const named = about.filter((a) => {
        if (a.type !== 'order' || a.number.length < 3) return false;
        const number = a.number.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        return new RegExp(`(^|[^\\p{L}\\p{N}$.,])${number}(?![\\p{L}\\p{N}]|[.,]\\d)`, 'iu').test(text);
    });
    return named.length === 1 && named[0] !== undefined ? `order:${named[0].id}` : '';
}

/* --- Por dónde le llega --- */

export type RouteKey = 'chat' | 'away' | 'whatsapp' | 'template' | 'email' | 'blocked' | 'template_missing' | 'known' | 'email_account' | 'address' | 'erased';

/**
 * Por dónde va a salir lo que se le escriba. Si no hay cómo, solo queda en su página y se dice lo que más ayuda a arreglarlo: no sirve de nada
 * pedir una plantilla para alguien que está bloqueado, ni un correo del negocio para quien nunca dejó el suyo.
 */
export function routeKey(route: CaseRoute | null): RouteKey {
    if (route === null) return 'erased';
    if (route.via === 'chat') return route.away ? 'away' : 'chat';
    if (route.via !== 'page') return route.via;
    if (route.missing.includes('blocked')) return 'blocked';
    if (route.missing.includes('template')) return 'template_missing';
    if (route.missing.includes('known')) return 'known';
    return route.missing.includes('email_account') ? 'email_account' : 'address';
}

/** Le llega algo más que lo que queda en su página. */
export const reaches = (route: CaseRoute | null): boolean => route !== null && route.via !== 'page';

/* --- Lo que cambió mientras se escribía --- */

/** Lo que puede cambiar lo que se iba a hacer (`CaseDesk::MATTERS`). */
const MATTERS: readonly CaseEvent['kind'][] = ['edited', 'assigned', 'waiting', 'note', 'told', 'added', 'step', 'extended', 'resolved', 'reopened', 'cancelled'];

/** Lo que hizo otra persona, el agente o el cliente después de lo último que se vio. */
export function newsFrom(c: Pick<CaseDetail, 'history'>, since: string | null): CaseEvent[] {
    return since === null ? [] : c.history.filter((e) => e.id > since && !e.mine && MATTERS.includes(e.kind));
}

/* --- Borradores: uno por caso y por puerta --- */

/** A quién se le escribe: una nota para el equipo, al cliente, o la respuesta con la que se resuelve. */
export type CaseDoor = 'note' | 'tell' | 'resolve';

const DRAFTS = 'case-drafts';
const FILES = 'case-draft-files';
const MAX_DRAFTS = 40;
const chosen = new Map<string, File[]>();

const savedDrafts = () => (recall(DRAFTS) ?? {}) as Partial<Record<string, string>>;
const slot = (id: string, door: CaseDoor) => `${id}:${door}`;

/**
 * Lo que se dejó a medias. Cada puerta tiene el suyo, así lo que era para el equipo nunca aparece en lo del cliente. Vive en la pestaña de quien
 * lo escribe (`lib/tabMemory.ts`), también después de recargar; los archivos elegidos, solo mientras no se recargue.
 */
export function caseDraft(id: string, door: CaseDoor): string {
    return savedDrafts()[slot(id, door)] ?? '';
}

/** De quién son se sabe por la pestaña: al cerrar sesión se olvida la lista, y con ella los archivos. */
const withFiles = () => (recall(FILES) ?? []) as string[];

export const draftFiles = (id: string, door: CaseDoor): File[] => (withFiles().includes(slot(id, door)) ? (chosen.get(slot(id, door)) ?? []) : []);

export function keepCaseDraft(id: string, door: CaseDoor, text: string, files: File[] = []): void {
    const key = slot(id, door);
    if (files.length > 0) {
        chosen.set(key, files);
        if (!withFiles().includes(key)) remember(FILES, [...withFiles(), key]);
    } else if (chosen.delete(key)) {
        remember(
            FILES,
            withFiles().filter((k) => k !== key),
        );
    }
    const { [key]: old, ...others } = savedDrafts();
    if (text.trim() === '') {
        if (old !== undefined) remember(DRAFTS, others);
    } else if (old !== text) {
        remember(DRAFTS, Object.fromEntries([...Object.entries(others), [key, text]].slice(-MAX_DRAFTS)));
    }
}

export const clearCaseDraft = (id: string, door: CaseDoor): void => keepCaseDraft(id, door, '');

/* --- Archivos --- */

interface Sized {
    name: string;
    type: string;
    size: number;
}

/** De los que se eligieron, cuáles caben y por qué los otros no. `have`: los que ya estaban. */
export function fits<F extends Sized>(files: readonly F[], have: readonly Sized[], limits: CaseLimits): { ok: F[]; skipped: Record<'type' | 'size' | 'many' | 'total', string[]> } {
    const ok: F[] = [];
    const skipped = { type: [] as string[], size: [] as string[], many: [] as string[], total: [] as string[] };
    let weight = have.reduce((sum, f) => sum + f.size, 0);
    for (const file of files) {
        const why = !limits.types.includes(file.type)
            ? 'type'
            : file.size > limits.fileMb * 1024 * 1024
              ? 'size'
              : have.length + ok.length >= limits.files
                ? 'many'
                : weight + file.size > limits.totalMb * 1024 * 1024
                  ? 'total'
                  : null;
        if (why !== null) {
            skipped[why].push(file.name);
            continue;
        }
        ok.push(file);
        weight += file.size;
    }
    return { ok, skipped };
}
