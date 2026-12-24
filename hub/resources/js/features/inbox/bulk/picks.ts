import { isGuest } from '../mentions/guest';
import type { ConversationSummary } from '../types';

/*
 * Los chats elegidos en la lista (0.88.0, docs/diseno/equipo-en-orden.md §2). Van por su ID y no por su lugar: un mensaje nuevo reordena la
 * lista, y un chat puede salir de la vista, sin que cambie lo elegido. El que lleva otra persona, donde solo la nombraron, no se elige: nada
 * de la barra se le puede hacer. Lógica pura, con pruebas en `picks.test.ts`.
 */

/** Hasta cuántos chats a la vez (`BulkChats::MAX` del hub). */
export const MAX_PICKS = 50;

export interface PickedChat {
    /** Como estaba al elegirlo: vale mientras el chat no se vea en la lista. */
    row: ConversationSummary;
    /** A quién se veía asignado: si entre tanto lo toma otra persona, el hub no se lo quita. */
    seen: string | null;
}

export interface Picks {
    chats: ReadonlyMap<string, PickedChat>;
    /** El último que se tocó: con Mayús se elige desde ahí. */
    anchor: string | null;
}

export const NO_PICKS: Picks = { chats: new Map(), anchor: null };

const picked = (row: ConversationSummary): PickedChat => ({ row, seen: row.assignee?.id ?? null });

export function isFull(p: Picks): boolean {
    return p.chats.size >= MAX_PICKS;
}

/** Suma los que falten, en ese orden y hasta el tope. El que ya estaba queda como se vio la primera vez. */
function withRows(p: Picks, rows: readonly ConversationSummary[], anchor: string | null): Picks {
    const chats = new Map(p.chats);
    for (const row of rows) {
        if (chats.size >= MAX_PICKS) break;
        if (!chats.has(row.id) && !isGuest(row)) chats.set(row.id, picked(row));
    }
    return { chats, anchor };
}

/** Elegir o soltar un chat. Con el tope lleno, uno más no entra. */
export function togglePick(p: Picks, row: ConversationSummary): Picks {
    if (!p.chats.has(row.id)) return withRows(p, [row], row.id);
    const chats = new Map(p.chats);
    chats.delete(row.id);
    return { chats, anchor: row.id };
}

/** Con Mayús: desde el último que se tocó hasta este, como se ven en la lista. Nunca suelta los que ya estaban. */
export function pickThrough(p: Picks, rows: readonly ConversationSummary[], id: string): Picks {
    const to = rows.findIndex((r) => r.id === id);
    if (to === -1) return p;
    const from = p.anchor === null ? -1 : rows.findIndex((r) => r.id === p.anchor);
    if (from === -1) return withRows(p, rows.slice(to, to + 1), id);
    const range = rows.slice(Math.min(from, to), Math.max(from, to) + 1);
    // Desde donde se empezó: si no caben todos, faltan los más lejanos.
    return withRows(p, from > to ? range.reverse() : range, id);
}

/** «Elegir todos»: los de la lista, desde arriba. */
export function pickRows(p: Picks, rows: readonly ConversationSummary[]): Picks {
    return withRows(p, rows, p.anchor);
}

/** Queda alguno por elegir entre los de la lista. */
export function canPickMore(p: Picks, rows: readonly ConversationSummary[]): boolean {
    return rows.some((r) => !p.chats.has(r.id) && !isGuest(r));
}

/** Cada chat elegido como está ahora en la lista o, si ya no se ve, como estaba al elegirlo. */
export function chosenRows(p: Picks, rows: readonly ConversationSummary[]): ConversationSummary[] {
    const now = new Map(rows.map((r) => [r.id, r]));
    return [...p.chats].map(([id, chat]) => now.get(id) ?? chat.row);
}

/** Cuántos de los elegidos no se ven en la lista: cambió el filtro, o el chat salió de la vista. */
export function hiddenPicks(p: Picks, rows: readonly ConversationSummary[]): number {
    const now = new Set(rows.map((r) => r.id));
    return [...p.chats.keys()].filter((id) => !now.has(id)).length;
}

/** Lo que va al hub: los chats y a quién se veía asignado cada uno. */
export function picksBody(p: Picks): { conversations: string[]; seen: Record<string, string | null> } {
    return { conversations: [...p.chats.keys()], seen: Object.fromEntries([...p.chats].map(([id, chat]) => [id, chat.seen])) };
}
