import type { TFunction } from 'i18next';
import type { ListFilters } from '../api';
import { formatDuration } from '../lib';
import { type PersonStatus, proposedMinutes } from '../teamStatus';
import type { InboxChannel } from '../types';

/*
 * La pestaña «Ahora» de Conversaciones (0.88.0, docs/diseno/equipo-en-orden.md §5): qué pide actuar, en qué orden van las personas, qué
 * lista abre cada cifra y cómo se dice. Los números los cuenta el hub (`Queries\InboxNow`). Lógica pura, con pruebas en `now.test.ts`.
 */

export interface Waits {
    waiting: number;
    /** De esos, los que llevan más de `InboxNow.minutes`. */
    late: number;
    /** Desde cuándo espera el que más lleva. */
    since: string | null;
}

export interface NowRow {
    id: string;
    name: string;
    channel: InboxChannel | null;
    since: string | null;
    late: boolean;
    hold: string | null;
    /** La IA preguntó algo que no sabe y espera que alguien se lo conteste para decírselo (0.87.0). */
    asks: boolean;
    assignee: { id: string; name: string } | null;
    team: string | null;
}

/** `status` null: ya no atiende la bandeja, pero le quedan chats. */
export interface NowPerson extends PersonStatus, Waits {
    id: string;
    name: string;
    me: boolean;
    version: string | null;
    open: number;
}

export interface NowTeam extends Waits {
    id: string;
    name: string;
    online: number;
}

/** Un «Pasar los chats» o un «Repartir ahora», mientras corre y diez minutos más. */
export interface Transfer {
    id: string;
    status: 'running' | 'done' | 'failed' | 'undoing' | 'undone';
    /** null: los que esperaban sin asignar (los de `team`, si fue la cola de uno). */
    from: { id: string; name: string } | null;
    team: string | null;
    /** null: se repartieron. */
    to: { id: string; name: string } | null;
    by: { id: string; name: string } | null;
    total: number;
    position: number;
    moved: number;
    /** Los que no cupieron en nadie. */
    unplaced: number;
    undone: number;
    can_undo: boolean;
    at: string | null;
}

export interface QueueWatch {
    on: boolean;
    chats: number;
    minutes: number;
}

export interface InboxNow {
    at: string;
    /** Desde cuántos minutos un cliente «lleva mucho»: el tiempo máximo de respuesta del negocio o, sin él, 15. */
    minutes: number;
    waiting: { total: number; late: number; since: string | null; rows: NowRow[] };
    people: NowPerson[];
    max_open: number | null;
    ownerless: Waits;
    teams: NowTeam[];
    online: number;
    ai: { state: 'auto' | 'assist' | 'off' | 'no_ai'; reason: string | null; team_hours: boolean; alone: number };
    transfers: Transfer[];
    watch: QueueWatch;
    can: { status: boolean };
}

/* ---- Lo que pide actuar ---- */

export type NowAction =
    | { kind: 'late'; count: number }
    /** `nobody`: no hay a quién repartírselos. */
    | { kind: 'ownerless'; count: number; nobody: boolean }
    | { kind: 'ai'; reason: string | null }
    /** No está y sus clientes llevan mucho. */
    | { kind: 'away'; person: NowPerson }
    | { kind: 'gone'; person: NowPerson };

export const MAX_ACTIONS = 4;
const MAX_PEOPLE_ACTIONS = 2;

/**
 * Pocas líneas y solo lo que alguien tiene que hacer. Que haya clientes esperando es lo normal: pide actuar que lleven mucho, que nadie los
 * pueda tomar, que la IA no pueda responder o que los tenga alguien que no está. Vacío: todo en orden.
 */
export function nowActions(now: InboxNow): NowAction[] {
    const actions: NowAction[] = [];
    if (now.waiting.late > 0) actions.push({ kind: 'late', count: now.waiting.late });
    if (now.ownerless.waiting > 0 && (now.ownerless.late > 0 || now.online === 0)) actions.push({ kind: 'ownerless', count: now.ownerless.waiting, nobody: now.online === 0 });
    if (now.ai.state === 'no_ai') actions.push({ kind: 'ai', reason: now.ai.reason });
    const passable = (p: NowPerson) => (p.status === null ? p.open > 0 : !p.online && p.late > 0 && now.online > 0);
    const people = now.people.filter(passable).sort((a, b) => b.late - a.late || b.open - a.open);
    actions.push(...people.slice(0, MAX_PEOPLE_ACTIONS).map((p): NowAction => ({ kind: p.status === null ? 'gone' : 'away', person: p })));
    return actions.slice(0, MAX_ACTIONS);
}

/* ---- Cada cifra abre su lista ---- */

export type Figure =
    | { of: 'late'; minutes: number }
    | { of: 'waiting' }
    | { of: 'ownerless' }
    | { of: 'team'; team: Pick<NowTeam, 'id' | 'name'> }
    /** Los chats abiertos de una persona. */
    | { of: 'open'; person: Pick<NowPerson, 'id' | 'name'> }
    /** Los que le esperan. */
    | { of: 'theirs'; person: Pick<NowPerson, 'id' | 'name'> }
    | { of: 'ai' };

/** Los mismos filtros con que el hub cuenta cada una (`InboxNowTest`), sobre los de siempre: tocar «5 clientes» muestra esos cinco. */
export function figureFilters(figure: Figure): Partial<ListFilters> {
    const waiting = { view: 'needs_person', sort: 'waiting' } as const;
    switch (figure.of) {
        case 'late':
            return { ...waiting, waited: figure.minutes };
        case 'waiting':
            return waiting;
        case 'ownerless':
            return { ...waiting, assignee: 'none' };
        case 'team':
            return { ...waiting, assignee: 'none', team: figure.team.id, teamName: figure.team.name };
        case 'open':
            return { assignee: figure.person.id, assigneeName: figure.person.name };
        case 'theirs':
            return { ...waiting, assignee: figure.person.id, assigneeName: figure.person.name };
        case 'ai':
            return { ai_alone: true };
    }
}

/* ---- Las personas ---- */

/** Disponible, ausente (se le pide volver), con motivo, con la app cerrada, no disponible y quien ya no atiende. */
function rank(p: PersonStatus): number {
    if (p.online) return 0;
    if (p.status === 'absent') return 1;
    if (proposedMinutes(p.status) !== null) return 2;
    return p.status === 'available' ? 3 : p.status === null ? 5 : 4;
}

/** Por estado y por nombre, no por cuántos chats tienen: se actualiza sola y las filas no pueden saltar bajo el dedo. */
export function peopleInOrder<P extends PersonStatus & { name: string }>(people: readonly P[], locale: string): P[] {
    return [...people].sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name, locale));
}

/** Hasta aquí salen todas las personas; con más, las que no están y no tienen chats quedan detrás de «Ver N más». */
const ALL_PEOPLE = 8;

export function peopleShown(people: readonly NowPerson[]): { shown: NowPerson[]; more: number } {
    if (people.length <= ALL_PEOPLE) return { shown: [...people], more: 0 };
    const shown = people.filter((p) => p.online || p.open > 0 || p.waiting > 0 || p.status === 'absent' || proposedMinutes(p.status) !== null);
    return { shown, more: people.length - shown.length };
}

export function isFull(open: number, max: number | null): boolean {
    return max !== null && open >= max;
}

export type Scope = 'waiting' | 'all';

/** Los que se proponen al pasar los chats de alguien: a quien vuelve en un rato le bastan los que esperan ahora. */
export function defaultScope(p: Pick<NowPerson, 'status' | 'waiting'>): Scope {
    return p.waiting > 0 && p.status !== null && p.status !== 'off' ? 'waiting' : 'all';
}

/* ---- Cómo se dice ---- */

/** Cuánto lleva: «18 min». Menos de un minuto, o si no se sabe, nada. */
export function waitedFor(since: string | null, now: Date): string {
    const minutes = since === null ? 0 : Math.floor((now.getTime() - Date.parse(since)) / 60_000);
    return minutes < 1 ? '' : formatDuration(minutes * 60);
}

/** «hace 18 min», «ahora mismo» o, si no se sabe, nada. */
export function waitedText(since: string | null, now: Date, t: TFunction): string {
    if (since === null) return '';
    const time = waitedFor(since, now);
    return time === '' ? t('inboxNow.time.now') : t('inboxNow.time.ago', { time });
}

/** «15 minutos», «1 hora»: desde cuándo es mucho. */
export function waitLimit(minutes: number, t: TFunction): string {
    return minutes >= 60 && minutes % 60 === 0 ? t('inboxNow.time.hours', { count: minutes / 60 }) : t('inboxNow.time.minutes', { count: minutes });
}

export const working = (transfer: Transfer): boolean => transfer.status === 'running' || transfer.status === 'undoing';

/** Un traspaso en una frase, y lo que falta o lo que no se movió, con el porqué. */
export function transferText(x: Transfer, t: TFunction): { title: string; detail: string } {
    const from = x.from?.name;
    const to = x.to?.name;
    if (working(x)) {
        const title = x.status === 'undoing' ? t('inboxNow.transfer.undoing')
            : from === undefined ? t('inboxNow.transfer.sharing')
            : to === undefined ? t('inboxNow.transfer.spreading', { from })
            : t('inboxNow.transfer.moving', { from, to });
        return { title, detail: t('inboxNow.transfer.progress', { position: x.position, total: x.status === 'undoing' ? x.moved : x.total }) };
    }
    if (x.status === 'undone') {
        const title = x.undone === 0 ? t('inboxNow.transfer.noneBack')
            : from === undefined ? t('inboxNow.transfer.backToQueue', { count: x.undone })
            : t('inboxNow.transfer.back', { count: x.undone, name: from });
        const kept = x.moved - x.undone;
        return { title, detail: kept > 0 ? t('inboxNow.transfer.kept', { count: kept }) : '' };
    }
    const title = x.moved === 0 ? t('inboxNow.transfer.none')
        : from !== undefined ? (to !== undefined ? t('inboxNow.transfer.moved', { count: x.moved, from, to }) : t('inboxNow.transfer.spread', { count: x.moved, from }))
        : x.team !== null ? t('inboxNow.transfer.sharedTeam', { count: x.moved, team: x.team })
        : t('inboxNow.transfer.shared', { count: x.moved });
    // Lo tomó otra persona o se cerró justo antes de moverlo: se respeta, y se dice.
    const taken = x.position - x.moved - x.unplaced;
    const detail = [
        x.unplaced > 0 ? t('inboxNow.transfer.unplaced', { count: x.unplaced }) : '',
        taken > 0 ? t('inboxNow.transfer.taken', { count: taken }) : '',
        x.status === 'failed' && x.total > x.position ? t('inboxNow.transfer.failed', { count: x.total - x.position }) : '',
    ].filter((line) => line !== '');
    return { title, detail: detail.join(' ') };
}

/* ---- Los avisos en vivo ---- */

/**
 * El hub recuerda los números unos segundos (`InboxNow::REMEMBER_SECONDS`): lo que contesta justo después de un cambio puede ser de antes.
 * Por eso cada aviso pide enseguida y, pasado ese rato, una vez más; con muchos seguidos, una vez cada `waitMs` hasta que paran.
 */
export function createNowRefresher(refetch: () => void, waitMs = 5_000) {
    let timer: ReturnType<typeof setTimeout> | null = null;
    let last = 0;
    const run = () => {
        timer = null;
        refetch();
        if (Date.now() - last < waitMs) timer = setTimeout(run, waitMs);
    };
    return {
        push(): void {
            last = Date.now();
            if (timer === null) run();
        },
        cancel(): void {
            if (timer !== null) clearTimeout(timer);
            timer = null;
        },
    };
}
