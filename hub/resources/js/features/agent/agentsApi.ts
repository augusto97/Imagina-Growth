import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { normalizeAgent, normalizeAgents, normalizeConditions, type AgentDetailResponse, type AgentRow, type AgentsResponse, type AgentUpdatePayload, type RoutingRule, type SimulateInput, type SimulateResult } from './agents';
import { agentKeys } from './api';

/* Varios agentes por función (0.23.0, docs/diseno/varios-agentes.md §3.7): `agent/agents…` y `agent/routing…`. */

export const agentsKeys = {
    list: (ws: string, view: 'draft' | 'published') => [...agentKeys.all(ws), 'agents', view] as const,
    detail: (ws: string, key: string) => [...agentKeys.all(ws), 'agents', 'detail', key] as const,
    all: (ws: string) => [...agentKeys.all(ws), 'agents'] as const,
};

/**
 * Los agentes, las reglas, el tope del plan, las plantillas, los temas y las cuentas. El estudio lee el borrador;
 * «Desempeño» y la bandeja, lo publicado. La respuesta llega siempre en su forma (`normalizeAgents`): un hub sin la
 * 0.23.0 se ve como «sin agentes».
 */
export function useAgents(ws: string, view: 'draft' | 'published' = 'draft', enabled = true) {
    return useQuery({
        queryKey: agentsKeys.list(ws, view),
        enabled,
        queryFn: async ({ signal }) => normalizeAgents(await api.get<unknown>(`${wsPath(ws)}/agent/agents?view=${view}`, signal)),
        staleTime: 30_000,
    });
}

/**
 * Las personas del equipo con la bandeja, para «Quién de tu equipo recibe sus chats». Es la misma consulta (y la misma
 * clave de caché) que `useInboxAgents` de la bandeja, sin importar la bandeja: así el estudio no carga sus textos.
 */
export function useTeamForHandoff(ws: string) {
    return useQuery({
        queryKey: ['ws', ws, 'inbox', 'agents'] as const,
        queryFn: ({ signal }) => api.get<{ data: { id: string; name: string; online: boolean }[] }>(`${wsPath(ws)}/inbox/agents`, signal),
        staleTime: 60_000,
    });
}

/** Un agente con lo que rige de cada parte (lo suyo o lo del principal), del borrador. */
export function useAgent(ws: string, key: string | null) {
    return useQuery({
        queryKey: agentsKeys.detail(ws, key ?? ''),
        enabled: key !== null && key !== '',
        queryFn: async ({ signal }): Promise<AgentDetailResponse | null> => {
            const data = await api.get<{ agent?: unknown; effective?: unknown } | null>(`${wsPath(ws)}/agent/agents/${key ?? ''}?view=draft`, signal);
            const agent = normalizeAgent(data?.agent);
            if (!agent) return null;
            const effective = data?.effective && typeof data.effective === 'object' ? (data.effective as AgentDetailResponse['effective']) : {};
            return { agent, effective };
        },
    });
}

/** Todo lo que cambia un agente o una regla cambia la lista, lo que falta publicar y el resumen del borrador. */
function useInvalidate(ws: string) {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: agentsKeys.all(ws) });
        void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'config'] });
        void qc.invalidateQueries({ queryKey: agentKeys.settings(ws) });
    };
}

export function useCreateAgent(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: (input: { template: string; name?: string }) => api.post<{ agent?: AgentRow | null } | null>(`${wsPath(ws)}/agent/agents`, input),
        onSuccess: done,
    });
}

export function useUpdateAgent(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ key, input, base, overwrite }: { key: string; input: AgentUpdatePayload; base?: Record<string, unknown>; overwrite?: boolean }) =>
            api.put<{ agent?: unknown } | null>(`${wsPath(ws)}/agent/agents/${key}`, { ...input, ...(base ? { base } : {}), ...(overwrite ? { overwrite: true } : {}) }),
        onSuccess: done,
    });
}

export function useDeleteAgent(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: (key: string) => api.delete(`${wsPath(ws)}/agent/agents/${key}`),
        onSuccess: done,
    });
}

/** Pausar o reanudar: al instante, fuera del borrador. */
export function useAgentStatus(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ key, action }: { key: string; action: 'pause' | 'resume' }) => api.post<{ agent?: AgentRow }>(`${wsPath(ws)}/agent/agents/${key}/${action}`),
        onSuccess: done,
    });
}

export function useReorderAgents(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: (keys: string[]) => api.put(`${wsPath(ws)}/agent/agents/order`, { keys }),
        onSuccess: done,
    });
}

/** Las reglas se guardan enteras (en orden) en cada cambio: subir, bajar, editar o borrar una. */
export function useSaveRouting(ws: string) {
    const qc = useQueryClient();
    const done = useInvalidate(ws);
    return useMutation({
        // `base` (0.77.0): si otra persona cambió las reglas entre tanto, el hub lo dice en lugar de pisarlas.
        mutationFn: async ({ rules, base }: { rules: RoutingRule[]; base: RoutingRule[] }) => {
            const res = await api.put<{ routing?: unknown } | null>(`${wsPath(ws)}/agent/routing`, { rules, base });
            return Array.isArray(res?.routing)
                ? (res.routing as { agent: string; conditions: unknown }[]).map((r) => ({ agent: r.agent, conditions: normalizeConditions(r.conditions) }))
                : rules;
        },
        onSuccess: (routing) => {
            // Lo guardado se ve de una vez: el siguiente cambio parte de aquí y no de lo que había antes.
            qc.setQueryData<AgentsResponse>(agentsKeys.list(ws, 'draft'), (prev) => (prev ? { ...prev, routing } : prev));
            done();
        },
    });
}

/** «Probar una situación»: qué agente lo atendería y por qué regla (con el borrador). */
export function useSimulateRouting(ws: string) {
    return useMutation({
        mutationFn: async (input: SimulateInput): Promise<SimulateResult> => {
            const r = await api.post<Partial<SimulateResult> | null>(`${wsPath(ws)}/agent/routing/simulate`, { view: 'draft', ...input });
            return {
                agent: typeof r?.agent === 'string' ? r.agent : 'main',
                rule: typeof r?.rule === 'number' ? r.rule : null,
                topic: typeof r?.topic === 'string' ? r.topic : null,
                confidence: typeof r?.confidence === 'number' ? r.confidence : null,
                why: typeof r?.why === 'string' ? r.why : null,
            };
        },
    });
}
