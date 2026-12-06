import { useEffect, useRef } from 'react';

/*
 * Órdenes al editor del chat abierto desde afuera (0.19.0): los atajos (R responder, N nota, ⌘J sugerir), ⌘K y los
 * gestos del celular le hablan al editor sin que `ChatPane` tenga que pasar nada por props.
 */

export type ComposerCommand = 'reply' | 'note' | 'suggest';

const listeners = new Map<string, (command: ComposerCommand) => void>();

/** Manda una orden al editor de ese chat. false si no hay editor montado (p. ej. fuera de la ventana de 24 h). */
export function sendToComposer(conversation: string, command: ComposerCommand): boolean {
    const listener = listeners.get(conversation);
    if (!listener) return false;
    listener(command);
    return true;
}

/** El editor escucha sus órdenes mientras está montado. */
export function useComposerCommands(conversation: string, handler: (command: ComposerCommand) => void): void {
    const ref = useRef(handler);
    useEffect(() => {
        ref.current = handler;
    });
    useEffect(() => {
        const listener = (command: ComposerCommand) => ref.current(command);
        listeners.set(conversation, listener);
        return () => {
            if (listeners.get(conversation) === listener) listeners.delete(conversation);
        };
    }, [conversation]);
}
