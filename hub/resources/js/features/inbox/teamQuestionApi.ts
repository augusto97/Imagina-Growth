import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useCallback } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { toast } from '@/stores/toast';
import { inboxKeys } from './api';
import { questionsOf, useWantedAnswer, wantAnswer } from './teamQuestion';
import type { ConversationDetail } from './types';

/*
 * Contestar lo que la IA le pregunta al equipo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2) y decidir lo que pide permiso para
 * hacer (0.90.0, docs/diseno/conexiones-abiertas.md §5). Reintentar lo mismo es seguro: lo primero gana y lo de la misma persona no
 * cuenta dos veces.
 */

/** El chat queda como lo dejó el hub. Al fallar se vuelve a pedir: trae qué dijo quien llegó antes, qué escribió el cliente o por qué ya no se puede. */
function useDecisions(ws: string, id: string) {
    const qc = useQueryClient();
    return {
        path: (question: string, what: string) => `${wsPath(ws)}/inbox/conversations/${id}/ai-question/${question}/${what}`,
        settle: {
            onSuccess: (chat: ConversationDetail) => void qc.setQueryData(inboxKeys.detail(ws, id), chat),
            onError: () => qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, id), exact: true }),
            onSettled: () => {
                void qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) });
                void qc.invalidateQueries({ queryKey: inboxKeys.badge(ws) });
            },
        },
    };
}

export function useAnswerQuestion(ws: string, id: string) {
    const { path, settle } = useDecisions(ws, id);
    return useMutation({
        mutationFn: ({ question, ...body }: { question: string; answer: string; remember: boolean }) => api.post<ConversationDetail>(path(question, 'answer'), body),
        ...settle,
    });
}

/** «Hacerlo» —tal cual o con lo que se cambió— y «No». `seen`: el mensaje del cliente que ya se leyó en la tarjeta. */
export function useDecideApproval(ws: string, id: string) {
    const { path, settle } = useDecisions(ws, id);
    return {
        allow: useMutation({
            mutationFn: ({ question, ...body }: { question: string; changes?: Record<string, string>; seen?: string }) => api.post<ConversationDetail>(path(question, 'allow'), body),
            ...settle,
        }),
        deny: useMutation({
            mutationFn: ({ question, ...body }: { question: string; why?: string }) => api.post<ConversationDetail>(path(question, 'deny'), body),
            ...settle,
        }),
    };
}

/**
 * El aviso «Responder» (`?accion=contestar`) lleva el cursor a la respuesta (`useWantedAnswer`). El chat pudo quedar guardado de antes:
 * se vuelve a pedir y, si ya no hay nada que contestar, se dice. Sin señal no se dice nada que no se sepa.
 */
export function useAnswerFromNotice(ws: string, id: string): () => void {
    const qc = useQueryClient();
    const { t } = useTranslation();
    return useCallback(() => {
        wantAnswer(id);
        const key = inboxKeys.detail(ws, id);
        const from = Date.now();
        void qc.refetchQueries({ queryKey: key, exact: true }).then(() => {
            const state = qc.getQueryState<ConversationDetail>(key);
            const chat = state?.data;
            if (useWantedAnswer.getState().chat !== id || chat === undefined || state === undefined || state.dataUpdatedAt < from) return;
            const { asks, doing, ready } = questionsOf(chat);
            if (asks.length > 0 || doing.length > 0 || ready.length > 0) return;
            wantAnswer(null);
            const last = chat.events?.findLast((e) => e.kind === 'team_answered');
            const by = last?.actor.name;
            toast.info(by ? t(last.data.kind === 'approval' ? 'inbox.approval.noticeDecided' : 'inbox.question.noticeAnswered', { name: by }) : t('inbox.question.noticeGone'));
        });
    }, [qc, ws, id, t]);
}
