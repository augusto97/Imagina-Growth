import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { agentKeys } from './api';
import type { DraftSummary } from './procedures';
import {
    type ExperienceResponse,
    type QualityResponse,
    type QualitySettings,
    type ReviewAction,
    type RunDetail,
    type RunTarget,
    type TestCase,
    type TestCaseInput,
    type TestRun,
    type TestsResponse,
    type VersionDetail,
    type VersionsResponse,
    runActive,
} from './quality';

/*
 * Calidad medible (0.18.0): historial (`agent/config/versions…`), casos de prueba (`agent/tests…`), la nota de los chats y
 * los temas (`agent/quality…`). Todo cuelga de `agentKeys.all`: publicar o volver a una versión lo vuelve a pedir.
 */

export const qualityKeys = {
    versions: (ws: string) => [...agentKeys.all(ws), 'versions'] as const,
    version: (ws: string, id: string) => [...agentKeys.all(ws), 'versions', id] as const,
    tests: (ws: string) => [...agentKeys.all(ws), 'tests'] as const,
    run: (ws: string, id: string) => [...agentKeys.all(ws), 'tests', 'run', id] as const,
    quality: (ws: string, days: number) => [...agentKeys.all(ws), 'quality', days] as const,
    trends: (ws: string) => [...agentKeys.all(ws), 'quality', 'trends'] as const,
    experience: (ws: string) => [...agentKeys.all(ws), 'quality', 'review'] as const,
};

/* ---- Historial ---- */

export function useVersions(ws: string, enabled = true) {
    return useQuery({ queryKey: qualityKeys.versions(ws), enabled, queryFn: ({ signal }) => api.get<VersionsResponse>(`${wsPath(ws)}/agent/config/versions`, signal) });
}

export function useVersion(ws: string, id: string | null) {
    return useQuery({
        queryKey: qualityKeys.version(ws, id ?? ''),
        enabled: id !== null,
        queryFn: ({ signal }) => api.get<VersionDetail>(`${wsPath(ws)}/agent/config/versions/${id ?? ''}`, signal),
    });
}

/** «Volver a esta versión»: la deja en el borrador (para probarla y publicarla). */
export function useRestoreVersion(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ pending: number; number: number; draft: DraftSummary }>(`${wsPath(ws)}/agent/config/versions/${id}/restore`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

/** «Deshacer» la publicación recién hecha. */
export function useUndoVersion(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ version: { id: string; number: number }; draft: DraftSummary }>(`${wsPath(ws)}/agent/config/versions/${id}/undo`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

/* ---- Casos de prueba ---- */

export function useTests(ws: string, enabled = true) {
    return useQuery({
        queryKey: qualityKeys.tests(ws),
        enabled,
        queryFn: ({ signal }) => api.get<TestsResponse>(`${wsPath(ws)}/agent/tests`, signal),
        // Mientras corre una prueba o la IA sugiere casos, se vuelve a preguntar.
        refetchInterval: (q) => (q.state.data && (runActive(q.state.data.last_run) || q.state.data.suggesting) ? 3000 : false),
    });
}

export function useTestRun(ws: string, id: string | null) {
    return useQuery({
        queryKey: qualityKeys.run(ws, id ?? ''),
        enabled: id !== null,
        queryFn: ({ signal }) => api.get<RunDetail>(`${wsPath(ws)}/agent/tests/runs/${id ?? ''}`, signal),
        refetchInterval: (q) => (q.state.data && runActive(q.state.data.run) ? 2500 : false),
    });
}

function useTestsMutation<TVars, TRes>(ws: string, fn: (vars: TVars) => Promise<TRes>) {
    const qc = useQueryClient();
    return useMutation({ mutationFn: fn, onSuccess: () => void qc.invalidateQueries({ queryKey: qualityKeys.tests(ws) }) });
}

export function useSaveTestCase(ws: string) {
    return useTestsMutation(ws, ({ id, input }: { id?: string; input: TestCaseInput }) =>
        id ? api.put<{ case: TestCase }>(`${wsPath(ws)}/agent/tests/${id}`, input) : api.post<{ case: TestCase }>(`${wsPath(ws)}/agent/tests`, input),
    );
}

export function useDeleteTestCase(ws: string) {
    return useTestsMutation(ws, (id: string) => api.delete<{ deleted: boolean }>(`${wsPath(ws)}/agent/tests/${id}`));
}

export function useAcceptTestCase(ws: string) {
    return useTestsMutation(ws, (id: string) => api.post<{ case: TestCase }>(`${wsPath(ws)}/agent/tests/${id}/accept`));
}

export function useDismissTestCase(ws: string) {
    return useTestsMutation(ws, (id: string) => api.post<{ deleted: boolean }>(`${wsPath(ws)}/agent/tests/${id}/dismiss`));
}

export function useSuggestTestCases(ws: string) {
    return useTestsMutation(ws, () => api.post<{ queued: boolean }>(`${wsPath(ws)}/agent/tests/suggest`));
}

export function useRunTests(ws: string) {
    return useTestsMutation(ws, (vars: { target: RunTarget; cases?: string[]; purpose?: 'manual' | 'before_publish' }) =>
        api.post<{ run: TestRun }>(`${wsPath(ws)}/agent/tests/run`, vars),
    );
}

/** «Guardar como caso de prueba» desde un chat o un turno: el borrador sin guardar. */
export function useDraftTestFromChat(ws: string) {
    return useMutation({
        mutationFn: (vars: { conversation?: string; turn?: string; message?: string }) =>
            api.post<{ draft: Pick<TestCaseInput, 'name' | 'messages' | 'situation' | 'criteria'> & { origin: 'chat'; conversation: string } }>(
                `${wsPath(ws)}/agent/tests/draft-from-chat`,
                vars,
            ),
    });
}

/** «Calificar mis chats» y «Probar siempre antes de publicar» (se guardan al instante). */
export function useQualitySettings(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (patch: Partial<QualitySettings>) => api.put<{ settings: QualitySettings }>(`${wsPath(ws)}/agent/quality/settings`, patch),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

/* ---- La nota de los chats, los temas y «Experiencia» ---- */

/** «Desempeño»; con varios agentes (0.23.0), `agent` filtra por uno (`main` = el principal; null = todos). */
export function useQuality(ws: string, days: 7 | 30 | 90, agent: string | null = null) {
    return useQuery({
        queryKey: agent === null ? qualityKeys.quality(ws, days) : [...qualityKeys.quality(ws, days), agent],
        queryFn: ({ signal }) => api.get<QualityResponse>(`${wsPath(ws)}/agent/quality?days=${days}${agent === null ? '' : `&agent=${encodeURIComponent(agent)}`}`, signal),
    });
}

export function useQualityTrends(ws: string, enabled = true) {
    return useQuery({
        queryKey: qualityKeys.trends(ws),
        enabled,
        staleTime: 10 * 60_000,
        queryFn: ({ signal }) => api.get<{ text: string; source: 'ai' | 'fallback' | 'empty' }>(`${wsPath(ws)}/agent/quality/trends`, signal),
    });
}

export function useExperience(ws: string, enabled = true) {
    return useQuery({ queryKey: qualityKeys.experience(ws), enabled, queryFn: ({ signal }) => api.get<ExperienceResponse>(`${wsPath(ws)}/agent/quality/review`, signal) });
}

/** Marca lo que se hizo con un chat de «Experiencia». */
export function useResolveExperience(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, action }: { id: string; action: ReviewAction }) => api.post<{ id: string; review_status: string }>(`${wsPath(ws)}/agent/quality/scores/${id}/review`, { action }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'quality'] }),
    });
}

export function useMergeTopic(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ from, into }: { from: string; into: string }) => api.post<{ topic: { id: string; name: string } }>(`${wsPath(ws)}/agent/quality/topics/${from}/merge`, { into }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'quality'] }),
    });
}
