import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import { type ChatPrefs, DEFAULT_CHAT_PREFS, parseChatPrefs } from './lib';

/*
 * Cómo se ve y se comporta la bandeja en este navegador (0.9.0): fondo del chat, color de las burbujas, tamaño del texto,
 * Enter para enviar, sonido, avisos del sistema y el número en la pestaña. Solo preferencias, nunca datos de clientes.
 */

interface ChatPrefsState extends ChatPrefs {
    set: (patch: Partial<ChatPrefs>) => void;
    reset: () => void;
}

export const useChatPrefs = create<ChatPrefsState>()(
    persist(
        (set) => ({
            ...DEFAULT_CHAT_PREFS,
            set: (patch) => set(patch),
            reset: () => set(DEFAULT_CHAT_PREFS),
        }),
        {
            name: 'igr-inbox-prefs',
            version: 1,
            partialize: (s): ChatPrefs => ({
                wallpaper: s.wallpaper,
                bubble: s.bubble,
                size: s.size,
                enterSends: s.enterSends,
                sound: s.sound,
                desktop: s.desktop,
                titleCount: s.titleCount,
                compact: s.compact,
            }),
            // Lo guardado pasa por la misma limpieza que un valor nuevo (un valor viejo o roto vuelve al de fábrica).
            merge: (persisted, current) => ({ ...current, ...parseChatPrefs(JSON.stringify(persisted ?? {})) }),
        },
    ),
);
