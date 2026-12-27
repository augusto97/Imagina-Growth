import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { keys, wsPath } from '@/api/queries';
import { api, isApiError } from '@/lib/api';
import type { ProductFeedState } from './types';

const path = (ws: string, site: string) => `${wsPath(ws)}/sites/${encodeURIComponent(site)}/product-feed`;
const feedKey = (ws: string, site: string) => [...keys.site(ws, site), 'products'] as const;

/** Leer un archivo va en la cola: mientras haya algo en curso, se vuelve a preguntar. */
const EVERY_MS = 2500;

const busy = (state: ProductFeedState | undefined) => (state?.draft?.task ?? state?.feed?.task ?? null) !== null;

export function useProductFeed(ws: string, site: string, enabled = true) {
    return useQuery({
        queryKey: feedKey(ws, site),
        queryFn: () => api.get<ProductFeedState>(path(ws, site)),
        enabled,
        refetchInterval: (query) => (busy(query.state.data) ? EVERY_MS : false),
    });
}

export type FeedCall =
    | { do: 'look'; url: string }
    | { do: 'upload'; file: File }
    | { do: 'answer'; of: 'draft' | 'feed'; currency?: string; decimal?: '.' | ',' }
    | { do: 'decide'; answer: 'yes' | 'no' }
    | { do: 'use' | 'discard' | 'refresh' | 'remove' | 'undo' };

function send(base: string, call: FeedCall): Promise<ProductFeedState> {
    switch (call.do) {
        case 'look':
            return api.post(base, { url: call.url });
        case 'upload': {
            const form = new FormData();
            form.append('file', call.file);
            return api.post(base, form);
        }
        case 'answer':
            return api.put(`${base}/answers`, { of: call.of, currency: call.currency, decimal: call.decimal });
        case 'decide':
            return api.post(`${base}/decide`, { answer: call.answer });
        case 'discard':
            return api.delete(`${base}/draft`);
        case 'remove':
            return api.delete(base);
        default:
            return api.post(`${base}/${call.do}`);
    }
}

/** Todo contesta cómo quedó. Si la pantalla mostraba algo viejo (409), se pone al día. Lo que está mal en un campo se dice en el campo; lo demás, en `onFail`. */
export function useFeedCall(ws: string, site: string, onFail: (error: unknown) => void) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (call: FeedCall) => send(path(ws, site), call),
        onMutate: () => qc.cancelQueries({ queryKey: feedKey(ws, site) }),
        onSuccess: (state) => qc.setQueryData(feedKey(ws, site), state),
        onError: (error) => {
            if (isApiError(error) && error.status === 409) void qc.invalidateQueries({ queryKey: feedKey(ws, site) });
            if (!isApiError(error) || Object.keys(error.fieldErrors).length === 0) onFail(error);
        },
    });
}

export type FeedRun = ReturnType<typeof useFeedCall>;

/** ¿Es esa la que está en curso? Para que solo su botón lo muestre. */
export const running = (run: FeedRun, what: FeedCall['do'], answer?: string): boolean =>
    run.isPending && run.variables.do === what && (answer === undefined || ('answer' in run.variables && run.variables.answer === answer));
