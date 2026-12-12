import { create } from 'zustand';
import type { DialTarget } from './calls';

/*
 * «Llamar ahora» (0.36.0): el diálogo del chat deja aquí a quién llamar y `CallsHost` (montado en la bandeja, el único que
 * tiene el micrófono, el audio y la barra de la llamada) lo toma y llama. Así una sola pestaña maneja una sola llamada.
 */
interface DialState {
    target: DialTarget | null;
    /** Esta pestaña ya está en una llamada (lo deja `CallsHost`): «Llamar ahora» espera a que cuelgue. */
    busy: boolean;
    setBusy: (busy: boolean) => void;
    request: (target: DialTarget) => void;
    take: () => DialTarget | null;
}

export const useDialer = create<DialState>((set, get) => ({
    target: null,
    busy: false,
    setBusy: (busy) => set({ busy }),
    request: (target) => set({ target }),
    take: () => {
        const target = get().target;
        if (target !== null) set({ target: null });
        return target;
    },
}));
