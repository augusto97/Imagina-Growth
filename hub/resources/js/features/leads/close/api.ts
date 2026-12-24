import { useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { OutcomeKey, OutcomeNext } from '@/features/outcome/types';
import { leadKeys, useInvalidate } from '../api';
import type { LeadDetail } from '../types';
import type { AskSettings, LeadFiles, LostGroups, LostReasonList, LostReport, OutcomeTold, StageAsk } from './types';

/* El embudo que se llena solo (0.92.0). Las listas del negocio van aparte de `leadKeys.all`: mover una tarjeta no las vuelve a pedir. */

export const closeKeys = {
    asks: (ws: string) => ['ws', ws, 'lead-asks'] as const,
    reasons: (ws: string) => ['ws', ws, 'lost-reasons'] as const,
    groups: (ws: string) => ['ws', ws, 'lost-reasons', 'groups'] as const,
    lost: (ws: string, days: number, pipeline: string) => ['ws', ws, 'leads', 'lost', days, pipeline] as const,
    files: (ws: string, lead: string) => ['ws', ws, 'leads', 'files', lead] as const,
};

/** Lo que pide cada etapa de cada embudo, con lo que se recomienda (GET leads/asks). */
export function useAskSettings(ws: string, enabled = true) {
    return useQuery({ queryKey: closeKeys.asks(ws), enabled, queryFn: ({ signal }) => api.get<AskSettings>(`${wsPath(ws)}/leads/asks`, signal) });
}

/** Guarda lo que piden las etapas que vienen; las demás quedan igual. */
export function useSaveAsks(ws: string) {
    const qc = useQueryClient();
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ pipeline, stages }: { pipeline: string; stages: Record<string, StageAsk[]> }) => api.put<AskSettings>(`${wsPath(ws)}/leads/pipelines/${pipeline}/asks`, { stages }),
        onSuccess: (now) => {
            qc.setQueryData(closeKeys.asks(ws), now);
            invalidate();
        },
    });
}

/** La lista de motivos del negocio (GET leads/lost-reasons): la usan los diálogos, los filtros y los ajustes. */
export function useLostReasons(ws: string, enabled = true) {
    return useQuery({ queryKey: closeKeys.reasons(ws), enabled, staleTime: 5 * 60_000, queryFn: ({ signal }) => api.get<LostReasonList>(`${wsPath(ws)}/leads/lost-reasons`, signal) });
}

/** Lo que depende de la lista: los textos por agrupar, los grupos de clientes que se arman con ella y los leads. */
function afterReasons(qc: QueryClient, ws: string, now: { list: LostReasonList } | { groups: LostGroups }) {
    if ('list' in now) {
        qc.setQueryData(closeKeys.reasons(ws), now.list);
        void qc.invalidateQueries({ queryKey: closeKeys.groups(ws) });
    } else {
        qc.setQueryData(closeKeys.groups(ws), now.groups);
        void qc.invalidateQueries({ queryKey: closeKeys.reasons(ws), exact: true });
    }
    void qc.invalidateQueries({ queryKey: ['ws', ws, 'segments', 'options'] });
}

export function useSaveLostReasons(ws: string) {
    const qc = useQueryClient();
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: (body: { on: boolean; reasons?: { key?: string; label: string }[] }) => api.put<LostReasonList>(`${wsPath(ws)}/leads/lost-reasons`, body),
        onSuccess: (list) => {
            afterReasons(qc, ws, { list });
            invalidate();
        },
    });
}

/** Los motivos escritos a mano, agrupados (GET leads/lost-reasons/groups). */
export function useLostGroups(ws: string, enabled = true) {
    return useQuery({ queryKey: closeKeys.groups(ws), enabled, queryFn: ({ signal }) => api.get<LostGroups>(`${wsPath(ws)}/leads/lost-reasons/groups`, signal) });
}

/** Aceptar los grupos, o deshacer una tanda. */
export function useGroupLost(ws: string) {
    const qc = useQueryClient();
    const invalidate = useInvalidate(ws);
    const onSuccess = (now: LostGroups) => {
        afterReasons(qc, ws, { groups: now });
        invalidate();
    };
    return {
        accept: useMutation({ mutationFn: (groups: { key: string; texts: string[] }[]) => api.post<LostGroups & { changed: number }>(`${wsPath(ws)}/leads/lost-reasons/groups`, { groups }), onSuccess }),
        undo: useMutation({ mutationFn: (batch: string) => api.delete<LostGroups & { changed: number }>(`${wsPath(ws)}/leads/lost-reasons/groups/${encodeURIComponent(batch)}`), onSuccess }),
    };
}

/** Por qué se pierden, con el periodo y el embudo de los indicadores. */
export function useLostReport(ws: string, days: number, pipeline: string) {
    return useQuery({
        queryKey: closeKeys.lost(ws, days, pipeline),
        queryFn: ({ signal }) => api.get<LostReport>(`${wsPath(ws)}/leads/lost?days=${days}${pipeline ? `&pipeline=${encodeURIComponent(pipeline)}` : ''}`, signal),
    });
}

/** Corregir por qué se perdió uno que ya está perdido. */
export function useChangeLostReason(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, ...body }: { id: string; lost_reason_key: string | null; lost_reason: string | null }) => api.patch<LeadDetail>(`${wsPath(ws)}/leads/${id}/lost-reason`, body),
        onSuccess: invalidate,
    });
}

/** «¿Cómo te fue?»: lo que se contestó y lo que sigue. La pregunta la pide `features/outcome/store.ts`. */
export function useTellOutcome(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: (body: { key: string; outcome?: OutcomeKey; note?: string; next?: OutcomeNext; at?: string }) => api.post<OutcomeTold>(`${wsPath(ws)}/leads/outcome`, body),
        onSuccess: invalidate,
    });
}

/** Los archivos de una venta (GET leads/{id}/files). */
export function useLeadFiles(ws: string, lead: string) {
    return useQuery({ queryKey: closeKeys.files(ws, lead), queryFn: ({ signal }) => api.get<LeadFiles>(`${wsPath(ws)}/leads/${lead}/files`, signal) });
}

export function useLeadFileActions(ws: string) {
    const qc = useQueryClient();
    const refresh = () => void qc.invalidateQueries({ queryKey: leadKeys.all(ws) });
    return {
        upload: useMutation({
            mutationFn: ({ lead, files }: { lead: string; files: File[] }) => {
                const form = new FormData();
                files.forEach((f) => form.append('files[]', f));
                return api.post<{ saved: number; already: number }>(`${wsPath(ws)}/leads/${lead}/files`, form);
            },
            onSettled: refresh,
        }),
        fromChat: useMutation({
            mutationFn: (attachment: string) => api.post<{ lead: string; already: boolean }>(`${wsPath(ws)}/leads/files/from-chat`, { attachment }),
            onSuccess: refresh,
        }),
        remove: useMutation({ mutationFn: (id: string) => api.delete(`${wsPath(ws)}/leads/files/${id}`), onSettled: refresh }),
    };
}

/** Para bajarlo, o para verlo si es una foto. */
export function leadFileUrl(ws: string, id: string, view = false): string {
    return `${wsPath(ws)}/leads/files/${id}${view ? '?view=1' : ''}`;
}
