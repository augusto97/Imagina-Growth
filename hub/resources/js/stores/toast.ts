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
    /** Cuánto dura (ms). Casi nunca hace falta: lo calcula `toastLife`. */
    duration?: number;
}

interface ToastState {
    toasts: Toast[];
    push: (toast: Omit<Toast, 'id'>) => number;
    dismiss: (id: number) => void;
}

let seq = 0;

/** Lo que dura un «Deshacer» y cualquier aviso con un botón: leerlo, decidir y llegar a él (0.84.0; antes, 5 s). */
export const UNDO_MS = 10_000;

/** Lo más que un aviso se queda por su texto. */
const LONGEST_MS = 15_000;

/**
 * Cuánto se queda un aviso: 4 s, 7 s si es un error y 10 s si trae un botón; si tiene mucho texto, lo que se tarda en leerlo. El
 * reloj lo lleva `Toaster`, que lo detiene mientras alguien lo mira.
 */
export function toastLife(toast: Omit<Toast, 'id'>): number {
    const least = toast.duration ?? (toast.action ? UNDO_MS : toast.tone === 'error' ? 7000 : 4000);
    const reading = 1000 + 60 * (toast.title.length + (toast.description?.length ?? 0));
    return Math.max(least, Math.min(reading, LONGEST_MS));
}

export const useToasts = create<ToastState>()((set, get) => ({
    toasts: [],
    push: (toast) => {
        const id = ++seq;
        set({ toasts: [...get().toasts, { ...toast, id }].slice(-4) });
        return id;
    },
    dismiss: (id) => set({ toasts: get().toasts.filter((t) => t.id !== id) }),
}));

export const toast = {
    success: (title: string, description?: string) => useToasts.getState().push({ title, description, tone: 'success' }),
    error: (title: string, description?: string) => useToasts.getState().push({ title, description, tone: 'error' }),
    info: (title: string, description?: string) => useToasts.getState().push({ title, description, tone: 'default' }),
    /** Lo que ya se hizo, con «Deshacer» durante 10 s en lugar de pedir confirmación antes. */
    undo: (title: string, label: string, onUndo: () => void, description?: string) =>
        useToasts.getState().push({ title, description, tone: 'success', duration: UNDO_MS, action: { label, onClick: onUndo } }),
};
