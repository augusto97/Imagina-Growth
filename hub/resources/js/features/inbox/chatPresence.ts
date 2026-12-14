import { useEffect } from 'react';
import { create } from 'zustand';
import { useShallow } from 'zustand/react/shallow';
import { joinPresence, type PresenceHandle } from '@/lib/realtime';
import {
    EMPTY_PRESENCE,
    HEARTBEAT_MS,
    PRESENCE_EVENT,
    type PresenceAction,
    type PresenceMember,
    type PresenceState,
    parseSignal,
    presenceReducer,
    shouldSendTyping,
    typingIn,
    viewersOf,
} from './presence';

/*
 * La presencia de la bandeja en vivo (0.19.0): una sola entrada al canal por pestaña, desde `InboxPage`. Cualquier parte
 * del chat lee quién más lo ve o escribe y el editor avisa que uno escribe (con freno, `shouldSendTyping`).
 */

interface ChatPresenceStore {
    state: PresenceState;
    /** El chat que uno tiene abierto (para repetirlo a quien entra). */
    mine: string | null;
    handle: PresenceHandle | null;
    lastTyping: number | null;
    dispatch: (action: PresenceAction) => void;
}

export const useChatPresenceStore = create<ChatPresenceStore>()((set, get) => ({
    state: EMPTY_PRESENCE,
    mine: null,
    handle: null,
    lastTyping: null,
    dispatch: (action) => {
        const next = presenceReducer(get().state, action);
        if (next !== get().state) set({ state: next });
    },
}));

function announce(typing = false): void {
    const { handle, mine } = useChatPresenceStore.getState();
    handle?.whisper(PRESENCE_EVENT, { conversation: mine, typing: typing && mine !== null });
}

/** «Estoy escribiendo en este chat» (el editor lo llama con cada cambio; sale como mucho cada 1,5 s). */
export function signalTyping(conversation: string): void {
    const store = useChatPresenceStore.getState();
    const now = Date.now();
    if (store.mine !== conversation || !store.handle || !shouldSendTyping(store.lastTyping, now)) return;
    useChatPresenceStore.setState({ lastTyping: now });
    announce(true);
}

/** Entra al canal de presencia de la bandeja y avisa qué chat está abierto (null: ninguno). */
export function useChatPresenceChannel(workspaceId: string, conversation: string | null, enabled = true): void {
    useEffect(() => {
        if (!enabled) return undefined;
        const { dispatch } = useChatPresenceStore.getState();
        const handle = joinPresence<PresenceMember>(`workspace.${workspaceId}.inbox.presence`, [PRESENCE_EVENT], {
            here: (members) => {
                dispatch({ type: 'here', members });
                announce();
            },
            joining: (member) => {
                dispatch({ type: 'joining', member });
                // Quien entra no oyó lo de antes: se le repite dónde está uno.
                announce();
            },
            leaving: (member) => dispatch({ type: 'leaving', member }),
            whisper: (_event, payload, sender) => {
                const signal = parseSignal(payload, sender, Date.now());
                if (signal) dispatch({ type: 'signal', signal });
            },
        });
        useChatPresenceStore.setState({ handle });
        const heartbeat = window.setInterval(() => announce(), HEARTBEAT_MS);
        const prune = window.setInterval(() => dispatch({ type: 'prune', now: Date.now() }), 1_000);
        return () => {
            window.clearInterval(heartbeat);
            window.clearInterval(prune);
            handle?.leave();
            useChatPresenceStore.setState({ handle: null, state: EMPTY_PRESENCE, lastTyping: null });
        };
    }, [workspaceId, enabled]);

    useEffect(() => {
        useChatPresenceStore.setState({ mine: conversation, lastTyping: null });
        announce();
    }, [conversation]);
}

/*
 * Lo que lee la pantalla: el estado ya podado cada segundo por `useChatPresenceChannel` (así «escribiendo…» se apaga
 * a los 5 s sin otro aviso).
 */

/** Quiénes más tienen este chat abierto. */
export function useChatViewers(conversation: string, me: string | null | undefined): PresenceMember[] {
    const state = useChatPresenceStore((s) => s.state);
    return viewersOf(state, conversation, me);
}

/** Quiénes más están escribiendo en este chat. */
export function useChatTypers(conversation: string, me: string | null | undefined): PresenceMember[] {
    const state = useChatPresenceStore((s) => s.state);
    return typingIn(state, conversation, me);
}

/**
 * Quién más ve un chat de la lista (sin uno mismo). Cada fila lee solo su chat y compara la lista por sus miembros
 * (`useShallow`; los miembros son los mismos objetos del estado), así un aviso de otro chat o la poda de cada segundo no
 * vuelve a pintar todas las filas (0.42.0; antes, cada fila leía el estado entero).
 */
export function useRowViewers(conversation: string, me: string | null | undefined): PresenceMember[] {
    return useChatPresenceStore(useShallow((s) => viewersOf(s.state, conversation, me)));
}
