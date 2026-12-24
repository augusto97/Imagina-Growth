import { type QueryClient, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { postMultipart } from '@/features/contacts/api';
import { helpChanged } from '@/features/help-page/keys';
import { agentKeys } from './api';
import type { DraftPatch } from './draftForm';
import { hasProcessing, type KnowledgeGap, type KnowledgeProfile, type KnowledgeResponse, type KnowledgeSource, type SourceDetail, type SourceInput, type WebPagesResponse } from './knowledge';

/* «Lo que sabe» el agente (0.5.0): GET/PUT agent/knowledge… del hub. */

export const knowledgeKeys = {
    all: (ws: string) => [...agentKeys.all(ws), 'knowledge'] as const,
    overview: (ws: string) => [...agentKeys.all(ws), 'knowledge', 'overview'] as const,
    source: (ws: string, id: string) => [...agentKeys.all(ws), 'knowledge', 'source', id] as const,
    gaps: (ws: string, status: string) => [...agentKeys.all(ws), 'knowledge', 'gaps', status] as const,
    webPages: (ws: string, address: string) => [...agentKeys.all(ws), 'knowledge', 'web-pages', address] as const,
};

export function useKnowledge(ws: string, enabled = true) {
    return useQuery({
        queryKey: knowledgeKeys.overview(ws),
        enabled,
        // La ficha del borrador (0.17.0): se edita aquí y el agente la usa al publicar.
        queryFn: ({ signal }) => api.get<KnowledgeResponse>(`${wsPath(ws)}/agent/knowledge?view=draft`, signal),
        // Mientras una fuente se lee en la cola, la lista se pone al día sola.
        // Mientras se lee una fuente o se preparan sus vectores (0.7.0), se vuelve a pedir: lo calculado aparece solo.
        refetchInterval: (query) => (query.state.data && (hasProcessing(query.state.data.sources) || query.state.data.semantic?.state === 'preparing') ? 3000 : false),
    });
}

export function useSaveProfile(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        // Solo las partes que cambiaron y cómo estaban (0.77.0): lo que otra persona escribió en las demás se queda.
        mutationFn: ({ patch, overwrite }: { patch: DraftPatch; overwrite?: boolean }) =>
            api.put<{ profile: KnowledgeProfile }>(`${wsPath(ws)}/agent/knowledge/profile`, { profile: {}, ...patch.changes, base: patch.base, draft: true, ...(overwrite ? { overwrite: true } : {}) }),
        onSuccess: (r) => {
            qc.setQueryData<KnowledgeResponse>(knowledgeKeys.overview(ws), (prev) => (prev ? { ...prev, profile: r.profile } : prev));
            void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'config'] });
            void qc.invalidateQueries({ queryKey: knowledgeKeys.overview(ws) });
            void qc.invalidateQueries({ queryKey: agentKeys.settings(ws) });
        },
    });
}

function sourceForm(input: SourceInput): FormData {
    const form = new FormData();
    form.append('kind', input.kind);
    for (const key of ['title', 'question', 'body', 'url', 'send_when', 'send_name'] as const) {
        const value = input[key];
        if (value !== undefined) form.append(key, value);
    }
    if (input.sendable !== undefined) form.append('sendable', input.sendable ? '1' : '0');
    if (input.file) form.append('file', input.file);
    for (const ref of input.replaces ?? []) form.append('replaces[]', ref);
    if (input.help) {
        form.append('help[show]', input.help.show ? '1' : '0');
        if (input.help.topic !== undefined) form.append('help[topic]', input.help.topic);
        for (const mark of input.help.reviewed ?? []) form.append('help[reviewed][]', mark);
    }
    return form;
}

/** Los archivos que ofrece «@» en la bandeja (0.87.0) y la página de ayuda (0.91.0) salen de aquí: al cambiar la biblioteca se vuelven a pedir. */
const libraryChanged = (qc: QueryClient, ws: string) => {
    void qc.invalidateQueries({ queryKey: ['ws', ws, 'inbox', 'library-files'] });
    helpChanged(qc, ws);
};

/** Crea (sin `id`) o cambia una fuente; va en multipart por el archivo. */
export function useSaveSource(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, input }: { id?: string; input: SourceInput }) =>
            postMultipart<{ source: KnowledgeSource }>(`${wsPath(ws)}/agent/knowledge/sources${id ? `/${id}` : ''}`, sourceForm(input)),
        // Si reemplazó algo (0.14.0), también cambian las reglas y lo que propone ordenar.
        onSuccess: (_d, { input }) => {
            void qc.invalidateQueries({ queryKey: (input.replaces ?? []).length > 0 ? agentKeys.all(ws) : knowledgeKeys.all(ws) });
            libraryChanged(qc, ws);
        },
    });
}

export function useResyncSource(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ source: KnowledgeSource }>(`${wsPath(ws)}/agent/knowledge/sources/${id}/resync`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: knowledgeKeys.all(ws) }),
    });
}

export function useDeleteSource(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete(`${wsPath(ws)}/agent/knowledge/sources/${id}`),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: knowledgeKeys.all(ws) });
            libraryChanged(qc, ws);
        },
    });
}

export function useSourceDetail(ws: string, id: string | null) {
    return useQuery({
        queryKey: knowledgeKeys.source(ws, id ?? ''),
        enabled: id !== null,
        queryFn: ({ signal }) => api.get<SourceDetail>(`${wsPath(ws)}/agent/knowledge/sources/${id ?? ''}`, signal),
    });
}

/** Las páginas de una web: la conectada (`address` vacía) o la que escribió la persona. Buscar puede tardar medio minuto: no se repite solo. */
export function useWebPages(ws: string, address: string, enabled: boolean) {
    return useQuery({
        queryKey: knowledgeKeys.webPages(ws, address),
        enabled,
        staleTime: 60_000,
        retry: false,
        refetchOnWindowFocus: false,
        queryFn: ({ signal }) => api.get<WebPagesResponse>(`${wsPath(ws)}/agent/knowledge/web-pages${address === '' ? '' : `?address=${encodeURIComponent(address)}`}`, signal),
    });
}

export function useImportWeb(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (pages: { url: string; title: string }[]) => api.post<{ sources: KnowledgeSource[]; skipped: number }>(`${wsPath(ws)}/agent/knowledge/web-import`, { pages }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: knowledgeKeys.all(ws) }),
    });
}

export function useGaps(ws: string, status: 'open' | 'answered' | 'dismissed' = 'open', enabled = true) {
    return useQuery({
        queryKey: knowledgeKeys.gaps(ws, status),
        enabled,
        queryFn: ({ signal }) => api.get<{ data: KnowledgeGap[] }>(`${wsPath(ws)}/agent/knowledge/gaps?status=${status}`, signal),
    });
}

export function useAnswerGap(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, question, answer, replaces = [] }: { id: string; question: string; answer: string; replaces?: string[] }) =>
            api.post<{ gap: KnowledgeGap; source: KnowledgeSource }>(`${wsPath(ws)}/agent/knowledge/gaps/${id}/answer`, replaces.length > 0 ? { question, answer, replaces } : { question, answer }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

export function useDismissGap(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ gap: KnowledgeGap }>(`${wsPath(ws)}/agent/knowledge/gaps/${id}/dismiss`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: knowledgeKeys.all(ws) }),
    });
}
