import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { ActionPayload, ActionRunDetail, ActionRunsResponse, ActionsResponse, ActionTestResponse, AgentAction } from './actions';
import { agentKeys } from './api';

/* Acciones propias (0.22.0): `agent/actions…` (docs/diseno/acciones-revisor.md §3.4). */

export const actionKeys = {
    list: (ws: string) => [...agentKeys.all(ws), 'actions'] as const,
    runs: (ws: string, id: string) => [...agentKeys.all(ws), 'actions', id, 'runs'] as const,
    run: (ws: string, run: string) => [...agentKeys.all(ws), 'actions', 'run', run] as const,
};

/** La lista llega con sus topes (20 por espacio de trabajo si no los dice) y las variables del chat; si algo falta, queda vacío. */
function normalize(data: Partial<ActionsResponse> | null | undefined): ActionsResponse {
    const actions = Array.isArray(data?.actions) ? data.actions : [];
    return {
        actions,
        limits: { max: data?.limits?.max ?? 20, used: data?.limits?.used ?? actions.length },
        variables: Array.isArray(data?.variables) ? data.variables : [],
    };
}

export function useAgentActions(ws: string, enabled = true) {
    return useQuery({
        queryKey: actionKeys.list(ws),
        enabled,
        queryFn: async ({ signal }) => normalize(await api.get<Partial<ActionsResponse>>(`${wsPath(ws)}/agent/actions`, signal)),
    });
}

/** La acción que responde el hub al guardar (`{action}`; se acepta también sola). */
function unwrap(data: { action?: AgentAction } | AgentAction): AgentAction {
    return 'action' in data && data.action ? data.action : (data as AgentAction);
}

/** Lo que cambia una acción cambia la lista, lo que falta publicar y las herramientas de los procedimientos. */
export function useInvalidate(ws: string) {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: actionKeys.list(ws) });
        void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'config'] });
        void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'procedures'] });
    };
}

export function useSaveAction(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: async ({ id, payload }: { id?: string; payload: ActionPayload }) =>
            unwrap(id ? await api.put<{ action: AgentAction }>(`${wsPath(ws)}/agent/actions/${id}`, payload) : await api.post<{ action: AgentAction }>(`${wsPath(ws)}/agent/actions`, payload)),
        onSuccess: done,
    });
}

export function useDeleteAction(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: (id: string) => api.delete<unknown>(`${wsPath(ws)}/agent/actions/${id}`),
        onSuccess: done,
    });
}

/**
 * Probar con valores de ejemplo (las que cambian algo, si se pide, contra la URL de prueba). Se dice siempre a cuál llama (0.87.0):
 * sin decirlo, el hub usa la de prueba si la hay, y solo una prueba contra el sistema de verdad recupera la que estaba fallando.
 */
export function useTestAction(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, values, useTestUrl }: { id: string; values: Record<string, unknown>; useTestUrl: boolean }) =>
            api.post<ActionTestResponse>(`${wsPath(ws)}/agent/actions/${id}/test`, { values, use_test_url: useTestUrl }),
        // La prueba queda en la acción (y en su historial): la lista y el historial se vuelven a pedir.
        onSuccess: done,
    });
}

/** Activar (422 `untested` si la versión actual no pasó la prueba) o pausar. */
export function useActionStatus(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: async ({ id, to }: { id: string; to: 'activate' | 'pause' }) => unwrap(await api.post<{ action: AgentAction }>(`${wsPath(ws)}/agent/actions/${id}/${to}`)),
        onSuccess: done,
    });
}

/** El historial de una acción, de lo más nuevo a lo más viejo, por páginas. */
export function useActionRuns(ws: string, id: string | null) {
    return useInfiniteQuery({
        queryKey: actionKeys.runs(ws, id ?? ''),
        enabled: id !== null,
        initialPageParam: null as string | null,
        queryFn: async ({ pageParam, signal }) => {
            const page = await api.get<Partial<ActionRunsResponse>>(`${wsPath(ws)}/agent/actions/${id ?? ''}/runs${pageParam ? `?cursor=${encodeURIComponent(pageParam)}` : ''}`, signal);
            return { runs: Array.isArray(page.runs) ? page.runs : [], next_cursor: page.next_cursor ?? null };
        },
        getNextPageParam: (last) => last.next_cursor,
    });
}

/** El detalle de una ejecución, con lo que entró y salió (solo para quien gestiona la bandeja). */
export function useActionRun(ws: string, run: string | null) {
    return useQuery({
        queryKey: actionKeys.run(ws, run ?? ''),
        enabled: run !== null,
        queryFn: async ({ signal }) => {
            const data = await api.get<{ run?: ActionRunDetail } | ActionRunDetail>(`${wsPath(ws)}/agent/actions/runs/${run ?? ''}`, signal);
            return 'run' in data && data.run ? data.run : (data as ActionRunDetail);
        },
    });
}
