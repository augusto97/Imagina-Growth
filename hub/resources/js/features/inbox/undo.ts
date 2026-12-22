import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api, isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { inboxKeys, useConversationActions } from './api';
import { type UndoBody, type UndoKind, useUndoInbox } from './premiumApi';
import type { AiMode, ConversationDetail, ConversationStatus, ConversationSummary } from './types';

/*
 * «Deshacer» en lugar de confirmar (0.19.0, competencia-experiencia.md §3 #29): cerrar, cambiar el estado, asignar y
 * devolver a la IA se hacen en el momento y el aviso ofrece «Deshacer» durante 5 s. Deshacer pide al hub volver al valor
 * de antes solo si el chat sigue como lo dejó la acción (si otra persona ya lo cambió, se respeta su cambio).
 */

/** Lo que hay que pedir para deshacer un cambio (null si no cambió nada). */
export function undoBody(kind: UndoKind, before: string | null, after: string | null): UndoBody | null {
    if (before === after) return null;
    return { kind, expect: after, restore: before };
}

/** El texto del aviso según lo que se hizo (llaves de `inbox.undo`). */
export function undoTitleKey(kind: UndoKind, after: string | null, me: string | null | undefined): string {
    if (kind === 'status') return `inbox.undo.status_${after ?? 'open'}`;
    if (kind === 'ai_mode') return 'inbox.undo.giveBack';
    if (after === null) return 'inbox.undo.unassigned';
    return after === me ? 'inbox.undo.assignedMe' : 'inbox.undo.assigned';
}

type Chat = Pick<ConversationSummary, 'id' | 'status' | 'assignee' | 'ai_mode'>;

/** Ofrece «Deshacer» de un cambio ya hecho (lo comparten el chat y los gestos de la lista). */
function useOfferUndo(me: string | null | undefined) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const undo = useUndoInbox(workspace.id);
    const offer = (id: string, body: UndoBody | null, values: Record<string, string> = {}) => {
        if (!body) return;
        toast.undo(t(undoTitleKey(body.kind, body.expect, me), values), t('inbox.undo.action'), () =>
            undo.mutate(
                { id, body },
                {
                    onSuccess: () => toast.info(t('inbox.undo.done')),
                    onError: (e) => (isApiError(e) && e.status === 409 ? toast.info(t('inbox.undo.conflict')) : toast.error(errorMessage(e, t))),
                },
            ),
        );
    };
    return { offer, pending: undo.isPending };
}

/** Cambiar el estado, asignar y devolver a la IA desde el chat, con «Deshacer». */
export function useUndoableActions(c: Chat, me: string | null | undefined) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, c.id);
    const { offer, pending } = useOfferUndo(me);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));

    return {
        setStatus: (status: ConversationStatus) => {
            const before = c.status;
            actions.update.mutate({ status }, { onSuccess: () => offer(c.id, undoBody('status', before, status)), onError: fail });
        },
        assign: (userId: string | null, name?: string | null) => {
            const before = c.assignee?.id ?? null;
            actions.assign.mutate({ userId, ...(userId !== null && userId === me ? { seen: before } : {}) }, {
                onSuccess: (data) => offer(c.id, undoBody('assignee', before, data.assignee?.id ?? null), { name: name ?? data.assignee?.name ?? '' }),
                onError: fail,
            });
        },
        /** Pone un modo de IA; «Responde sola» (devolver a la IA) lleva «Deshacer». */
        setAiMode: (mode: AiMode) => {
            const before = c.ai_mode;
            actions.update.mutate({ ai_mode: mode }, { onSuccess: (data) => (mode === 'auto' ? offer(c.id, undoBody('ai_mode', before, data.ai_mode)) : undefined), onError: fail });
        },
        busy: actions.update.isPending || actions.assign.isPending || pending,
    };
}

/**
 * Cerrar o asignarse un chat desde la lista (gestos del celular), sin montar las acciones de cada fila: una sola
 * instancia para toda la lista.
 */
export function useListActions(me: string | null | undefined) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const { offer } = useOfferUndo(me);
    const done = (id: string, data: ConversationDetail) => {
        qc.setQueryData(inboxKeys.detail(workspace.id, id), data);
        void qc.invalidateQueries({ queryKey: inboxKeys.lists(workspace.id) });
    };
    const base = (id: string) => `${wsPath(workspace.id)}/inbox/conversations/${id}`;
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    return {
        close: (c: Chat) => {
            if (c.status === 'closed') return;
            const before = c.status;
            api.patch<ConversationDetail>(base(c.id), { status: 'closed' }).then((data) => {
                done(c.id, data);
                offer(c.id, undoBody('status', before, 'closed'));
            }, fail);
        },
        assignMe: (c: Chat) => {
            if (!me || c.assignee?.id === me) return;
            const before = c.assignee?.id ?? null;
            api.post<ConversationDetail>(`${base(c.id)}/assign`, { user_id: me, seen: before }).then((data) => {
                done(c.id, data);
                offer(c.id, undoBody('assignee', before, data.assignee?.id ?? null));
            }, fail);
        },
    };
}
