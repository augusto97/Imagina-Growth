import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { useSyncExternalStore } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { wsPath } from '@/api/queries';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { once } from '@/lib/attempts';
import { recall, remember } from '@/lib/tabMemory';
import { toast, UNDO_MS, useToasts } from '@/stores/toast';
import { isComposerOpen } from '../chatBus';
import type { ConversationDetail, QuickReply, ReplyDoes, StepsResult } from '../types';
import { aroundChanged, chatsChanged, useUndoBulk } from './api';
import { doesText, stepsText, undoStepsText } from './steps';

/*
 * Lo que una respuesta rápida hace con el chat (0.88.0, docs/diseno/equipo-en-orden.md §2.3). Con mensaje, queda anotado junto a lo escrito y
 * viaja en el último mensaje que sale (`quick_reply_id`): el hub lo hace solo si ese mensaje salió. Sin mensaje, se hace de una vez
 * (`POST …/quick-replies/{id}/run`). En los dos, un aviso dice qué se hizo y qué no, con «Deshacer».
 */

/** La respuesta que se usó en lo que está escrito. */
export interface AfterSend {
    id: string;
    does: ReplyDoes[];
    /** A quién pasa el chat, para decir si está. */
    user: string | null;
}

/** null si esa respuesta no hace nada con el chat. `does`: lo que acaba de decir el hub al prepararla, si se le preguntó. */
export function afterSendOf(reply: QuickReply, does: ReplyDoes[] = reply.does ?? []): AfterSend | null {
    if (does.length === 0) return null;
    const user = reply.steps?.flatMap((s) => (s.type === 'assign' && 'user' in s ? [s.user] : []))[0] ?? null;
    return { id: reply.id, does, user };
}

/* Va por chat, como el borrador (`lib.ts`): al volver al chat, o después de una recarga, sigue con lo escrito. */
const KEY = 'chat-after';
const MAX = 30;
const listeners = new Set<() => void>();
const saved = () => (recall(KEY) ?? {}) as Partial<Record<string, AfterSend>>;

export const readAfterSend = (conversationId: string): AfterSend | null => saved()[conversationId] ?? null;

export function setAfterSend(conversationId: string, after: AfterSend | null): void {
    const { [conversationId]: old, ...others } = saved();
    if (after === null && old === undefined) return;
    remember(KEY, after === null ? others : Object.fromEntries([...Object.entries(others), [conversationId, after]].slice(-MAX)));
    listeners.forEach((tell) => tell());
}

/** Ya va con un mensaje: se quita, salvo que entretanto se haya elegido otra respuesta. */
export function usedAfterSend(conversationId: string, after: AfterSend | null): void {
    if (after !== null && readAfterSend(conversationId) === after) setAfterSend(conversationId, null);
}

/** Lo que se le agrega al mensaje que lo lleva. Aparte de lo escrito: con esto o sin esto, para el cliente es el mismo mensaje. */
export const afterBody = (after: AfterSend | null | undefined): { quick_reply_id?: string } => (after ? { quick_reply_id: after.id } : {});

const subscribe = (tell: () => void) => {
    listeners.add(tell);
    return () => {
        listeners.delete(tell);
    };
};

export const useAfterSend = (conversationId: string): AfterSend | null => useSyncExternalStore(subscribe, () => readAfterSend(conversationId));

/** El motivo por el que un mensaje no salió, y que lo demás espera con él. */
export function withWaits(reason: string, after: AfterSend | null | undefined, t: TFunction): string {
    const does = doesText(after?.does);
    return does === '' ? reason : `${reason} ${t('inboxBulk.after.waits', { does })}`;
}

/** Hacer lo de una respuesta sin mensaje, y decir cómo quedó el chat después de cualquiera de las dos formas. */
export function useReplySteps(c: Pick<ConversationDetail, 'id' | 'contact'>) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const qc = useQueryClient();
    const ws = workspace.id;
    const undo = useUndoBulk(ws);
    const { mutateAsync, isPending } = useMutation({
        // Dos toques no lo hacen dos veces, y si la respuesta no llegó, repetirlo devuelve lo que ya se hizo.
        mutationFn: (replyId: string) =>
            once(`steps:${c.id}`, { replyId }, ({ client_id }) => api.post<{ steps: StepsResult }>(`${wsPath(ws)}/inbox/conversations/${c.id}/quick-replies/${replyId}/run`, { client_id })),
        onSettled: () => chatsChanged(qc, ws),
    });

    const undoLast = (token: string, sent: boolean) =>
        undo.mutateAsync(token).then(
            (result) => {
                const { title, detail } = undoStepsText(result, { t, sent });
                toast.info(title, detail);
            },
            (e: unknown) => toast.error(t('inboxBulk.result.undoFailed'), errorMessage(e, t)),
        );

    /** Lo que pasó, en un aviso. `sent`: iba con un mensaje. Si el chat ya no le aparece a quien la usó, se vuelve a la lista. */
    const tell = (result: StepsResult | null, sent: boolean) => {
        const here = isComposerOpen(c.id);
        const { title, detail, partial } = stepsText(result, { t, sent, name: here ? undefined : (c.contact?.name ?? t('inbox.unknownContact')) });
        const token = result?.undo ?? null;
        const action = token === null ? {} : { duration: UNDO_MS, action: { label: t('common.undo'), onClick: () => void undoLast(token, sent) } };
        useToasts.getState().push({ title, description: detail, tone: partial ? 'default' : 'success', ...action });
        if (sent) aroundChanged(qc, ws);
        if (here && result?.gone) void navigate(`/w/${ws}/bandeja`);
    };

    return {
        running: isPending,
        tell,
        run: (replyId: string) => {
            if (isPending) return;
            void mutateAsync(replyId).then(
                (r) => tell(r.steps, false),
                (e: unknown) => toast.error(errorMessage(e, t)),
            );
        },
    };
}
