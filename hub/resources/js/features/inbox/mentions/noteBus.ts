import { useEffect, useRef } from 'react';

/*
 * «Llévame a esa nota» (0.88.0): lo piden quien abre el chat porque lo nombraron y «Ver la nota»; lo hace la conversación, que sabe
 * dónde está y trae lo de más arriba si hace falta. Como los demás canales del chat (`chatBus.ts`).
 */

/** `jump`: al abrir el chat, sin el recorrido animado. */
type ShowNote = (note: string, jump: boolean) => void;

const listeners = new Map<string, ShowNote>();

/** Lleva a esa nota del chat. false si la conversación no está a la vista. */
export function showNote(conversation: string, note: string, jump = false): boolean {
    const listener = listeners.get(conversation);
    listener?.(note, jump);
    return listener !== undefined;
}

/** La conversación atiende esos pedidos mientras está montada. */
export function useShowNote(conversation: string, handler: ShowNote): void {
    const ref = useRef(handler);
    useEffect(() => {
        ref.current = handler;
    });
    useEffect(() => {
        const listener: ShowNote = (note, jump) => ref.current(note, jump);
        listeners.set(conversation, listener);
        return () => {
            if (listeners.get(conversation) === listener) listeners.delete(conversation);
        };
    }, [conversation]);
}
