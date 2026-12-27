import type { TFunction } from 'i18next';
import { useCallback, useEffect, useMemo, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { create } from 'zustand';
import { errorMessage } from '@/features/contacts/errors';
import { isApiError } from '@/lib/api';
import { toast, useToasts } from '@/stores/toast';
import { useConversationActions } from './api';
import { afterBody, type AfterSend, setAfterSend, useReplySteps, withWaits } from './bulk/afterSend';
import { type ComposerQuote, isComposerOpen, sendQuoteToComposer, sendTextToComposer } from './chatBus';
import { clearHeld, useHeld, withHeld } from './held';
import { clientIdFor, draftFor, keepDraft, newClientId, optimisticMessage, settleAttempt } from './lib';
import { asOwnMail, restoreCopies } from './mail/mailDraft';
import { arrivedIds, clearSent, partId, useSending, withSending } from './sending';
import { type TextLimits, textParts, textPlan } from './textParts';
import type { ChatMessage, ConversationDetail, SendBody, SendResult } from './types';

/*
 * Lo que se escribió y no salió (0.84.0): se queda en su chat como una burbuja «No salió», con el motivo, y desde ahí se
 * reintenta, se corrige o se quita. Antes el texto volvía a la caja solo si estaba vacía, y si la persona ya había cambiado
 * de chat se perdía. Vive en memoria y fuera del editor: puede tener datos personales y no se guarda en el navegador.
 *
 * Un texto largo sale en varios mensajes (0.85.0): si alcanzó a salir una parte, aquí queda solo lo que falta.
 */

export interface Unsent {
    clientId: string;
    body: Omit<SendBody, 'client_id'>;
    /** Se mandó con «La IA sigue» puesto. */
    keepAi: boolean;
    /** El mensaje al que respondía. */
    quote: ComposerQuote | null;
    /** Lo que se hace con el chat cuando salga (0.88.0, `bulk/afterSend.ts`). */
    after?: AfterSend | null;
    reason: string;
    at: string;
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

export function holdUnsent(conversationId: string, item: Unsent): void {
    useUnsentStore.setState((s) => ({ chats: { ...s.chats, [conversationId]: [...(s.chats[conversationId] ?? NONE).filter((u) => u.clientId !== item.clientId), item] } }));
}

/** El texto que faltó, si el hub mandó una parte y otra no pudo salir (0.85.0). */
export function restOf(e: unknown): string | null {
    return (isApiError(e) ? (e.body as SendResult | null)?.rest : null) || null;
}

/** Deja en el chat lo que no salió. De un texto que salió a medias, solo lo que faltó: ya es otro mensaje. */
export function keepUnsent(conversationId: string, item: Omit<Unsent, 'reason' | 'at'>, e: unknown, reason: string): void {
    const rest = restOf(e);
    holdUnsent(conversationId, { ...item, ...(rest === null ? {} : { clientId: newClientId(), body: { type: 'text', text: rest }, quote: null }), reason, at: new Date().toISOString() });
}

/** Por qué no salió, en palabras: sin red, una falla nuestra o lo que dijo el hub. */
export function unsentReason(e: unknown, t: TFunction): string {
    if (isApiError(e, 'network')) return t('inbox.unsent.network');
    if (isApiError(e) && e.status >= 500) return t('inbox.unsent.server');
    const result = isApiError(e) ? (e.body as SendResult | null) : null;
    return result?.message ?? errorMessage(e, t);
}

/**
 * Lo que falta de un envío que no se supo cómo terminó: la respuesta se perdió, pero el hub pudo mandarlo, o una parte, y el chat
 * lo dice. `text` null: salió todo. `some`: ya salió algo.
 */
export function leftOf(messages: readonly ChatMessage[], u: Pick<Unsent, 'clientId' | 'body'>, limits: TextLimits): { text: string | null; some: boolean } {
    const text = u.body.text ?? '';
    const arrived = arrivedIds(messages);
    if (!arrived.has(u.clientId)) return { text, some: false };
    const sent = textPlan(text, limits).parts.findIndex((_, n) => !arrived.has(partId(u.clientId, n)));
    return { text: sent < 0 ? null : (textParts(text, limits?.max_text ?? 0, limits?.text_bytes, sent).at(-1) ?? null), some: true };
}

/** Los mensajes del chat y, en una burbuja cada uno, lo que no salió. */
export function withUnsent(messages: ChatMessage[], unsent: Unsent[], limits: TextLimits): ChatMessage[] {
    const held = unsent.flatMap((u): ChatMessage[] => {
        const left = leftOf(messages, u, limits);
        if (left.text === null) return [];
        const quoted = u.quote && !left.some ? { id: u.quote.id, direction: u.quote.direction, type: u.quote.type, text: u.quote.text } : null;
        return [{ ...optimisticMessage(u.clientId, left.text, new Date(u.at)), status: 'failed', failed_reason: u.reason, quoted }];
    });
    return held.length === 0 ? messages : [...messages, ...held];
}

/**
 * Los mensajes del chat (`messages`: también los anteriores ya cargados) con lo que está saliendo, lo que todavía se puede deshacer
 * (0.88.0, `held.ts`) y lo que no salió, cada uno una sola vez. Lo que el hub ya trae se quita de esas listas: también lo que parecía no
 * haber salido y sí llegó.
 */
export function useOwnMessages(c: ConversationDetail, messages: ChatMessage[]): ChatMessage[] {
    const sending = useSending(c.id);
    const held = useHeld(c.id);
    const unsent = useUnsent(c.id);
    useEffect(() => {
        clearSent(c.id, c.messages);
        clearHeld(c.id, c.messages);
        unsent.filter((u) => leftOf(c.messages, u, c.account).text === null).forEach((u) => dropUnsent(c.id, u.clientId));
    }, [c, sending, held, unsent]);
    const mail = c.channel === 'email';
    return useMemo(() => {
        const own = withUnsent(withHeld(withSending(messages, sending, c.account), held, c.account), unsent, c.account);
        return mail ? own.map(asOwnMail) : own;
    }, [messages, sending, held, unsent, c.account, mail]);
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

export function useUnsentActions(workspaceId: string, c: ConversationDetail, name: string): UnsentActions {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const conversationId = c.id;
    const { send, retry } = useConversationActions(workspaceId, conversationId);
    const { tell: tellSteps } = useReplySteps(c);
    const now = { t, c, name, post: send.mutateAsync, tellSteps, retry, open: () => void navigate(`/w/${workspaceId}/bandeja/${conversationId}`) };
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
            const { post, tellSteps: done, c: chat } = live.current;
            const item = useUnsentStore.getState().chats[conversationId]?.find((u) => u.clientId === clientId);
            if (!item) return;
            const left = leftOf(chat.messages, item, chat.account);
            if (action === 'edit' && left.text !== null && !editText(left.text)) return;
            dropUnsent(conversationId, clientId);
            if (action === 'edit' && item.quote && !left.some) sendQuoteToComposer(conversationId, item.quote);
            if (action === 'edit' && item.after) setAfterSend(conversationId, item.after);
            if (action === 'edit') restoreCopies(conversationId, item.body.cc);
            if (action !== 'retry' || left.text === null) return;
            // El mismo identificador si no se supo cómo terminó (el hub manda solo lo que falte); si lo rechazó, uno nuevo.
            const again = left.some ? clientId : clientIdFor(conversationId, item.body);
            post({ ...item.body, ...afterBody(item.after), client_id: again, ...(item.keepAi ? { keep_ai: true } : {}) }).then(
                (r) => {
                    settleAttempt(conversationId, item.body, again, null);
                    if (item.after) done(r.steps ?? null, true);
                },
                (e: unknown) => {
                    settleAttempt(conversationId, item.body, again, e);
                    const { t: tell, name: who, open } = live.current;
                    const reason = withWaits(unsentReason(e, tell), item.after, tell);
                    keepUnsent(conversationId, { ...item, clientId: again }, e, reason);
                    tellUnsentElsewhere(conversationId, { t: tell, name: who, reason, open });
                },
            );
        },
        [conversationId, editText],
    );
    return { onUnsent, resend, resending: retry.isPending ? retry.variables : null, editText };
}
