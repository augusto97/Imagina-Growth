import type { ListFilters } from './api';
import { dropClosedFigure, endedOnly, showsClosed, statusForClosed } from './outcomes/closedFilter';
import type { ConversationList, ConversationSummary, FilterAvailability, InboxView } from './types';

/*
 * Menos ruido en la bandeja (C8, 0.27.0): qué muestra el panel del chat sin conversación elegida y si la lista tiene
 * algo que la recorta. Lógica pura, con pruebas en `calm.test.tsx`.
 */

/** ¿Los filtros recortan la lista (además del estado)? Una vista, búsqueda, etiqueta, intención, canal, nota, tema… */
export function narrowed(f: ListFilters): boolean {
    return (
        f.view !== 'all' ||
        f.q.trim() !== '' ||
        f.label !== '' ||
        f.intent !== '' ||
        f.channel !== '' ||
        f.quality === 'low' ||
        Boolean(f.topic) ||
        f.ai_review === true ||
        f.ai_question === true ||
        Boolean(f.ai_agent) ||
        Boolean(f.team) ||
        f.unread === true ||
        // Los de una cifra de «Ahora» (0.88.0).
        Boolean(f.assignee) ||
        Boolean(f.waited) ||
        f.ai_alone === true ||
        // Los que escriben por lo mismo (0.93.0).
        Boolean(f.incident) ||
        endedOnly(f)
    );
}

/**
 * Lo que elige la persona en los filtros. Una cifra de «Ahora» (0.88.0) es casi una vista: al elegir otra, o un estado en el que ya no se
 * cumple, se quita, para que nadie busque un chat en una lista recortada sin notarlo. «Mías» y «Sin asignar» ya dicen de quién son.
 */
export function chosen(f: ListFilters, patch: Partial<ListFilters>): ListFilters {
    const next = { ...f, ...patch };
    if (patch.view !== undefined || patch.status !== undefined) {
        delete next.waited;
        delete next.ai_alone;
        dropClosedFigure(next);
    }
    // «Ver los chats» de un problema (0.93.0) también es casi una vista: con otra se quita; con otro estado, no.
    if (patch.view !== undefined) delete next.incident;
    if (patch.view === 'mine' || patch.view === 'unassigned') {
        delete next.assignee;
        delete next.assigneeName;
    }
    if ('team' in patch) delete next.teamName;
    if ('outcome' in patch && !('outcomeName' in patch)) delete next.outcomeName;
    return statusForClosed(f, next);
}

/** Sin lo que puso una cifra de «Ahora»: «Ver todos los que esperan» son todos, no los de la persona o la cola que se estaba mirando. */
export function withoutFigure(f: ListFilters): ListFilters {
    const next = { ...f };
    if (next.teamName !== undefined) delete next.team;
    delete next.teamName;
    delete next.assignee;
    delete next.assigneeName;
    delete next.waited;
    delete next.ai_alone;
    delete next.incident;
    // Uno que espera no ha terminado (0.88.0).
    dropClosedFigure(next);
    delete next.outcome;
    delete next.outcomeName;
    return statusForClosed(f, next);
}

/** ¿Hay algo que quitar además de lo escrito en el buscador? */
export function narrowedBesidesSearch(f: ListFilters): boolean {
    return narrowed({ ...f, q: '' }) || (f.status !== 'open' && f.status !== 'all');
}

/**
 * Lo escrito en el buscador (0.78.0). Buscar a una persona mira todos sus chats, también los cerrados: de «Abiertas» (como
 * nace la lista) pasa a «Todas» y vuelve al borrar lo escrito. Un estado que eligió la persona se respeta.
 */
export function withSearch(f: ListFilters, q: string): ListFilters {
    if (f.q === q) return f;
    const { widened, ...rest } = f;
    if (q.trim() !== '' && f.q.trim() === '' && f.status === 'open') return { ...rest, q, status: 'all', widened: true };
    if (q.trim() === '' && widened && !showsClosed(f)) return { ...rest, q, status: 'open' };
    return { ...f, q };
}

/** Las intenciones del filtro, en su orden. */
export const INTENT_OPTIONS = ['purchase', 'support', 'complaint', 'personal', 'other'] as const;

/**
 * Las opciones de un filtro (0.59.2): solo las que existen en el negocio y, si la elegida ya no existe (un canal que se
 * desconectó), también ella, para poder quitarla. Sin `available` (un hub anterior), todas.
 */
export function filterChoices<T extends string>(all: readonly T[], available: readonly string[] | undefined, selected: string): T[] {
    if (available === undefined) return [...all];
    return all.filter((x) => available.includes(x) || x === selected);
}

/** ¿Se muestra el filtro de canal? Con dos o más canales (con uno solo no recorta nada), o si hay uno elegido. */
export function showChannelFilter(choices: readonly string[], selected: string): boolean {
    return choices.length > 1 || selected !== '';
}

/**
 * Las vistas que se ofrecen (0.59.2): «Con IA» sin chats de la IA y «No son clientes» sin chats personales no aparecen, salvo la puesta.
 * «Te nombraron» (0.88.0), solo si lo nombraron en algún chat: quien trabaja solo no la ve nunca.
 */
export function offeredViews(views: readonly InboxView[], available: FilterAvailability | undefined, current: InboxView): InboxView[] {
    const offered = (v: InboxView): boolean => {
        if (v === 'mentioned') return available?.mentioned === true;
        if (available === undefined) return true;
        return v === 'ai' ? available.ai : v === 'personal' ? available.personal : true;
    };
    return views.filter((v) => v === current || offered(v));
}

/** El chat abierto mientras se ven solo los no leídos, y en qué lugar de la lista estaba (0.59.1). */
export interface KeptRow {
    row: ConversationSummary;
    index: number;
}

/**
 * «No leídos» (0.59.1), como en WhatsApp: el chat que se abre desde esa lista se lee y el hub lo deja de mandar, pero sigue
 * en su lugar mientras esté abierto; al abrir otro o quitar el filtro, sale. Devuelve el mismo objeto si nada cambió (se
 * guarda en un estado y se compara al pintar).
 */
export function keepOpened(prev: KeptRow | null, rows: ConversationSummary[] | undefined, selected: string | undefined, unread: boolean | undefined): KeptRow | null {
    if (unread !== true || selected === undefined) return null;
    const index = rows ? rows.findIndex((r) => r.id === selected) : -1;
    if (rows && index >= 0) {
        const row = rows[index];
        if (row === undefined) return null;
        return prev?.row === row && prev.index === index ? prev : { row, index };
    }
    return prev?.row.id === selected ? prev : null;
}

/** La lista con el chat abierto en su lugar si el hub ya no lo manda (se leyó al abrirlo: va sin el número de no leídos). */
export function withKept(rows: ConversationSummary[], kept: KeptRow | null): ConversationSummary[] {
    if (kept === null || rows.some((r) => r.id === kept.row.id)) return rows;
    const at = Math.min(kept.index, rows.length);
    return [...rows.slice(0, at), { ...kept.row, unread_count: 0 }, ...rows.slice(at)];
}

/** Cuántos filtros de la hoja (o del panel plegado) están puestos, con el orden si no es el de siempre: el número del botón «Filtros». */
export function activeFilterCount(f: ListFilters): number {
    return (
        (f.status !== 'open' && !f.widened ? 1 : 0) +
        (f.intent !== '' ? 1 : 0) +
        (f.channel !== '' ? 1 : 0) +
        (f.label !== '' ? 1 : 0) +
        (f.quality === 'low' ? 1 : 0) +
        (f.ai_agent ? 1 : 0) +
        (f.team ? 1 : 0) +
        (f.outcome ? 1 : 0) +
        (f.sort === 'waiting' ? 1 : 0)
    );
}

export type CenterState =
    | { kind: 'opening' }
    | { kind: 'loading' }
    /** Nunca ha llegado un mensaje: cómo llegan. */
    | { kind: 'empty' }
    /** «N esperan · Atender el siguiente» (la regla de `Inbox\Support\WaitingChats`, el número de la vista). */
    | { kind: 'waiting'; count: number; next: string | null }
    /** Nadie espera: elegir un chat o ver los sin asignar. */
    | { kind: 'clear'; unassigned: number };

/**
 * El panel del chat sin conversación elegida (escritorio y tableta). Los que esperan a una persona salen del número de
 * la vista «Necesitan a una persona» (`counts.needs_person`) y el siguiente, del hub (`next_waiting`, el que lleva más
 * esperando); sin chats en ninguna parte, cómo llegan los mensajes.
 */
export function centerState(list: ConversationList | undefined, filters: ListFilters, opening: boolean): CenterState {
    if (opening) return { kind: 'opening' };
    if (!list) return { kind: 'loading' };
    const waiting = list.counts.needs_person ?? 0;
    if (waiting > 0) return { kind: 'waiting', count: waiting, next: list.next_waiting ?? null };
    if (list.data.length === 0 && filters.status === 'all' && !narrowed(filters)) return { kind: 'empty' };
    return { kind: 'clear', unassigned: list.counts.unassigned };
}
