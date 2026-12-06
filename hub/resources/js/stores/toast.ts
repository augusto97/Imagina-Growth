import { create } from 'zustand';

export type ToastTone = 'default' | 'success' | 'error';

export interface ToastAction {
    label: string;
    onClick: () => void;
}

export interface Toast {
    id: number;
    title: string;
    description?: string;
    tone: ToastTone;
    /** Un botón en el aviso, p. ej. «Deshacer» en lugar de un «¿Seguro?» (0.15.0 y 0.19.0): al tocarlo se cierra el aviso. */
    action?: ToastAction;
    /** Cuánto dura (ms). Por defecto 4 s (7 s los errores y los que traen un botón). */
    duration?: number;
}

interface ToastState {
    toasts: Toast[];
    push: (toast: Omit<Toast, 'id'>) => number;
    dismiss: (id: number) => void;
}

let seq = 0;

/** Lo que dura un «Deshacer» (competencia-experiencia.md §3 #29). */
export const UNDO_MS = 5000;

export const useToasts = create<ToastState>()((set, get) => ({
    toasts: [],
    push: (toast) => {
        const id = ++seq;
        set({ toasts: [...get().toasts, { ...toast, id }].slice(-4) });
        window.setTimeout(() => get().dismiss(id), toast.duration ?? (toast.tone === 'error' || toast.action ? 7000 : 4000));
        return id;
    },
    dismiss: (id) => set({ toasts: get().toasts.filter((t) => t.id !== id) }),
}));

export const toast = {
    success: (title: string, description?: string) => useToasts.getState().push({ title, description, tone: 'success' }),
    error: (title: string, description?: string) => useToasts.getState().push({ title, description, tone: 'error' }),
    info: (title: string, description?: string) => useToasts.getState().push({ title, description, tone: 'default' }),
    /** Lo que ya se hizo, con «Deshacer» durante 5 s en lugar de pedir confirmación antes. */
    undo: (title: string, label: string, onUndo: () => void, description?: string) =>
        useToasts.getState().push({ title, description, tone: 'success', duration: UNDO_MS, action: { label, onClick: onUndo } }),
};
