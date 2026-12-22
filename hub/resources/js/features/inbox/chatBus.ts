import { useEffect, useRef } from 'react';
import type { ChatActionKey } from './types';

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

/*
 * Un texto para el editor del chat (0.22.0): «Editar» en la respuesta que espera aprobación lo pasa al editor; al
 * enviarlo, cuenta como aprobada con cambios (`AiReview.tsx`).
 */
const textListeners = new Map<string, (text: string) => void>();

/** Pone un texto en el editor de ese chat. false si no hay editor montado. */
export function sendTextToComposer(conversation: string, text: string): boolean {
    const listener = textListeners.get(conversation);
    if (!listener) return false;
    listener(text);
    return true;
}

/** El editor recibe los textos que le mandan mientras está montado. */
export function useComposerText(conversation: string, handler: (text: string) => void): void {
    const ref = useRef(handler);
    useEffect(() => {
        ref.current = handler;
    });
    useEffect(() => {
        const listener = (text: string) => ref.current(text);
        textListeners.set(conversation, listener);
        return () => {
            if (textListeners.get(conversation) === listener) textListeners.delete(conversation);
        };
    }, [conversation]);
}

/*
 * «Responder a este mensaje» (0.27.0): la burbuja le pasa al editor el mensaje que se cita; el editor lo muestra arriba
 * del texto y lo manda como `reply_to`.
 */
export interface ComposerQuote {
    id: string;
    direction: 'in' | 'out';
    text: string | null;
    type: string;
}

const quoteListeners = new Map<string, (quote: ComposerQuote) => void>();

/** Cita ese mensaje en el editor de ese chat. false si no hay editor montado (p. ej. con la ventana cerrada). */
export function sendQuoteToComposer(conversation: string, quote: ComposerQuote): boolean {
    const listener = quoteListeners.get(conversation);
    if (!listener) return false;
    listener(quote);
    return true;
}

/** El editor recibe las citas mientras está montado. */
export function useComposerQuoteListener(conversation: string, handler: (quote: ComposerQuote) => void): void {
    const ref = useRef(handler);
    useEffect(() => {
        ref.current = handler;
    });
    useEffect(() => {
        const listener = (quote: ComposerQuote) => ref.current(quote);
        quoteListeners.set(conversation, listener);
        return () => {
            if (quoteListeners.get(conversation) === listener) quoteListeners.delete(conversation);
        };
    }, [conversation]);
}

/*
 * Abrir una acción del chat desde afuera (0.79.0): ⌘K le pide al editor el mismo diálogo del menú «Acciones» y de `/`.
 */
const actionListeners = new Map<string, (action: ChatActionKey) => void>();

/** Abre esa acción en ese chat. false si no hay editor montado. */
export function openChatAction(conversation: string, action: ChatActionKey): boolean {
    const listener = actionListeners.get(conversation);
    if (!listener) return false;
    listener(action);
    return true;
}

/** El editor abre las acciones que le piden mientras está montado. */
export function useChatActionRequests(conversation: string, handler: (action: ChatActionKey) => void): void {
    const ref = useRef(handler);
    useEffect(() => {
        ref.current = handler;
    });
    useEffect(() => {
        const listener = (action: ChatActionKey) => ref.current(action);
        actionListeners.set(conversation, listener);
        return () => {
            if (actionListeners.get(conversation) === listener) actionListeners.delete(conversation);
        };
    }, [conversation]);
}
