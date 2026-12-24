import { useCallback, useEffect, useRef, useState } from 'react';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { goToMessage } from '../chatBus';
import type { ChatSearchPage } from '../types';
import { searchWords } from './fold';
import { type FoundInChat, setFound, useSearchStore } from './store';

/*
 * Buscar en un chat (0.88.0): el chat va cifrado y puede tener miles de mensajes, así que lo lee el hub (`ChatSearch`) y dice cuáles son; aquí
 * se va de uno a otro. No pasa por la caché de consultas: lo que se busca no se guarda.
 */

/** Lo más que se escribe (`SearchTerm::MAX`). */
export const SEARCH_MAX = 80;

export interface SearchStatus {
    /** `term`, buscando lo que se escribió; `more`, más atrás. */
    busy: 'term' | 'more' | null;
    /** Lo que se buscó de último; null si todavía nada. */
    q: string | null;
    error: unknown;
    /** Si quedó algo más viejo sin leer: hasta cuándo se buscó y desde dónde seguir. */
    until: string | null;
    next: string | null;
}

const IDLE: SearchStatus = { busy: null, q: null, error: null, until: null, next: null };

/** El resultado al que se llegó, para decirlo a un lector de pantalla. */
export interface Said {
    n: number;
    total: number;
    text: string;
}

export function useChatSearch(ws: string, conversationId: string) {
    const [status, setStatus] = useState<SearchStatus>(IDLE);
    const [said, setSaid] = useState<Said | null>(null);
    /** Las palabras que se buscaron de último: un espacio de más no busca otra vez. */
    const last = useRef('');
    const flight = useRef<AbortController | null>(null);
    useEffect(() => () => flight.current?.abort(), []);

    /** Va a ese resultado. */
    const go = useCallback(
        async (found: FoundInChat) => {
            setFound(found);
            const id = found.hits[found.index];
            if (id === undefined || !(await goToMessage(conversationId, id))) return;
            // Mientras se traía, ya se iba en otro.
            if (useSearchStore.getState().found !== found) return;
            const bubble = document.getElementById(`msg-${id}`);
            // `innerText` separa los renglones (quién, qué dijo, a qué hora); en las pruebas no existe.
            const text: string | null | undefined = bubble?.innerText ?? bubble?.textContent;
            setSaid({ n: found.index + 1, total: found.hits.length, text: (text ?? '').replace(/\s+/g, ' ').trim().slice(0, 200) });
        },
        [conversationId],
    );

    const ask = useCallback(
        async (q: string, words: readonly string[], before: string | null) => {
            flight.current?.abort();
            const mine = new AbortController();
            flight.current = mine;
            setStatus((s) => ({ ...s, busy: before === null ? 'term' : 'more', error: null }));
            try {
                const { data } = await api.post<{ data: ChatSearchPage }>(`${wsPath(ws)}/inbox/conversations/${conversationId}/search`, before === null ? { q } : { q, before }, { signal: mine.signal });
                if (mine.signal.aborted) return;
                const had = before === null ? [] : (useSearchStore.getState().found?.hits ?? []);
                const fresh = data.hits.filter((id) => !had.includes(id));
                setStatus({ busy: null, q, error: null, until: data.until, next: data.next });
                if (before === null || fresh.length > 0) void go({ words, hits: [...had, ...fresh], index: had.length });
            } catch (error) {
                if (!mine.signal.aborted) setStatus((s) => ({ ...s, busy: null, q, error }));
            }
        },
        [ws, conversationId, go],
    );

    /** Busca lo que se escribió. false si ya se había buscado. */
    const run = useCallback(
        (typed: string): boolean => {
            const q = typed.trim();
            const words = searchWords(q);
            const key = words.join(' ');
            if (key === last.current) return false;
            last.current = key;
            if (words.length > 0) {
                void ask(q, words, null);
                return true;
            }
            flight.current?.abort();
            setFound(null);
            setSaid(null);
            setStatus(IDLE);
            return true;
        },
        [ask],
    );

    const { q, next, busy } = status;
    const more = () => {
        if (busy === null && q !== null && next !== null) void ask(q, searchWords(q), next);
    };

    return {
        status,
        said,
        run,
        /** Buscar más atrás de donde se paró. */
        more,
        /** Volver a intentar lo que falló. */
        retry: () => {
            if (busy === null && q !== null) void ask(q, searchWords(q), useSearchStore.getState().found?.words.join(' ') === last.current ? next : null);
        },
        /** 1, al que sigue hacia lo más viejo; -1, hacia lo más nuevo. Al final de lo que hay, busca más atrás. */
        step: (delta: 1 | -1) => {
            const found = useSearchStore.getState().found;
            if (busy !== null || found === null) return;
            const index = found.index + delta;
            if (index >= found.hits.length) more();
            else if (index >= 0) void go({ ...found, index });
        },
    };
}
