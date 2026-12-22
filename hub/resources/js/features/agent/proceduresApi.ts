import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { agentKeys } from './api';
import type { AgentProcedure, ConfigResponse, DraftSummary, InstructionIssue, ProcedureInput, ProceduresResponse, ProcedureTemplate } from './procedures';

/* Procedimientos y borrador que se publica (0.17.0): `agent/procedures…`, `agent/config…` y `agent/instructions/review`. */

export const procedureKeys = {
    list: (ws: string) => [...agentKeys.all(ws), 'procedures'] as const,
    templates: (ws: string) => [...agentKeys.all(ws), 'procedures', 'templates'] as const,
    suggestions: (ws: string) => [...agentKeys.all(ws), 'procedures', 'suggestions'] as const,
    config: (ws: string) => [...agentKeys.all(ws), 'config'] as const,
};

export function useProcedures(ws: string, enabled = true) {
    return useQuery({
        queryKey: procedureKeys.list(ws),
        enabled,
        queryFn: ({ signal }) => api.get<ProceduresResponse>(`${wsPath(ws)}/agent/procedures`, signal),
        // Mientras la IA revisa los chats, se vuelve a pedir: las propuestas llegan solas a «Por revisar».
        refetchInterval: (q) => (q.state.data?.suggesting ? 5000 : false),
    });
}

export function useProcedureTemplates(ws: string, enabled: boolean) {
    return useQuery({
        queryKey: procedureKeys.templates(ws),
        enabled,
        queryFn: ({ signal }) => api.get<{ templates: ProcedureTemplate[] }>(`${wsPath(ws)}/agent/procedures/templates`, signal),
    });
}

export function useProcedureSuggestions(ws: string, enabled = true) {
    return useQuery({
        queryKey: procedureKeys.suggestions(ws),
        enabled,
        queryFn: ({ signal }) =>
            api.get<{ suggestions: AgentProcedure[]; suggesting: boolean; suggest_result: ProceduresResponse['suggest_result'] }>(`${wsPath(ws)}/agent/procedures/suggestions`, signal),
        refetchInterval: (q) => (q.state.data?.suggesting ? 5000 : false),
    });
}

/** Todo lo que cambia un procedimiento cambia la lista, lo que falta publicar y lo que espera en «Por revisar». */
function useInvalidate(ws: string) {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: procedureKeys.list(ws) });
        void qc.invalidateQueries({ queryKey: procedureKeys.config(ws) });
        void qc.invalidateQueries({ queryKey: agentKeys.settings(ws) });
    };
}

export function useSaveProcedure(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        // `seen` (0.77.0): de cuándo es el que se abrió; si otra persona lo cambió después, el hub lo dice en lugar de pisarlo.
        mutationFn: ({ id, input, seen }: { id?: string; input: ProcedureInput; seen?: string | null }) =>
            id ? api.put<{ procedure: AgentProcedure }>(`${wsPath(ws)}/agent/procedures/${id}`, seen ? { ...input, seen } : input) : api.post<{ procedure: AgentProcedure }>(`${wsPath(ws)}/agent/procedures`, input),
        onSuccess: done,
    });
}

export function useProcedureFromTemplate(ws: string) {
    const qc = useQueryClient();
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: (template: string) => api.post<{ procedure: AgentProcedure }>(`${wsPath(ws)}/agent/procedures/from-template`, { template }),
        onSuccess: () => {
            done();
            void qc.invalidateQueries({ queryKey: procedureKeys.templates(ws) });
        },
    });
}

export function useProcedureStatus(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, status }: { id: string; status: 'active' | 'off' }) => api.post<{ procedure: AgentProcedure }>(`${wsPath(ws)}/agent/procedures/${id}/status`, { status }),
        onSuccess: done,
    });
}

export function useDeleteProcedure(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: (id: string) => api.delete<{ procedure: AgentProcedure | null }>(`${wsPath(ws)}/agent/procedures/${id}`),
        onSuccess: done,
    });
}

export function useRestoreProcedure(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: (id: string) => api.post<{ procedure: AgentProcedure }>(`${wsPath(ws)}/agent/procedures/${id}/restore`),
        onSuccess: done,
    });
}

/** Aprobar una propuesta de la IA (con lo que le cambiaste): se publica en el momento. */
export function useAcceptProcedure(ws: string) {
    const qc = useQueryClient();
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, input, activate }: { id: string; input: Partial<ProcedureInput>; activate: boolean }) =>
            api.post<{ procedure: AgentProcedure }>(`${wsPath(ws)}/agent/procedures/${id}/accept`, { ...input, activate }),
        onSuccess: () => {
            done();
            void qc.invalidateQueries({ queryKey: procedureKeys.suggestions(ws) });
        },
    });
}

export function useDismissProcedure(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ ok: boolean }>(`${wsPath(ws)}/agent/procedures/${id}/dismiss`),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: procedureKeys.suggestions(ws) });
            void qc.invalidateQueries({ queryKey: procedureKeys.list(ws) });
        },
    });
}

/** «Sugerir procedimientos desde mis chats»: en cola; las propuestas llegan a «Por revisar». */
export function useSuggestProcedures(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ queued: boolean }>(`${wsPath(ws)}/agent/procedures/suggest`),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: procedureKeys.list(ws) });
            void qc.invalidateQueries({ queryKey: procedureKeys.suggestions(ws) });
        },
    });
}

/** «Convertir en procedimiento» desde un chat de la bandeja. */
export function useProcedureFromChat(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (conversation: string) => api.post<{ procedure: AgentProcedure }>(`${wsPath(ws)}/agent/procedures/from-chat`, { conversation }),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: procedureKeys.suggestions(ws) });
            void qc.invalidateQueries({ queryKey: procedureKeys.list(ws) });
        },
    });
}

/* ---- Borrador y publicar ---- */

export function useAgentConfig(ws: string, enabled = true) {
    return useQuery({ queryKey: procedureKeys.config(ws), enabled, queryFn: ({ signal }) => api.get<ConfigResponse>(`${wsPath(ws)}/agent/config`, signal) });
}

/** «Publicar» y «Descartar cambios» cambian todo lo que se lee del agente: se vuelve a pedir todo. */
export function usePublishConfig(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ version: { id: string; number: number; published_at: string; changes: number }; draft: DraftSummary }>(`${wsPath(ws)}/agent/config/publish`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

export function useDiscardConfig(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ discarded: number; draft: DraftSummary }>(`${wsPath(ws)}/agent/config/discard`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

/** «Revisar» las instrucciones del borrador: lo que choca o está roto en cada sección y cómo arreglarlo. */
export function useReviewInstructions(ws: string) {
    return useMutation({
        mutationFn: () => api.post<{ sections: { key: string; title: string; issues: InstructionIssue[] }[] }>(`${wsPath(ws)}/agent/instructions/review`),
    });
}
