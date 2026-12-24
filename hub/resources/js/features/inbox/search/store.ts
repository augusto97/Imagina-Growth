import { create } from 'zustand';

/*
 * «Buscar en este chat» (0.88.0, docs/diseno/equipo-en-orden.md §8.3): en qué chat está abierta la barra, qué se encontró y en cuál se va.
 * Vive en memoria, y solo mientras la barra está abierta: lo que se busca no queda guardado en el navegador.
 */

export interface FoundInChat {
    /** Las palabras, como se comparan (`searchWords`). */
    words: readonly string[];
    /** Los mensajes y las notas que las tienen, de lo más nuevo a lo más viejo. */
    hits: readonly string[];
    /** En cuál se va. */
    index: number;
}

interface SearchState {
    /** El chat con la barra abierta. */
    chat: string | null;
    found: FoundInChat | null;
    /** Cambia cada vez que se pide buscar: con la barra ya abierta, el cursor vuelve a ella. */
    asked: number;
}

export const useSearchStore = create<SearchState>()(() => ({ chat: null, found: null, asked: 0 }));

/** Abre la barra en ese chat. */
export function openSearch(conversationId: string): void {
    useSearchStore.setState((s) => ({ chat: conversationId, found: s.chat === conversationId ? s.found : null, asked: s.asked + 1 }));
}

export function closeSearch(): void {
    useSearchStore.setState({ chat: null, found: null });
}

export function setFound(found: FoundInChat | null): void {
    useSearchStore.setState({ found });
}

/** Lo que se encontró en ese chat, si la barra está abierta ahí. */
export const useFoundIn = (conversationId: string): FoundInChat | null => useSearchStore((s) => (s.chat === conversationId ? s.found : null));

export const useSearching = (conversationId: string): boolean => useSearchStore((s) => s.chat === conversationId);
