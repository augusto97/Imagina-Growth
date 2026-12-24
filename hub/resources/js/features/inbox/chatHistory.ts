import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { wsPath } from '@/api/queries';
import { api, isApiError } from '@/lib/api';
import { addHistoryPage, type ChatHistory, type ChatView, joinPages, withHistory } from './lib';
import type { ChatHistoryPage, ChatStretchPage, ConversationDetail } from './types';

/*
 * Los mensajes de un chat largo. Lo último llega con el chat; lo de más atrás, por páginas (E2, 0.26.1) y, desde la 0.88.0, también de un
 * salto: al buscar en el chat o tocar una cita se va directo a ese mensaje (`GET …/stretch`). Si está cerca, llega también lo que falta y
 * queda unido a lo que ya se veía; si está lejos, se ve ese tramo aparte, sin cargar los miles de mensajes que hay en medio, y desde ahí se
 * sigue hacia atrás o hacia adelante hasta volver a lo último.
 */

/** Un tramo lejos de lo último, y desde dónde seguir hacia lo más nuevo. */
interface Stretch extends ChatHistory {
    after: string;
}

/** Cómo quedó un salto: ya estaba en la pantalla, se acaba de traer, no está en el chat o se pidió otro mientras tanto. */
export type Reached = 'here' | 'loaded' | 'gone' | 'other';

export interface ChatPages {
    /** Lo último del chat, con lo anterior que ya se cargó. */
    latest: ChatView;
    /** Lo que se está viendo: lo último, o el tramo viejo al que se saltó. */
    view: ChatView;
    /** Se está viendo un tramo viejo, separado de lo último. */
    apart: boolean;
    canLoadOlder: boolean;
    loading: 'older' | 'newer' | null;
    /** Cuántas veces se cargó algo arriba: al cambiar, lo que se estaba leyendo se deja en su lugar. */
    olderPages: number;
    /** Estas tres fallan con el error del hub. */
    loadOlder: () => Promise<void>;
    loadNewer: () => Promise<void>;
    /** Pone en la pantalla ese mensaje (`msg_…`) o esa nota (`cnn_…`). */
    goTo: (id: string) => Promise<Reached>;
    /** Vuelve de un tramo viejo a lo último. */
    toLatest: () => void;
}

const has = (view: Pick<ChatView, 'messages' | 'notes'>, id: string): boolean => view.messages.some((m) => m.id === id) || view.notes.some((n) => n.id === id);

/** Vive mientras el chat está abierto (se monta de nuevo al cambiar de conversación). */
export function useChatHistory(ws: string, chat: ConversationDetail): ChatPages {
    const [history, setHistory] = useState<ChatHistory | null>(null);
    const [stretch, setStretch] = useState<Stretch | null>(null);
    const [loading, setLoading] = useState<'older' | 'newer' | null>(null);
    const [olderPages, setOlderPages] = useState(0);
    const latest = useMemo(() => withHistory(chat, history), [chat, history]);
    const view = stretch ?? latest;
    // Desde dónde falta lo que está antes de lo último, y antes de lo que se ve.
    const cursor = history ? history.next : (chat.next_before ?? null);
    const olderFrom = stretch ? stretch.next : cursor;

    const now = useRef({ chat, latest, stretch, cursor, olderFrom, loading });
    useEffect(() => {
        now.current = { chat, latest, stretch, cursor, olderFrom, loading };
    });
    // Cambia con cada salto: lo que se había pedido antes ya no se pone.
    const turn = useRef(0);
    const path = `${wsPath(ws)}/inbox/conversations/${chat.id}`;

    const loadOlder = useCallback(async () => {
        // `shown`: el chat como está al pedirla (si llega un mensaje mientras tanto, no queda un hueco).
        const { chat: shown, stretch: apart, olderFrom: before, loading: busy } = now.current;
        if (before === null || busy !== null) return;
        const mine = turn.current;
        setLoading('older');
        try {
            const page = await api.get<ChatHistoryPage>(`${path}/history?before=${encodeURIComponent(before)}`);
            if (mine !== turn.current) return;
            if (apart) setStretch({ ...addHistoryPage(apart, shown, page), after: apart.after });
            else setHistory((prev) => addHistoryPage(prev, shown, page));
            setOlderPages((n) => n + 1);
        } finally {
            if (mine === turn.current) setLoading(null);
        }
    }, [path]);

    const loadNewer = useCallback(async () => {
        const { chat: shown, stretch: apart, cursor: until, loading: busy } = now.current;
        if (apart === null || busy !== null) return;
        const mine = turn.current;
        setLoading('newer');
        try {
            const page = await api.get<ChatStretchPage>(`${path}/stretch?after=${encodeURIComponent(apart.after)}${until !== null ? `&before=${encodeURIComponent(until)}` : ''}`);
            if (mine !== turn.current) return;
            const all = joinPages(apart, page);
            if (page.next_after !== null) {
                setStretch({ ...all, after: page.next_after });
                return;
            }
            // Llegó hasta lo que ya se veía: todo queda en una sola historia.
            setHistory((prev) => addHistoryPage(prev, shown, { messages: all.messages, notes: all.notes, events: all.events, has_more: all.hasMore, next_before: all.next }));
            setStretch(null);
        } finally {
            if (mine === turn.current) setLoading(null);
        }
    }, [path]);

    const goTo = useCallback(
        async (id: string): Promise<Reached> => {
            const mine = ++turn.current;
            // Fuera del efecto o del clic que lo pide: lo que sigue se pinta de una vez (`flushSync`), para poder llegar al mensaje.
            await Promise.resolve();
            setLoading(null);
            const { chat: shown, latest: recent, stretch: apart, cursor: before } = now.current;
            if (apart !== null && has(apart, id)) return 'here';
            if (has(recent, id)) {
                if (apart === null) return 'here';
                flushSync(() => setStretch(null));
                return 'loaded';
            }
            if (before === null) return 'gone';
            try {
                const page = await api.get<ChatStretchPage>(`${path}/stretch?item=${encodeURIComponent(id)}&before=${encodeURIComponent(before)}`);
                if (mine !== turn.current) return 'other';
                flushSync(() => {
                    if (page.next_after !== null) {
                        setStretch({ messages: page.messages, notes: page.notes, events: page.events, hasMore: page.has_more, next: page.next_before, after: page.next_after });
                        return;
                    }
                    setHistory((prev) => addHistoryPage(prev, shown, page));
                    setStretch(null);
                });
                return 'loaded';
            } catch (error) {
                if (mine !== turn.current) return 'other';
                if (isApiError(error) && error.status === 404) return 'gone';
                throw error;
            }
        },
        [path],
    );

    const toLatest = useCallback(() => {
        turn.current++;
        setLoading(null);
        setStretch(null);
    }, []);

    return { latest, view, apart: stretch !== null, canLoadOlder: view.hasMore && olderFrom !== null, loading, olderPages, loadOlder, loadNewer, goTo, toLatest };
}
