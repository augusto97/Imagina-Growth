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
 * Contestar lo que la IA le pregunta al equipo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2). Reintentar la misma respuesta es
 * seguro: la primera gana y la de la misma persona no cuenta dos veces.
 */

export function useAnswerQuestion(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ question, ...body }: { question: string; answer: string; remember: boolean }) =>
            api.post<ConversationDetail>(`${wsPath(ws)}/inbox/conversations/${id}/ai-question/${question}/answer`, body),
        onSuccess: (chat) => void qc.setQueryData(inboxKeys.detail(ws, id), chat),
        // Si otra persona contestó antes, el chat trae qué dijo.
        onError: () => qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, id), exact: true }),
        onSettled: () => {
            void qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) });
            void qc.invalidateQueries({ queryKey: inboxKeys.badge(ws) });
        },
    });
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
            const { asks, ready } = questionsOf(chat);
            if (asks.length > 0 || ready.length > 0) return;
            wantAnswer(null);
            const by = chat.events?.findLast((e) => e.kind === 'team_answered')?.actor.name;
            toast.info(by ? t('inbox.question.noticeAnswered', { name: by }) : t('inbox.question.noticeGone'));
        });
    }, [qc, ws, id, t]);
}
