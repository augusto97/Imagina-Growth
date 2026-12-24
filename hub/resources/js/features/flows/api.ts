import { keepPreviousData, queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { isStale } from './entryRules';
import type { AlreadyPage, FlowAnalytics, FlowDetail, FlowEntry, FlowHealth, FlowListMeta, FlowOptions, FlowRunRow, FlowSummary, Graph, LibraryFlow, LibraryFlowPreview, LibraryMeta, SuggestionDecision, SuggestionDetail, SuggestionOverview, SuggestionStatus, TestResult, Trigger } from './types';

export const flowKeys = {
    all: (ws: string) => ['ws', ws, 'flows'] as const,
    one: (ws: string, id: string) => ['ws', ws, 'flows', id] as const,
    options: (ws: string) => ['ws', ws, 'flows', 'options'] as const,
    library: (ws: string) => ['ws', ws, 'flows', 'library'] as const,
    libraryPreview: (ws: string, key: string, discount: number | null) => ['ws', ws, 'flows', 'library', key, discount] as const,
    analytics: (ws: string, id: string, days: number) => ['ws', ws, 'flows', id, 'analytics', days] as const,
    runs: (ws: string, id: string, status: string, page: number) => ['ws', ws, 'flows', id, 'runs', status, page] as const,
    already: (ws: string, id: string, page: number) => ['ws', ws, 'flows', id, 'already', page] as const,
    suggestions: (ws: string) => ['ws', ws, 'flows', 'suggestions'] as const,
    suggestion: (ws: string, id: string) => ['ws', ws, 'flows', 'suggestions', id] as const,
};

const base = (ws: string) => `${wsPath(ws)}/flows`;

export function flowsQuery(ws: string) {
    return queryOptions({
        queryKey: flowKeys.all(ws),
        queryFn: ({ signal }) => api.get<{ data: FlowSummary[]; archived_count: number; meta?: FlowListMeta }>(base(ws), signal),
    });
}

export function useFlows(ws: string) {
    return useQuery(flowsQuery(ws));
}

export function useFlow(ws: string, id: string | undefined) {
    return useQuery({
        queryKey: flowKeys.one(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<FlowDetail>(`${base(ws)}/${encodeURIComponent(id ?? '')}`, signal),
        enabled: id !== undefined,
    });
}

export function useFlowOptions(ws: string) {
    return useQuery({ queryKey: flowKeys.options(ws), queryFn: ({ signal }) => api.get<FlowOptions>(`${base(ws)}/options`, signal), staleTime: 60_000 });
}

export function useFlowLibrary(ws: string) {
    return useQuery({
        queryKey: flowKeys.library(ws),
        queryFn: async ({ signal }) => {
            const res = await api.get<{ data: LibraryFlow[]; meta: LibraryMeta }>(`${base(ws)}/library`, signal);
            return { flows: res.data, whatsappConnected: res.meta.whatsapp_connected, meta: res.meta };
        },
        staleTime: 30_000,
    });
}

/** El recorrido y los mensajes de un flujo listo antes de crearlo; con `discount`, con otro porcentaje (0: sin descuento). */
export function useLibraryFlowPreview(ws: string, key: string, discount: number | null) {
    return useQuery({
        queryKey: flowKeys.libraryPreview(ws, key, discount),
        queryFn: ({ signal }) => api.get<LibraryFlowPreview>(`${base(ws)}/library/${encodeURIComponent(key)}${discount === null ? '' : `?discount=${discount}`}`, signal),
        staleTime: 5 * 60_000,
        // Mientras llega con el descuento nuevo, sigue a la vista el anterior.
        placeholderData: keepPreviousData,
    });
}

export function useFlowAnalytics(ws: string, id: string, days: number, enabled: boolean) {
    return useQuery({
        queryKey: flowKeys.analytics(ws, id, days),
        queryFn: ({ signal }) => api.get<FlowAnalytics>(`${base(ws)}/${encodeURIComponent(id)}/analytics?days=${days}`, signal),
        enabled,
        placeholderData: keepPreviousData,
    });
}

export function useFlowRuns(ws: string, id: string, status: string, page: number, enabled: boolean) {
    return useQuery({
        queryKey: flowKeys.runs(ws, id, status, page),
        queryFn: ({ signal }) =>
            api.get<{ data: FlowRunRow[]; meta: { total: number; page: number; last_page: number } }>(
                `${base(ws)}/${encodeURIComponent(id)}/runs?status=${status}&page=${page}`,
                signal,
            ),
        enabled,
        placeholderData: keepPreviousData,
    });
}

/** Los que ya están así antes de prenderla (0.93.0, «Cuando algo no pasa»), de a 25. Se piden al abrirlos y cada vez de nuevo. */
export function useFlowAlready(ws: string, id: string, page: number, enabled: boolean) {
    return useQuery({
        queryKey: flowKeys.already(ws, id, page),
        queryFn: ({ signal }) => api.get<AlreadyPage>(`${base(ws)}/${encodeURIComponent(id)}/already?page=${page}`, signal),
        enabled,
        gcTime: 0,
        placeholderData: keepPreviousData,
    });
}

/** Invalida la lista y deja el detalle nuevo en la caché. */
function useFlowMutation<V>(ws: string, fn: (vars: V) => Promise<FlowDetail>) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: fn,
        onSuccess: (flow) => {
            qc.setQueryData(flowKeys.one(ws, flow.id), flow);
            void qc.invalidateQueries({ queryKey: flowKeys.all(ws), exact: true });
            void qc.invalidateQueries({ queryKey: flowKeys.library(ws) });
            void qc.invalidateQueries({ queryKey: [...flowKeys.all(ws), 'archived'] });
            // Guardar, publicar o pausar cambia si la mejora de la semana se puede aplicar (0.89.0).
            void qc.invalidateQueries({ queryKey: flowKeys.suggestions(ws) });
        },
    });
}

export function useCreateFlow(ws: string) {
    return useFlowMutation(ws, (vars: { name: string; description?: string | null }) => api.post<FlowDetail>(base(ws), vars));
}

export interface FlowPatch {
    name?: string;
    description?: string | null;
    trigger?: unknown;
    goal?: unknown;
    reentry_policy?: unknown;
    exclusions?: string[];
    holdout_pct?: number;
    graph?: Graph;
    /** La huella de lo que se abrió (0.78.0): si ya cambió, el hub no guarda y la pantalla pregunta. */
    base_revision?: string;
}

export function useUpdateFlow(ws: string, id: string) {
    return useFlowMutation(ws, (patch: FlowPatch) => api.patch<FlowDetail>(`${base(ws)}/${encodeURIComponent(id)}`, patch));
}

export function usePublishFlow(ws: string, id: string) {
    return useFlowMutation(ws, (vars: { migrate?: boolean; activate?: boolean; waiting?: 'finish'; only_new?: boolean; base_revision?: string }) => api.post<FlowDetail>(`${base(ws)}/${encodeURIComponent(id)}/publish`, vars));
}

export function useFlowStatus(ws: string, id: string) {
    return useFlowMutation(ws, ({ action, ...choice }: { action: 'activate' | 'pause' | 'archive' | 'unarchive'; waiting?: 'finish'; only_new?: boolean }) =>
        api.post<FlowDetail>(`${base(ws)}/${encodeURIComponent(id)}/${action}`, ...(Object.keys(choice).length > 0 ? [choice] : [])),
    );
}

/** La automatización como está ahora, para «Ver lo que hay ahora» (0.78.0). */
export function fetchFlow(ws: string, id: string) {
    return api.get<FlowDetail>(`${base(ws)}/${encodeURIComponent(id)}`);
}

/** Lo que hay que decir antes de activarla o de publicar un umbral nuevo (0.78.0). */
export function fetchFlowEntry(ws: string, id: string) {
    return api.get<FlowEntry>(`${base(ws)}/${encodeURIComponent(id)}/entry`);
}

/** Lo mismo para «Revisar y activar» (0.84.0): lo que se guardó por última vez decide a quién le escribiría. */
export function useFlowEntry(ws: string, id: string, revision: string) {
    return useQuery({
        queryKey: [...flowKeys.one(ws, id), 'entry', revision] as const,
        queryFn: () => fetchFlowEntry(ws, id).then((entry) => ({ ...entry, stale: isStale(entry) })),
        staleTime: 0,
        gcTime: 0,
    });
}

/** Lo que le falta a lo que se está editando, sin guardarlo (0.84.0): los avisos del constructor quedan al día. */
export function useFlowCheck(ws: string, id: string, draft: { trigger: Trigger; graph: Graph } | null) {
    return useQuery({
        queryKey: ['ws', ws, 'flow-check', id, draft] as const,
        queryFn: () => api.post<{ issues: Record<string, string[]>; waits_for_meta: boolean }>(`${base(ws)}/${encodeURIComponent(id)}/check`, draft),
        enabled: draft !== null,
        placeholderData: keepPreviousData,
        staleTime: 60_000,
        gcTime: 60_000,
        retry: false,
    });
}

/** 0.67.0: «Regenerar la URL» del webhook de entrada; la de antes deja de servir. */
export function useRotateFlowWebhook(ws: string, id: string) {
    return useFlowMutation(ws, () => api.post<FlowDetail>(`${base(ws)}/${encodeURIComponent(id)}/webhook-token`));
}

/** «Es normal» (0.89.0): no se vuelve a avisar de esta pausa, tampoco en las que esperan lo mismo, hasta que entre alguien. */
export function useAcceptHealth(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ accepted: number; health: FlowHealth | null }>(`${base(ws)}/${encodeURIComponent(id)}/health/accept`),
        onSuccess: ({ health }) => {
            qc.setQueryData<FlowDetail>(flowKeys.one(ws, id), (flow) => flow && { ...flow, health });
            qc.setQueryData<{ data: FlowSummary[]; archived_count: number }>(flowKeys.all(ws), (list) => list && { ...list, data: list.data.map((f) => (f.id === id ? { ...f, health } : f)) });
            void qc.invalidateQueries({ queryKey: flowKeys.all(ws), exact: true });
        },
    });
}

/** La mejora de la semana y cómo van las demás (0.89.0). Solo la pide quien puede aplicarla. */
export function useFlowSuggestions(ws: string, enabled: boolean) {
    return useQuery({ queryKey: flowKeys.suggestions(ws), queryFn: ({ signal }) => api.get<SuggestionOverview>(`${base(ws)}/suggestion`, signal), enabled, staleTime: 60_000 });
}

/** Su antes y después, siempre recién leído: mientras tanto alguien pudo cambiar la automatización. */
export function useSuggestionDetail(ws: string, id: string) {
    return useQuery({ queryKey: flowKeys.suggestion(ws, id), queryFn: ({ signal }) => api.get<SuggestionDetail>(`${base(ws)}/suggestions/${encodeURIComponent(id)}`, signal), staleTime: 0, gcTime: 0 });
}

interface SuggestionChoice {
    id: string;
    flowId: string;
    decision: SuggestionDecision;
}

/** Decidir sobre una mejora. `done` va antes de quitarla de la pantalla: quien la mostraba deja de existir. */
export function useDecideSuggestion(ws: string, { done, failed }: { done: (status: SuggestionStatus, choice: SuggestionChoice) => void; failed: (error: unknown) => void }) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, decision }: SuggestionChoice) => api.post<{ status: SuggestionStatus } & SuggestionOverview>(`${base(ws)}/suggestions/${encodeURIComponent(id)}/${decision}`),
        onSuccess: ({ status, suggestion, notes }, choice) => {
            done(status, choice);
            qc.setQueryData<SuggestionOverview>(flowKeys.suggestions(ws), { suggestion, notes });
            void qc.invalidateQueries({ queryKey: flowKeys.all(ws), exact: true });
            // La automatización que se abra después no muestra primero la de antes; la que está abierta se pone al día.
            qc.removeQueries({ queryKey: flowKeys.one(ws, choice.flowId), type: 'inactive' });
            void qc.invalidateQueries({ queryKey: flowKeys.one(ws, choice.flowId) });
        },
        onError: (error) => {
            failed(error);
            // Casi siempre es que ya no se puede: se lee otra vez para decir por qué.
            void qc.invalidateQueries({ queryKey: flowKeys.suggestions(ws) });
        },
    });
}

export function useRestoreVersion(ws: string, id: string) {
    return useFlowMutation(ws, (versionId: string) => api.post<FlowDetail>(`${base(ws)}/${encodeURIComponent(id)}/restore/${encodeURIComponent(versionId)}`));
}

export function useCreateFromLibrary(ws: string) {
    return useFlowMutation(ws, ({ key, ...vars }: { key: string; activate: boolean; discount?: number }) => api.post<FlowDetail>(`${base(ws)}/library/${encodeURIComponent(key)}`, vars));
}

/** Las archivadas (0.81.0), al abrir la lista. */
export function useArchivedFlows(ws: string, enabled: boolean) {
    return useQuery({
        queryKey: [...flowKeys.all(ws), 'archived'] as const,
        queryFn: ({ signal }) => api.get<{ data: FlowSummary[] }>(`${base(ws)}/archived`, signal),
        enabled,
    });
}

/** «Duplicar» (0.81.0): una copia en borrador, apagada. */
export function useDuplicateFlow(ws: string) {
    return useFlowMutation(ws, (id: string) => api.post<FlowDetail>(`${base(ws)}/${encodeURIComponent(id)}/duplicate`));
}

export function useDeleteFlow(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete<{ deleted: boolean; archived?: boolean }>(`${base(ws)}/${encodeURIComponent(id)}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: flowKeys.all(ws) }),
    });
}

export function useTestFlow(ws: string, id: string) {
    return useMutation({
        mutationFn: (vars: { contact_id?: string | null; phone?: string | null }) => api.post<TestResult>(`${base(ws)}/${encodeURIComponent(id)}/test`, vars),
    });
}
