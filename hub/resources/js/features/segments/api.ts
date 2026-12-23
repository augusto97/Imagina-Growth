import { keepPreviousData, queryOptions, useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { Paginated } from '@/api/types';
import { api, apiRequest } from '@/lib/api';
import { pollInterval } from './computing';
import type { Group, LibraryResponse, PickerItem, Preview, SegmentContact, SegmentDetail, SegmentOptions, SegmentSummary } from './types';

export const segmentKeys = {
    all: (ws: string) => ['ws', ws, 'segments'] as const,
    one: (ws: string, id: string) => ['ws', ws, 'segments', id] as const,
    members: (ws: string, id: string, page: number) => ['ws', ws, 'segments', id, 'members', page] as const,
    options: (ws: string) => ['ws', ws, 'segments', 'options'] as const,
    library: (ws: string) => ['ws', ws, 'segments', 'library'] as const,
    preview: (ws: string, definition: string) => ['ws', ws, 'segments', 'preview', definition] as const,
    picker: (ws: string, kind: string, q: string, ids: string) => ['ws', ws, 'segments', 'picker', kind, q, ids] as const,
};

const base = (ws: string) => `${wsPath(ws)}/segments`;

export function segmentsQuery(ws: string) {
    return queryOptions({ queryKey: segmentKeys.all(ws), queryFn: async ({ signal }) => (await api.get<{ data: SegmentSummary[] }>(base(ws), signal)).data });
}

/**
 * La lista de grupos. Mientras alguno se calcula por primera vez se vuelve a pedir sola (0.61.0): antes se quedaba en
 * «Calculando…» hasta recargar la página aunque el cálculo ya hubiera terminado.
 */
export function useSegments(ws: string, options: { enabled?: boolean } = {}) {
    return useQuery({ ...segmentsQuery(ws), enabled: options.enabled ?? true, refetchInterval: (query) => pollInterval(query.state.data, Date.now()) });
}

/**
 * «Usar este grupo»: una campaña de una vez (se crea con el canal y el grupo como audiencia y sigue en el paso del
 * mensaje) o una automatización que arranca cuando alguien entra al grupo. Las dos quedan en borrador.
 */
export function useUseGroup(ws: string) {
    const qc = useQueryClient();
    return {
        campaign: useMutation({
            mutationFn: async ({ segmentId, name, channel }: { segmentId: string; name: string; channel: 'whatsapp' | 'email' }) => {
                const created = await api.post<{ id: string }>(`${wsPath(ws)}/campaigns`, { name, channel });
                await api.patch(`${wsPath(ws)}/campaigns/${encodeURIComponent(created.id)}`, {
                    audience: { segments_include: [segmentId], segments_exclude: [], all_contacts: false, rules_include: [], rules_exclude: [] },
                });
                return created;
            },
            onSuccess: () => void qc.invalidateQueries({ queryKey: ['ws', ws, 'campaigns'] }),
        }),
        flow: useMutation({
            mutationFn: async ({ segmentId, name }: { segmentId: string; name: string }) => {
                const created = await api.post<{ id: string }>(`${wsPath(ws)}/flows`, { name });
                await api.patch(`${wsPath(ws)}/flows/${encodeURIComponent(created.id)}`, { trigger: { type: 'segment', segment_id: segmentId, on: 'entered' } });
                return created;
            },
            onSuccess: () => void qc.invalidateQueries({ queryKey: ['ws', ws, 'flows'] }),
        }),
    };
}

export function useSegment(ws: string, id: string | undefined) {
    return useQuery({
        queryKey: segmentKeys.one(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<SegmentDetail>(`${base(ws)}/${encodeURIComponent(id ?? '')}`, signal),
        enabled: id !== undefined,
        // Mientras el primer cálculo está pendiente, se refresca solo (rápido al principio y después cada 30 s).
        refetchInterval: (query) => pollInterval(query.state.data ? [query.state.data] : [], Date.now()),
    });
}

/**
 * Las personas del grupo. `computedAt` es el último cálculo del grupo: cuando termina de calcularse (o se recalcula),
 * la lista se vuelve a pedir; antes se quedaba con «Nadie cumple todavía» aunque arriba dijera 95 personas.
 */
export function useSegmentMembers(ws: string, id: string, page: number, computedAt: string | null = null) {
    return useQuery({
        queryKey: [...segmentKeys.members(ws, id, page), computedAt],
        queryFn: ({ signal }) => api.get<Paginated<SegmentContact>>(`${base(ws)}/${encodeURIComponent(id)}/members?page=${page}`, signal),
        placeholderData: keepPreviousData,
    });
}

export function useSegmentOptions(ws: string) {
    return useQuery({ queryKey: segmentKeys.options(ws), queryFn: ({ signal }) => api.get<SegmentOptions>(`${base(ws)}/options`, signal), staleTime: 60_000 });
}

export function useLibrary(ws: string) {
    return useQuery({ queryKey: segmentKeys.library(ws), queryFn: ({ signal }) => api.get<LibraryResponse>(`${base(ws)}/library`, signal) });
}

const previewQuery = (ws: string, definition: Group | null) => ({
    queryKey: segmentKeys.preview(ws, definition ? JSON.stringify(definition) : ''),
    queryFn: ({ signal }: { signal: AbortSignal }) => apiRequest<Preview>(`${base(ws)}/preview`, { method: 'POST', body: { definition }, signal }),
});

/** De varias definiciones, cuáles ya se sabe que hoy no tienen a nadie (las ideas para empezar). Es la misma consulta de cada una. */
export function useNobodyIn(ws: string, definitions: Group[]): boolean[] {
    return useQueries({ queries: definitions.map((d) => ({ ...previewQuery(ws, d), retry: false, staleTime: 30_000 })) }).map((q) => q.data?.count === 0);
}

/** Vista previa en vivo: la clave es la definición serializada (llega ya con debounce). */
export function useSegmentPreview(ws: string, definition: Group | null) {
    return useQuery({
        ...previewQuery(ws, definition),
        enabled: definition !== null && definition.conditions.length > 0,
        placeholderData: keepPreviousData,
        retry: false,
        staleTime: 30_000,
    });
}

export function usePicker(ws: string, kind: 'products' | 'categories', q: string, ids: string[]) {
    const idKey = ids.join(',');
    return useQuery({
        queryKey: segmentKeys.picker(ws, kind, q, idKey),
        queryFn: async ({ signal }) => {
            const params = new URLSearchParams();
            if (q !== '') {
                params.set('q', q);
            }
            ids.forEach((id) => params.append('ids[]', id));
            return (await api.get<{ data: PickerItem[] }>(`${base(ws)}/options/${kind}?${params.toString()}`, signal)).data;
        },
        placeholderData: keepPreviousData,
        staleTime: 60_000,
    });
}

export interface SegmentInput {
    name: string;
    description?: string | null;
    folder?: string | null;
    definition?: Group;
    /** Quienes entran o salen por este cambio también arrancan las automatizaciones (0.84.0). */
    enter_now?: boolean;
}

/** Lo que haría guardar otras condiciones en un grupo que arranca automatizaciones encendidas (0.84.0). */
export interface SegmentChange {
    entering: number;
    leaving: number;
    flows: { id: string; name: string; on: 'entered' | 'exited' }[];
}

/** Cuántas de las que entran o salen arrancarían algo: si una automatización arranca al entrar, las que salen no cuentan. */
export function affected(change: SegmentChange): { entering: number; leaving: number } {
    const starts = (on: 'entered' | 'exited') => change.flows.some((f) => f.on === on);
    return { entering: starts('entered') ? change.entering : 0, leaving: starts('exited') ? change.leaving : 0 };
}

export function useSegmentChange(ws: string, id: string) {
    return useMutation({ mutationFn: (definition: Group) => api.post<SegmentChange>(`${base(ws)}/${encodeURIComponent(id)}/changes`, { definition }) });
}

export function useSaveSegment(ws: string, id?: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: SegmentInput) => (id ? api.patch<SegmentDetail>(`${base(ws)}/${encodeURIComponent(id)}`, data) : api.post<SegmentDetail>(base(ws), data)),
        onSuccess: (segment) => {
            void qc.invalidateQueries({ queryKey: segmentKeys.all(ws) });
            qc.setQueryData(segmentKeys.one(ws, segment.id), segment);
        },
    });
}

/** Dónde se usa un grupo (0.78.0): mientras se use, no se puede borrar. */
export interface SegmentUse {
    kind: 'campaign' | 'flow' | 'audience' | 'widget' | 'banner' | 'base' | 'booking_service' | 'segment';
    /** null cuando no tiene página propia (una audiencia, un aviso, la conexión con Imagina Base). */
    id: string | null;
    name: string;
}

export function useSegmentUsage(ws: string, id: string, enabled: boolean) {
    return useQuery({
        queryKey: [...segmentKeys.one(ws, id), 'usage'],
        queryFn: async ({ signal }) => (await api.get<{ data: SegmentUse[] }>(`${base(ws)}/${id}/usage`, signal)).data,
        enabled,
        staleTime: 0,
    });
}

/** La página donde se cambia: ahí se quita el grupo. */
export function segmentUsePath(ws: string, use: SegmentUse): string {
    const paths: Record<SegmentUse['kind'], string> = {
        campaign: `campanas/${use.id ?? ''}`,
        flow: `flujos/${use.id ?? ''}`,
        audience: 'medicion?tab=audiencias',
        widget: `en-el-sitio/${use.id ?? ''}`,
        banner: 'en-el-sitio/banners',
        base: 'integraciones/imagina-base',
        booking_service: 'agenda?pestana=servicios',
        segment: `segmentos/${use.id ?? ''}/editar`,
    };
    return `/w/${ws}/${paths[use.kind]}`;
}

export function useSegmentAction(ws: string, id: string) {
    const qc = useQueryClient();
    const refresh = () => {
        void qc.invalidateQueries({ queryKey: segmentKeys.all(ws) });
    };
    return {
        recompute: useMutation({ mutationFn: () => api.post<{ queued: boolean }>(`${base(ws)}/${encodeURIComponent(id)}/recompute`), onSuccess: refresh }),
        snapshot: useMutation({ mutationFn: (name: string) => api.post<SegmentSummary>(`${base(ws)}/${encodeURIComponent(id)}/snapshot`, { name }), onSuccess: refresh }),
        remove: useMutation({ mutationFn: () => api.delete<{ ok: boolean }>(`${base(ws)}/${encodeURIComponent(id)}`), onSuccess: refresh }),
    };
}

/**
 * Quitar personas de un grupo fijo (0.33.0, K15) y volver a ponerlas («Deshacer») con el mismo `POST contacts/group` de
 * la lista de Clientes.
 */
export function useStaticMembers(ws: string, id: string) {
    const qc = useQueryClient();
    const refresh = () => void qc.invalidateQueries({ queryKey: segmentKeys.all(ws) });
    return {
        remove: useMutation({
            mutationFn: (contactIds: string[]) => api.post<{ removed: number; segment: SegmentSummary }>(`${base(ws)}/${encodeURIComponent(id)}/members/remove`, { contact_ids: contactIds }),
            onSuccess: refresh,
        }),
        restore: useMutation({
            mutationFn: (contactIds: string[]) => api.post<{ added: number }>(`${wsPath(ws)}/contacts/group`, { ids: contactIds, segment_id: id }),
            onSuccess: refresh,
        }),
    };
}

export function useCreateStatic(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: { name: string; folder?: string | null; values: string[] }) =>
            api.post<{ segment: SegmentSummary; matched: number; unmatched: number }>(`${base(ws)}/static`, data),
        onSuccess: () => void qc.invalidateQueries({ queryKey: segmentKeys.all(ws) }),
    });
}

export function useFromTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: { key: string; name?: string; params: Record<string, string[]> }) =>
            api.post<SegmentDetail>(`${base(ws)}/library/${data.key}`, { name: data.name, params: data.params }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: segmentKeys.all(ws) }),
    });
}

export function exportUrl(ws: string, id: string): string {
    return `${base(ws)}/${encodeURIComponent(id)}/export`;
}

/** «Descríbelo con tus palabras» (0.33.0, K15): el nombre y el árbol que armó la IA, para revisarlos; no guarda nada. */
export interface DescribedGroup {
    name: string;
    definition: Group;
    /** Lo que pidió y no se pudo armar con las condiciones que hay. */
    left_out: string[];
}

export function useDescribeGroup(ws: string) {
    return useMutation({
        mutationFn: (text: string) => api.post<DescribedGroup>(`${wsPath(ws)}/copilot/segments`, { text }),
    });
}
