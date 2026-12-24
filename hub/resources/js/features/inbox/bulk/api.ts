import { type QueryClient, useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { once } from '@/lib/attempts';
import { inboxKeys } from '../api';
import type { Picks } from './picks';
import { picksBody } from './picks';
import type { BulkRequest, BulkResult } from './results';

/** Cambiaron varios chats: la lista, los chats abiertos, «Ahora» y las etiquetas que ya se usan. */
export function chatsChanged(qc: QueryClient, ws: string): void {
    for (const queryKey of [inboxKeys.lists(ws), inboxKeys.details(ws), inboxKeys.now(ws), inboxKeys.labels(ws)]) void qc.invalidateQueries({ queryKey });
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
