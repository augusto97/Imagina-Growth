import { create } from 'zustand';
import { optimisticMessage } from './lib';
import { type TextLimits, textPlan } from './textParts';
import type { ChatMessage } from './types';

/*
 * Lo que está saliendo (0.85.0). Un texto se ve en su chat apenas se envía (0.10.3), un mensaje por cada parte si no cabe en uno,
 * y cada copia se cambia por la del hub cuando el chat la trae (`client_id`). Vive aparte de lo que el chat tiene en memoria:
 * tomar el chat, un mensaje que entra o la mitad de las partes no las borran, no las repiten y no las desordenan.
 */

export interface Sending {
    clientId: string;
    text: string;
    /** El mensaje al que responde. */
    replyTo: string | null;
    at: string;
    /** Los mensajes que tenía el chat cuando el hub lo confirmó: falta que los traiga de nuevo. Null: sigue saliendo. */
    seen: readonly ChatMessage[] | null;
}

const NONE: Sending[] = [];

export const useSendingStore = create<{ chats: Record<string, Sending[]> }>()(() => ({ chats: {} }));

export const useSending = (conversationId: string): Sending[] => useSendingStore((s) => s.chats[conversationId] ?? NONE);

function change(conversationId: string, next: (list: Sending[]) => Sending[]): void {
    useSendingStore.setState((s) => {
        const list = s.chats[conversationId] ?? NONE;
        const changed = next(list);
        return changed.length === list.length && changed.every((x, i) => x === list[i]) ? s : { chats: { ...s.chats, [conversationId]: changed } };
    });
}

export function startSending(conversationId: string, item: Pick<Sending, 'clientId' | 'text' | 'replyTo'>): void {
    change(conversationId, (list) => [...list.filter((x) => x.clientId !== item.clientId), { ...item, at: new Date().toISOString(), seen: null }]);
}

/** No salió: su copia se quita (queda como «No salió», `unsent.ts`). */
export function endSending(conversationId: string, clientId: string): void {
    change(conversationId, (list) => list.filter((x) => x.clientId !== clientId));
}

/** El hub lo recibió. Su copia sigue a la vista hasta que el chat traiga otros mensajes que `seen`. */
export function confirmSending(conversationId: string, clientId: string, seen: readonly ChatMessage[]): void {
    change(conversationId, (list) => list.map((x) => (x.clientId === clientId ? { ...x, seen } : x)));
}

/** Quita lo confirmado que estos mensajes ya traen. */
export function clearSent(conversationId: string, messages: readonly ChatMessage[]): void {
    change(conversationId, (list) => list.filter((x) => x.seen === null || x.seen === messages));
}

/** El `client_id` de cada mensaje de un envío: el del primero y, en los que siguen, con su número (`SendTextParts` del hub). */
export function partId(clientId: string, n: number): string {
    return n === 0 ? clientId : `${clientId}:${String(n + 1)}`;
}

/** De qué envíos y partes son los mensajes que ya trae el chat. */
export function arrivedIds(messages: readonly ChatMessage[]): Set<string> {
    return new Set(messages.flatMap((m) => m.client_id ?? []));
}

/** Los mensajes del chat y, después, lo que está saliendo y el hub todavía no trae. */
export function withSending(messages: ChatMessage[], sending: Sending[], limits: TextLimits): ChatMessage[] {
    if (sending.length === 0) return messages;
    const arrived = arrivedIds(messages);
    const going = sending.flatMap((s) => {
        const quoted = messages.find((m) => m.id === s.replyTo);
        return textPlan(s.text, limits).parts.flatMap((text, n): ChatMessage[] => {
            const id = partId(s.clientId, n);
            if (arrived.has(id)) return [];
            return [{ ...optimisticMessage(id, text, new Date(s.at)), quoted: n === 0 && quoted ? { id: quoted.id, direction: quoted.direction, type: quoted.type, text: quoted.text } : null }];
        });
    });
    return going.length === 0 ? messages : [...messages, ...going];
}
