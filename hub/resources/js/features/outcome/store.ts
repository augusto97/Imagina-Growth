import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { OutcomeAsk } from './types';

/*
 * «¿Cómo te fue?» (0.92.0, docs/diseno/venta-en-el-chat.md §5): la pregunta que está abierta y si la persona quiere que se le pregunte en este navegador.
 * Va en el arranque de la app: sin textos ni pantalla, que se bajan la primera vez que hace falta (`OutcomeHost`).
 */

/** De qué lado sale en el computador: «start» en «Hoy», para no quedar encima de «Hecho» de la siguiente. */
export type OutcomeSide = 'start' | 'end';

/** A quien la deja pasar estas veces seguidas se le ofrece no preguntarle más. */
export const SKIPS = 3;

interface OutcomeState {
    open: { ws: string; ask: OutcomeAsk; side: OutcomeSide } | null;
    /** Está escribiendo algo: la siguiente tarea no se lo borra. */
    busy: boolean;
    /** Ya contestó algo de la que está abierta. */
    told: boolean;
    /** Cuántas dejó pasar seguidas. */
    skipped: number;
    /** Lo que dice el lector de pantalla cuando sale. */
    said: string;
    show: (ws: string, ask: OutcomeAsk, side?: OutcomeSide) => boolean;
    setBusy: (busy: boolean) => void;
    answered: () => void;
    say: (said: string) => void;
    close: () => void;
}

export const useOutcome = create<OutcomeState>()((set, get) => ({
    open: null,
    busy: false,
    told: false,
    skipped: 0,
    said: '',
    show: (ws, ask, side = 'end') => {
        const { open, busy, told, skipped } = get();
        if (open !== null && busy) return false;
        set({ open: { ws, ask, side }, busy: false, told: false, skipped: open !== null && !told ? skipped + 1 : skipped });
        return true;
    },
    setBusy: (busy) => set({ busy }),
    answered: () => set({ told: true, skipped: 0 }),
    say: (said) => set({ said }),
    close: () => set(({ open, told, skipped }) => ({ open: null, busy: false, told: false, said: '', skipped: open !== null && !told ? skipped + 1 : skipped })),
}));

interface OutcomePrefs {
    off: boolean;
    setOff: (off: boolean) => void;
}

/** «No preguntarme más», en este navegador. */
export const useOutcomePrefs = create<OutcomePrefs>()(persist((set) => ({ off: false, setOff: (off) => set({ off }) }), { name: 'igr-outcome', partialize: ({ off }) => ({ off }) }));

/** La pregunta de una tarea o de una llamada («task=ltk_…», «call=call_…»), o null si no hay que hacerla. Nunca falla: sin red no se pregunta. */
export async function howItWent(ws: string, ref: string): Promise<OutcomeAsk | null> {
    if (useOutcomePrefs.getState().off) return null;
    try {
        return (await api.get<{ ask: OutcomeAsk | null }>(`${wsPath(ws)}/leads/outcome?${ref}`)).ask;
    } catch {
        return null;
    }
}

let last = 0;

/** Pregunta en la ventana de la esquina. Si se marcan varias seguidas queda la última. Devuelve si salió. */
export async function askHowItWent(ws: string, ref: string, side: OutcomeSide = 'end'): Promise<boolean> {
    const mine = ++last;
    const ask = await howItWent(ws, ref);
    return ask !== null && mine === last && useOutcome.getState().show(ws, ask, side);
}
