import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import { type ChatPrefs, DEFAULT_CHAT_PREFS, parseChatPrefs } from './lib';

/*
 * Cómo se ve y se comporta la bandeja en este navegador (0.9.0): fondo del chat, color de las burbujas, tamaño de la letra, interlineado y separación de los mensajes (0.25.1),
 * Enter para enviar, cuánto se puede deshacer un envío (0.88.0), sonido, avisos del sistema y el número en la pestaña. Solo preferencias,
 * nunca datos de clientes.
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
            // 2 (0.25.1): tamaño de letra en px, interlineado y separación en lugar de `size` y `compact`.
            version: 2,
            partialize: (s): ChatPrefs => ({
                wallpaper: s.wallpaper,
                bubble: s.bubble,
                fontSize: s.fontSize,
                lineHeight: s.lineHeight,
                spacing: s.spacing,
                enterSends: s.enterSends,
                undoSeconds: s.undoSeconds,
                sound: s.sound,
                desktop: s.desktop,
                titleCount: s.titleCount,
            }),
            // Lo de la versión anterior se traduce en `parseChatPrefs`, igual que en `merge`.
            migrate: (persisted) => parseChatPrefs(JSON.stringify(persisted ?? {})),
            // Lo guardado pasa por la misma limpieza que un valor nuevo (un valor viejo o roto vuelve al de fábrica).
            merge: (persisted, current) => ({ ...current, ...parseChatPrefs(JSON.stringify(persisted ?? {})) }),
        },
    ),
);
