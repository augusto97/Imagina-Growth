import type { TFunction } from 'i18next';
import { useCallback, useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { create } from 'zustand';
import { errorMessage } from '@/features/contacts/errors';
import { isApiError } from '@/lib/api';
import { toast, useToasts } from '@/stores/toast';
import { useConversationActions } from './api';
import { type ComposerQuote, isComposerOpen, sendQuoteToComposer, sendTextToComposer } from './chatBus';
import { clientIdFor, draftFor, keepDraft, optimisticMessage, settleAttempt } from './lib';
import type { ChatMessage, SendBody, SendResult } from './types';

/*
 * Lo que se escribió y no salió (0.84.0): se queda en su chat como una burbuja «No salió», con el motivo, y desde ahí se
 * reintenta, se corrige o se quita. Antes el texto volvía a la caja solo si estaba vacía, y si la persona ya había cambiado
 * de chat se perdía. Vive en memoria y fuera del editor: puede tener datos personales y no se guarda en el navegador.
 */

export interface Unsent {
    clientId: string;
    body: Omit<SendBody, 'client_id'>;
    /** Se mandó con «La IA sigue» puesto. */
    keepAi: boolean;
    /** El mensaje al que respondía. */
    quote: ComposerQuote | null;
    reason: string;
    at: string;
    /** «Reintentar» lo está mandando otra vez. */
    sending?: boolean;
}

export type UnsentAction = 'retry' | 'edit' | 'remove';

const NONE: Unsent[] = [];

export const useUnsentStore = create<{ chats: Record<string, Unsent[]> }>()(() => ({ chats: {} }));

export const useUnsent = (conversationId: string): Unsent[] => useUnsentStore((s) => s.chats[conversationId] ?? NONE);

export function dropUnsent(conversationId: string, clientId: string): void {
    useUnsentStore.setState((s) => {
        const list = s.chats[conversationId];
        if (!list?.some((u) => u.clientId === clientId)) return s;
        return { chats: { ...s.chats, [conversationId]: list.filter((u) => u.clientId !== clientId) } };
    });
}

/** Lo deja en el chat. `was`: el identificador con el que estaba, si cambió al reintentar. */
export function holdUnsent(conversationId: string, item: Unsent, was = item.clientId): void {
    useUnsentStore.setState((s) => ({
        chats: { ...s.chats, [conversationId]: [...(s.chats[conversationId] ?? NONE).filter((u) => u.clientId !== item.clientId && u.clientId !== was), item] },
    }));
}

/** Por qué no salió, en palabras: sin red, una falla nuestra o lo que dijo el hub. */
export function unsentReason(e: unknown, t: TFunction): string {
    if (isApiError(e, 'network')) return t('inbox.unsent.network');
    if (isApiError(e) && e.status >= 500) return t('inbox.unsent.server');
    const result = isApiError(e) ? (e.body as SendResult | null) : null;
    return result?.message ?? errorMessage(e, t);
}

/** La misma burbuja que estaba saliendo, ahora como no enviada (o saliendo otra vez). */
function unsentMessage(u: Unsent): ChatMessage {
    return {
        ...optimisticMessage(u.clientId, u.body.text ?? '', new Date(u.at)),
        ...(u.sending ? {} : { status: 'failed', failed_reason: u.reason }),
        quoted: u.quote ? { id: u.quote.id, direction: u.quote.direction, type: u.quote.type, text: u.quote.text } : null,
    };
}

/** Los mensajes del chat y lo que no salió, sin repetir la copia que todavía decía «Enviando». */
export function withUnsent(messages: ChatMessage[], unsent: Unsent[]): ChatMessage[] {
    if (unsent.length === 0) return messages;
    const held = unsent.map(unsentMessage);
    const ids = new Set(held.map((m) => m.id));
    return [...messages.filter((m) => !ids.has(m.id)), ...held];
}

/** Si ese chat ya no está en pantalla, un aviso dice a quién no le llegó y lleva a él. False si está a la vista. */
export function tellUnsentElsewhere(conversationId: string, { t, name, reason, open }: { t: TFunction; name: string; reason: string; open: () => void }): boolean {
    if (isComposerOpen(conversationId)) return false;
    useToasts.getState().push({ title: t('inbox.unsent.elsewhere', { name }), description: reason, tone: 'error', action: { label: t('inbox.unsent.open'), onClick: open } });
    return true;
}

/**
 * Pone un texto en el editor de ese chat sin pisar lo escrito; si el chat no está abierto, queda en su borrador. False si
 * hay una nota (o una instrucción para la IA) a medias: juntarlos podría mandarle la nota al cliente.
 */
export function putInComposer(conversationId: string, text: string): boolean {
    if (sendTextToComposer(conversationId, text)) return true;
    if (isComposerOpen(conversationId)) return false;
    const draft = draftFor(conversationId);
    if (draft.mode !== 'customer' && draft.text.trim() !== '') return false;
    keepDraft(conversationId, joinText(draft.text, text), 'customer');
    return true;
}

/** Lo que ya estaba escrito y lo que se agrega, en su propio renglón. */
export function joinText(written: string, added: string): string {
    return written.trim() === '' ? added : `${written.trimEnd()}\n${added}`;
}

/** Qué hacer con lo que no salió. Las funciones son estables: las burbujas van memorizadas. */
export interface UnsentActions {
    /** «Reintentar», «Editar» y «Quitar» de lo que no alcanzó a salir del navegador. */
    onUnsent: (clientId: string, action: UnsentAction) => void;
    /** «Volver a enviar» uno que WhatsApp, Meta o una regla no dejaron salir: es el mismo mensaje y baja al final del chat. */
    resend: (messageId: string) => void;
    /** El que se está volviendo a enviar. */
    resending: string | null;
    /** Lleva un texto a la caja para corregirlo; si hay una nota a medias, lo dice. */
    editText: (text: string) => boolean;
}

export function useUnsentActions(workspaceId: string, conversationId: string, name: string): UnsentActions {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const { send, retry } = useConversationActions(workspaceId, conversationId);
    const now = { t, name, post: send.mutateAsync, retry, open: () => void navigate(`/w/${workspaceId}/bandeja/${conversationId}`) };
    const live = useRef(now);
    useEffect(() => {
        live.current = now;
    });
    const resend = useCallback((messageId: string) => {
        const { t: say, retry: again } = live.current;
        if (!again.isPending) again.mutate(messageId, { onError: (e) => toast.error(errorMessage(e, say)) });
    }, []);
    const editText = useCallback(
        (text: string) => {
            const placed = putInComposer(conversationId, text);
            if (!placed) toast.info(live.current.t('inbox.unsent.noteFirst'));
            return placed;
        },
        [conversationId],
    );
    const onUnsent = useCallback(
        (clientId: string, action: UnsentAction) => {
            const { post } = live.current;
            const item = useUnsentStore.getState().chats[conversationId]?.find((u) => u.clientId === clientId);
            if (!item) return;
            if (action === 'edit' && !editText(item.body.text ?? '')) return;
            if (action !== 'retry') {
                dropUnsent(conversationId, clientId);
                if (action === 'edit' && item.quote) sendQuoteToComposer(conversationId, item.quote);
                return;
            }
            // El mismo identificador si no se supo cómo terminó (el hub no lo repite); si lo rechazó, uno nuevo.
            const again = clientIdFor(conversationId, item.body);
            holdUnsent(conversationId, { ...item, clientId: again, sending: true, at: new Date().toISOString() }, clientId);
            post({ ...item.body, client_id: again, ...(item.keepAi ? { keep_ai: true } : {}) }).then(
                () => {
                    settleAttempt(conversationId, item.body, again, null);
                    dropUnsent(conversationId, again);
                },
                (e: unknown) => {
                    settleAttempt(conversationId, item.body, again, e);
                    const { t: tell, name: who, open } = live.current;
                    const reason = unsentReason(e, tell);
                    holdUnsent(conversationId, { ...item, clientId: again, reason, at: new Date().toISOString() });
                    tellUnsentElsewhere(conversationId, { t: tell, name: who, reason, open });
                },
            );
        },
        [conversationId, editText],
    );
    return { onUnsent, resend, resending: retry.isPending ? retry.variables : null, editText };
}
