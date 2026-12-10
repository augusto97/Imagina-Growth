/*
 * El chat de una persona visto desde otro módulo (K2, 0.27.0: el panel del lead, su tarjeta y la cita). Lo arma el hub
 * con los permisos de la bandeja (`Inbox\Queries\ContactChats`): quien solo ve sus chats no recibe los mensajes de los
 * demás, solo `taken`. «Abrir chat» va siempre a `chatWithContactPath` (newChat.ts). Lógica pura, sin React.
 */

export interface ChatLine {
    direction: 'in' | 'out';
    text: string | null;
    type: string;
    at: string | null;
}

export interface ContactChat {
    conversation_id: string | null;
    channel: string | null;
    status: string | null;
    /** Tiene chat, pero lo atiende otra persona del equipo (quien mira no lo puede abrir). */
    taken: boolean;
    /** Sin chat, pero se le puede escribir: tiene WhatsApp guardado y hay un WhatsApp conectado. */
    can_start: boolean;
    last_message_at: string | null;
    messages: ChatLine[];
}

/** chat: hay un chat que se puede abrir; taken: lo atiende otra persona; start: se puede empezar; none: no hay cómo. */
export type PeekState = 'chat' | 'taken' | 'start' | 'none';

/** null cuando quien mira no usa la bandeja (el hub no manda el chat). */
export function peekState(chat: ContactChat | null | undefined): PeekState | null {
    if (!chat) return null;
    if (chat.conversation_id) return 'chat';
    if (chat.taken) return 'taken';
    if (chat.can_start) return 'start';
    return 'none';
}

/** «Abrir chat» solo cuando lleva a algo: un chat que se puede abrir o uno que se puede empezar. */
export function canOpenChat(chat: ContactChat | null | undefined): boolean {
    const state = peekState(chat);
    return state === 'chat' || state === 'start';
}

/** El último mensaje del chat (la tarjeta del lead muestra solo ese). */
export function lastLine(chat: ContactChat | null | undefined): ChatLine | null {
    return chat?.messages.at(-1) ?? null;
}

/** El texto de una línea en una sola línea, sin saltos; null si es un archivo sin texto. */
export function lineText(line: ChatLine): string | null {
    const text = line.text?.replace(/\s+/g, ' ').trim();
    return text ? text : null;
}
