import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/* Imagina Base (0.64.0, modulos.md M19): las consultas de `routes/api/imagina-base.php`. */

export type BaseSource = 'contacts' | 'leads' | 'orders';

export interface BaseConnectionInfo {
    id: string;
    base_url: string;
    tenant_name: string;
    connected_as: string;
    token_hint: string;
    status: 'active' | 'error';
    last_error: string | null;
    webhook: { status: 'active' | 'unavailable' | 'failed' | null; url: string; last_event_at: string | null };
    connected_at: string | null;
}

export interface BaseSyncRow {
    id: string;
    source: BaseSource;
    list: { id: number; name: string; url: string | null };
    fields: { growth: string; field_id: number; direction: 'out' | 'both'; label: string }[];
    options: { segment_id: string | null; segment_name: string | null; pipeline_id: string | null; pipeline_name: string | null; only_paid: boolean };
    create_from_base: boolean;
    enabled: boolean;
    status: 'pending' | 'syncing' | 'ok' | 'error';
    last_error: string | null;
    paused_until: string | null;
    caught_up: boolean;
    last_synced_at: string | null;
    counts: { total: number; linked: number; from_base: number; failed: number; retrying: number; deleted: number };
}

export interface CatalogField {
    key: string;
    kind: string;
    label: string;
    both: boolean;
    match: boolean;
    suggest: string[];
    options?: string[];
}

export interface BaseOverview {
    connection: BaseConnectionInfo | null;
    default_url: string;
    sources: { source: BaseSource; available: boolean; sync: BaseSyncRow | null }[];
    catalog: Record<BaseSource, CatalogField[]>;
    choices: { segments: { id: string; name: string; members: number }[]; pipelines: { id: string; name: string }[] };
}

export interface BaseList {
    id: number;
    name: string;
    slug: string | null;
    icon: string | null;
    used_by: BaseSource | null;
}

export interface BaseField {
    id: number;
    label: string;
    slug: string;
    type: string;
    is_unique: boolean;
    is_primary: boolean;
    target_list_id: number | null;
}

export interface SuggestedField {
    growth: string;
    field_id: number;
    direction: 'out' | 'both';
}

export interface BaseFieldsReply {
    data: BaseField[];
    suggested: SuggestedField[];
    contacts_list_id: number | null;
}

export interface SaveSyncBody {
    list: { id: number | null } | { create: { name: string } };
    fields: ({ growth: string; create: true; direction: 'out' | 'both' } | { growth: string; field_id: number; direction: 'out' | 'both' })[];
    options: { segment_id?: string | null; pipeline_id?: string | null; only_paid?: boolean };
    create_from_base: boolean;
}

const root = (ws: string) => `${wsPath(ws)}/integrations/imagina-base`;

export const baseKeys = {
    all: (ws: string) => ['ws', ws, 'imagina-base'] as const,
    overview: (ws: string) => ['ws', ws, 'imagina-base', 'overview'] as const,
    lists: (ws: string) => ['ws', ws, 'imagina-base', 'lists'] as const,
    fields: (ws: string, list: number, source: BaseSource) => ['ws', ws, 'imagina-base', 'fields', list, source] as const,
};

/** La pantalla; mientras una sincronización va en camino, se vuelve a pedir cada 5 s para ver el avance. */
export function useBaseOverview(ws: string) {
    return useQuery({
        queryKey: baseKeys.overview(ws),
        queryFn: ({ signal }) => api.get<BaseOverview>(root(ws), signal),
        refetchInterval: (query) => {
            const data = query.state.data;
            const busy = data?.sources.some((s) => s.sync !== null && s.sync.enabled && (!s.sync.caught_up || s.sync.status === 'syncing' || s.sync.status === 'pending'));
            return busy ? 5000 : false;
        },
    });
}

export function useBaseLists(ws: string, enabled: boolean) {
    return useQuery({ queryKey: baseKeys.lists(ws), enabled, queryFn: ({ signal }) => api.get<{ data: BaseList[] }>(`${root(ws)}/lists`, signal), staleTime: 30_000 });
}

export function useBaseFields(ws: string, list: number | null, source: BaseSource) {
    return useQuery({
        queryKey: baseKeys.fields(ws, list ?? 0, source),
        enabled: list !== null,
        queryFn: ({ signal }) => api.get<BaseFieldsReply>(`${root(ws)}/lists/${list ?? 0}/fields?source=${source}`, signal),
        staleTime: 30_000,
    });
}

function useRefresh(ws: string) {
    const qc = useQueryClient();
    return () => void qc.invalidateQueries({ queryKey: baseKeys.all(ws) });
}

export function useConnectBase(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({
        mutationFn: (body: { token: string; base_url?: string | null }) => api.post<{ connection: BaseConnectionInfo }>(`${root(ws)}/connection`, body),
        onSuccess: refresh,
    });
}

export function useDisconnectBase(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({ mutationFn: () => api.delete<unknown>(`${root(ws)}/connection`), onSuccess: refresh });
}

export function useRetryWebhook(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({ mutationFn: () => api.post<{ connection: BaseConnectionInfo }>(`${root(ws)}/connection/webhook`, {}), onSettled: refresh });
}

export function useSaveBaseSync(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({
        mutationFn: ({ source, body }: { source: BaseSource; body: SaveSyncBody }) => api.put<{ sync: BaseSyncRow }>(`${root(ws)}/syncs/${source}`, body),
        onSuccess: refresh,
    });
}

export function useToggleBaseSync(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({
        mutationFn: ({ source, enabled }: { source: BaseSource; enabled: boolean }) => api.patch<{ sync: BaseSyncRow }>(`${root(ws)}/syncs/${source}`, { enabled }),
        onSettled: refresh,
    });
}

export function useRemoveBaseSync(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({ mutationFn: (source: BaseSource) => api.delete<unknown>(`${root(ws)}/syncs/${source}`), onSuccess: refresh });
}

export function useRetryBaseSync(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({ mutationFn: (source: BaseSource) => api.post<{ sync: BaseSyncRow }>(`${root(ws)}/syncs/${source}/retry`, {}), onSettled: refresh });
}

export function useRunBaseSync(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({ mutationFn: (source: BaseSource) => api.post<{ queued: boolean }>(`${root(ws)}/syncs/${source}/run`, {}), onSettled: refresh });
}
