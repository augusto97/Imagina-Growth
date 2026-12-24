import { useEffect, useRef } from 'react';
import type { ChatActionKey } from './types';

/*
 * Órdenes al editor del chat abierto desde afuera (0.19.0): los atajos (R responder, N nota, ⌘J sugerir), ⌘K y los
 * gestos del celular le hablan al editor sin que `ChatPane` tenga que pasar nada por props.
 */

/** `template` (0.87.0): abre las plantillas de WhatsApp. `undoSend` (0.88.0): deshace el último envío que todavía se puede. */
export type ComposerCommand = 'reply' | 'note' | 'suggest' | 'template' | 'undoSend';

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
 * Ir a un mensaje del chat (0.88.0): el que se encontró al buscar o el que explica una nota de calidad. Lo lleva `ChatMessages`, aunque sea
 * de hace meses y haya que traerlo.
 */
const placeListeners = new Map<string, (item: string) => Promise<boolean>>();

/** Lleva a ese mensaje (`msg_…`) o a esa nota (`cnn_…`). false si no se llegó: ya no está o el chat no está a la vista. */
export function goToMessage(conversation: string, item: string): Promise<boolean> {
    return placeListeners.get(conversation)?.(item) ?? Promise.resolve(false);
}

/** El chat lleva a los mensajes que le piden mientras está a la vista. */
export function useMessageRequests(conversation: string, handler: (item: string) => Promise<boolean>): void {
    const ref = useRef(handler);
    useEffect(() => {
        ref.current = handler;
    });
    useEffect(() => {
        const listener = (item: string) => ref.current(item);
        placeListeners.set(conversation, listener);
        return () => {
            if (placeListeners.get(conversation) === listener) placeListeners.delete(conversation);
        };
    }, [conversation]);
}

/*
 * Un texto para el editor del chat: los datos de un envío, un mensaje que no salió y se corrige. Se suma a lo escrito, nunca
 * lo reemplaza.
 */
const textListeners = new Map<string, (text: string) => unknown>();

/** Pone un texto en el editor de ese chat. false si no hay editor montado o si ahora no lo puede recibir. */
export function sendTextToComposer(conversation: string, text: string): boolean {
    const listener = textListeners.get(conversation);
    return listener !== undefined && listener(text) !== false;
}

/** ¿El editor de ese chat está montado? */
export function isComposerOpen(conversation: string): boolean {
    return textListeners.has(conversation);
}

/** El editor recibe los textos que le mandan mientras está montado; devuelve false si ahora no puede. */
export function useComposerText(conversation: string, handler: (text: string) => unknown): void {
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
 * «Editar» en la respuesta que espera aprobación (0.22.0): la pasa al editor y, al enviarla, cuenta como aprobada con cambios
 * (`AiReview.tsx`). Va por su propio canal desde la 0.84.0: con el de arriba, los datos de un envío no llegaban al editor o
 * se tomaban como esa respuesta ya corregida.
 */
const reviewListeners = new Map<string, (text: string) => void>();

/** Pasa la respuesta que espera aprobación al editor de ese chat. false si no hay editor montado. */
export function sendReviewToComposer(conversation: string, text: string): boolean {
    const listener = reviewListeners.get(conversation);
    if (!listener) return false;
    listener(text);
    return true;
}

/** El editor recibe la respuesta que se va a corregir mientras está montado. */
export function useReviewText(conversation: string, handler: (text: string) => void): void {
    const ref = useRef(handler);
    useEffect(() => {
        ref.current = handler;
    });
    useEffect(() => {
        const listener = (text: string) => ref.current(text);
        reviewListeners.set(conversation, listener);
        return () => {
            if (reviewListeners.get(conversation) === listener) reviewListeners.delete(conversation);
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
