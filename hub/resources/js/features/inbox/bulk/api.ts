import { type QueryClient, useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { leadKeys } from '@/features/leads/api';
import { api } from '@/lib/api';
import { once } from '@/lib/attempts';
import { inboxKeys } from '../api';
import { lacksOutcome } from '../outcomes/outcomes';
import type { Picks } from './picks';
import { picksBody } from './picks';
import type { BulkRequest, BulkResult } from './results';

/** Lo que cambia alrededor de un chat: «Ahora», las etiquetas que ya se usan, el perfil del lado y, por la etapa, los leads. */
export function aroundChanged(qc: QueryClient, ws: string): void {
    for (const queryKey of [inboxKeys.now(ws), inboxKeys.labels(ws), inboxKeys.panels(ws), leadKeys.all(ws)]) void qc.invalidateQueries({ queryKey });
}

/** Cambiaron varios chats: la lista, los que están abiertos y lo que hay alrededor. */
export function chatsChanged(qc: QueryClient, ws: string): void {
    for (const queryKey of [inboxKeys.lists(ws), inboxKeys.details(ws)]) void qc.invalidateQueries({ queryKey });
    aroundChanged(qc, ws);
}

/**
 * Varios chats a la vez (`InboxBulkController`). Dos toques no hacen el trabajo dos veces: el identificador de `once` va como `key`, y si la
 * respuesta no llegó, repetir lo mismo devuelve lo que ya se hizo.
 */
export function useBulkChats(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ picks, request }: { picks: Picks; request: BulkRequest }) =>
            once(`bulk:${ws}`, { ...request, ...picksBody(picks) }, ({ client_id: key, ...body }) => api.post<BulkResult>(`${wsPath(ws)}/inbox/bulk`, { ...body, key })),
        // Alguien cambió entre tanto cómo se cierran los chats: el siguiente intento lo tiene al día.
        onError: (e) => (lacksOutcome(e) ? void qc.invalidateQueries({ queryKey: inboxKeys.settings(ws) }) : undefined),
        onSettled: () => chatsChanged(qc, ws),
    });
}

/** Devuelve cada chat a como estaba, menos los que alguien ya cambió. */
export function useUndoBulk(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (token: string) => api.post<{ undone: number; kept: number }>(`${wsPath(ws)}/inbox/bulk/undo`, { token }),
        onSettled: () => chatsChanged(qc, ws),
    });
}
