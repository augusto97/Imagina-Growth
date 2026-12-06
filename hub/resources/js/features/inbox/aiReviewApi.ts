import { useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { inboxKeys } from './api';

/*
 * La respuesta de la IA que espera aprobación (0.22.0, docs/diseno/acciones-revisor.md §3.4): aprobar (con el texto si
 * se editó), descartar o pedir otra. Cada una cambia el chat y la lista (el filtro «Esperan tu aprobación»).
 */

/** `stale`: el cliente escribió después y no se envió; hay que preparar otra respuesta. */
export interface ReviewResult {
    ok?: boolean;
    stale?: boolean;
}

export function useAiReviewActions(ws: string, id: string) {
    const qc = useQueryClient();
    const base = `${wsPath(ws)}/inbox/conversations/${id}/ai-review`;
    const done = () => {
        void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, id) });
        void qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) });
    };
    return {
        approve: useMutation({
            mutationFn: (text?: string) => api.post<ReviewResult | null>(`${base}/approve`, text !== undefined ? { text } : undefined),
            onSettled: done,
        }),
        discard: useMutation({ mutationFn: () => api.post<ReviewResult | null>(`${base}/discard`), onSettled: done }),
        regenerate: useMutation({ mutationFn: () => api.post<ReviewResult | null>(`${base}/regenerate`), onSettled: done }),
    };
}
