import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useConversationActions } from './api';
import { type UndoBody, type UndoKind, useUndoInbox } from './premiumApi';
import type { AiMode, ConversationDetail, ConversationStatus } from './types';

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

/** Cambiar el estado, asignar y devolver a la IA con «Deshacer» (las mismas llamadas de siempre, más el aviso). */
export function useUndoableActions(c: ConversationDetail, me: string | null | undefined) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, c.id);
    const undo = useUndoInbox(workspace.id);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));

    const offer = (body: UndoBody | null, values: Record<string, string> = {}) => {
        if (!body) return;
        toast.undo(t(undoTitleKey(body.kind, body.expect, me), values), t('inbox.undo.action'), () =>
            undo.mutate(
                { id: c.id, body },
                {
                    onSuccess: () => toast.info(t('inbox.undo.done')),
                    onError: (e) => (isApiError(e) && e.status === 409 ? toast.info(t('inbox.undo.conflict')) : fail(e)),
                },
            ),
        );
    };

    return {
        setStatus: (status: ConversationStatus) => {
            const before = c.status;
            actions.update.mutate({ status }, { onSuccess: () => offer(undoBody('status', before, status)), onError: fail });
        },
        assign: (userId: string | null, name?: string | null) => {
            const before = c.assignee?.id ?? null;
            actions.assign.mutate(userId, {
                onSuccess: (data) => offer(undoBody('assignee', before, data.assignee?.id ?? userId), { name: name ?? data.assignee?.name ?? '' }),
                onError: fail,
            });
        },
        /** Pone un modo de IA; «Responde sola» (devolver a la IA) lleva «Deshacer». */
        setAiMode: (mode: AiMode) => {
            const before = c.ai_mode;
            actions.update.mutate(
                { ai_mode: mode },
                { onSuccess: (data) => (mode === 'auto' ? offer(undoBody('ai_mode', before, data.ai_mode)) : undefined), onError: fail },
            );
        },
        busy: actions.update.isPending || actions.assign.isPending || undo.isPending,
    };
}
