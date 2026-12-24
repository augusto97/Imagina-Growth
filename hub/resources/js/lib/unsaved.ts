import type { Mutation, QueryClient } from '@tanstack/react-query';

/*
 * Lo que una pantalla tiene escrito y sin guardar (0.84.0). Cada formulario se anota con `useUnsaved` y, al ir a otra pantalla,
 * una sola pregunta (`UnsavedHost`): React Router atiende un solo `useBlocker` a la vez, el último que se montó.
 */
export interface Unsaved {
    /** Lo mismo que hace el botón «Guardar» de la pantalla. Sin él, la pregunta no ofrece «Guardar y salir». */
    save?: () => unknown;
    /** Partes de la dirección (`tab`) que, al cambiar, también quitan el formulario. */
    within?: readonly string[];
}

interface Place {
    pathname: string;
    search: string;
}

/** Una pregunta que no viene de la dirección (`leaveFor`): adónde seguir. */
export interface Asked {
    lost: Unsaved[];
    go: () => void;
}

const held = new Set<Unsaved>();
let asked: Asked | null = null;
const listeners = new Set<() => void>();

const onClosing = (e: BeforeUnloadEvent) => e.preventDefault();

function changed() {
    // Mientras la página tiene este oyente, el navegador no la guarda para volver rápido: solo cuando hace falta.
    if (held.size > 0) window.addEventListener('beforeunload', onClosing);
    else window.removeEventListener('beforeunload', onClosing);
    listeners.forEach((tell) => tell());
}

/** Anota lo que hay sin guardar; lo que devuelve lo quita. */
export function holdUnsaved(entry: Unsaved): () => void {
    held.add(entry);
    changed();
    return () => letGo(entry);
}

/** Suelta lo de un solo formulario: lo que haya escrito en la pantalla de atrás (una hoja se abre encima) se sigue cuidando. */
export function letGo(entry: Unsaved): void {
    if (held.delete(entry)) changed();
}

/** Ya no hay nada que perder (se guardó o se borró): se llama justo antes de que la pantalla navegue por su cuenta. */
export function dropUnsaved(): void {
    held.clear();
    changed();
}

/**
 * Cambiar de cosa sin cambiar de dirección (el horario de otra persona): si hay algo sin guardar pregunta antes; si no, sigue.
 * Una dirección nueva no lo necesita: `UnsavedHost` la detiene solo.
 */
export function leaveFor(go: () => void): void {
    if (held.size === 0) return go();
    asked = { lost: [...held], go };
    changed();
}

export const askedToLeave = () => asked;

export function forgetAsked(): void {
    if (asked === null) return;
    asked = null;
    changed();
}

export function watchUnsaved(tell: () => void): () => void {
    listeners.add(tell);
    return () => void listeners.delete(tell);
}

export const hasUnsaved = () => held.size > 0;

/** Lo que se perdería al pasar de una dirección a otra. */
export function lostBy(from: Place, to: Place): Unsaved[] {
    const params = [new URLSearchParams(from.search), new URLSearchParams(to.search)] as const;
    return [...held].filter((entry) => from.pathname !== to.pathname || (entry.within ?? []).some((key) => params[0].get(key) !== params[1].get(key)));
}

const pause = () => new Promise((resolve) => setTimeout(resolve, 0));

/**
 * Guarda con el botón de la pantalla y dice si quedó. Las pantallas guardan con `mutate()`, que no devuelve nada: se espera a
 * las mutaciones que abra. Si una falla, o no abre ninguna (falta corregir un campo), no quedó.
 */
export async function saveUnsaved(entry: Unsaved, client: QueryClient): Promise<boolean> {
    const mine = new Set<Mutation<unknown, unknown>>();
    const off = client.getMutationCache().subscribe((event) => {
        if (event.type === 'added') mine.add(event.mutation as Mutation<unknown, unknown>);
    });
    try {
        if ((await entry.save?.()) === false) return false;
        // Una mutación puede abrir otra al terminar.
        do await pause();
        while ([...mine].some((m) => m.state.status === 'pending' && !m.state.isPaused));
        return mine.size > 0 ? [...mine].every((m) => m.state.status === 'success') : !held.has(entry);
    } catch {
        return false;
    } finally {
        off();
    }
}
