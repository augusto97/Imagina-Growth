import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import type { InboxAccount } from './types';

/*
 * Cómo se reparte la bandeja en el escritorio (0.59.0): el perfil del contacto como columna que se abre y se cierra, y
 * los avisos de las cuentas que se pueden descartar. Lógica pura con sus pruebas en `inboxLayout.test.ts`.
 */

interface InboxLayoutState {
    /** El perfil a la derecha: null mientras la persona no lo abra ni lo cierre (abierto desde 1440 px). */
    panel: boolean | null;
    setPanel: (panel: boolean) => void;
}

/** Lo que eligió la persona para el perfil, en este navegador. Solo preferencias, nunca datos de clientes. */
export const useInboxLayout = create<InboxLayoutState>()(
    persist(
        (set) => ({
            panel: null,
            setPanel: (panel) => set({ panel }),
        }),
        { name: 'igr-inbox-layout', partialize: (s) => ({ panel: s.panel }) },
    ),
);

/**
 * ¿Se ve el perfil del contacto como tercera columna? Solo desde `xl` (1280 px; por debajo se abre en una hoja) y con un
 * chat elegido (sin chat no queda una columna vacía). Abierto o cerrado según lo eligió la persona; si nunca lo cambió,
 * abierto desde 1440 px (`roomy`), donde el chat sigue con espacio de sobra.
 */
export function panelColumnShown({ wide, roomy, pref, hasChat }: { wide: boolean; roomy: boolean; pref: boolean | null; hasChat: boolean }): boolean {
    return wide && hasChat && (pref ?? roomy);
}

/**
 * La firma de los avisos de las cuentas (WhatsApp desconectado, con error…): descartar el aviso lo esconde mientras la
 * firma sea la misma en esta sesión del navegador; si otra cuenta falla o cambia su estado, vuelve a salir.
 */
export function accountsNoticeKey(workspaceId: string, accounts: readonly InboxAccount[]): string {
    return `igr:inbox:notice:${workspaceId}:${accounts
        .map((a) => `${a.id}=${a.status}`)
        .sort()
        .join(',')}`;
}

export function noticeDismissed(key: string): boolean {
    try {
        return sessionStorage.getItem(key) === '1';
    } catch {
        return false;
    }
}

export function dismissNotice(key: string): void {
    try {
        sessionStorage.setItem(key, '1');
    } catch {
        // Sin almacenamiento (navegación privada estricta): el aviso solo se esconde hasta recargar.
    }
}
