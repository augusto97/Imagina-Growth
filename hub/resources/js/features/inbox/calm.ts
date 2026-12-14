import type { ListFilters } from './api';
import type { ConversationList } from './types';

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
        Boolean(f.ai_agent) ||
        Boolean(f.team)
    );
}

/** Cuántos filtros de la hoja (o del panel plegado) están puestos, con el orden si no es el de siempre: el número del botón «Filtros». */
export function activeFilterCount(f: ListFilters): number {
    return (
        (f.status !== 'open' ? 1 : 0) +
        (f.intent !== '' ? 1 : 0) +
        (f.channel !== '' ? 1 : 0) +
        (f.label !== '' ? 1 : 0) +
        (f.quality === 'low' ? 1 : 0) +
        (f.ai_agent ? 1 : 0) +
        (f.team ? 1 : 0) +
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
