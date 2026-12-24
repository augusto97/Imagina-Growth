import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { once } from '@/lib/attempts';
import { invalidateRelationship, type NonBusiness } from '@/features/contacts/relationship';
import { type ChargeResult, type RecordedPayment, salesKeys } from '@/features/payments/api';
import type { StageFill } from './close/types';
import { filtersQuery } from './logic';
import type { rulesBody, StageRules } from './stageRules';
import type { BoardResponse, BriefKey, Kpis, LeadFunnelWeek, LeadTask, LeadDetail, LeadFilters, LeadReview, LeadSettings, ListResponse, Pipeline, PipelineIntake, Seller, SiteForm, Stage, TeamMember } from './types';

/* Leads (M18). */

export const leadKeys = {
    all: (ws: string) => ['ws', ws, 'leads'] as const,
    board: (ws: string, f: LeadFilters) => ['ws', ws, 'leads', 'board', f] as const,
    list: (ws: string, f: LeadFilters) => ['ws', ws, 'leads', 'list', f] as const,
    detail: (ws: string, id: string) => ['ws', ws, 'leads', 'detail', id] as const,
    kpis: (ws: string, days: number, pipeline: string) => ['ws', ws, 'leads', 'kpis', days, pipeline] as const,
    funnel: (ws: string, week: string, pipeline: string) => ['ws', ws, 'leads', 'funnel', week, pipeline] as const,
    settings: (ws: string) => ['ws', ws, 'leads', 'settings'] as const,
    team: (ws: string) => ['ws', ws, 'leads', 'team'] as const,
    review: (ws: string) => ['ws', ws, 'leads', 'review'] as const,
    siteForms: (ws: string) => ['ws', ws, 'leads', 'site-forms'] as const,
};

export function useBoard(ws: string, filters: LeadFilters) {
    return useQuery({ queryKey: leadKeys.board(ws, filters), queryFn: ({ signal }) => api.get<BoardResponse>(`${wsPath(ws)}/leads/board${filtersQuery(filters)}`, signal) });
}

export function useLeadList(ws: string, filters: LeadFilters) {
    return useQuery({ queryKey: leadKeys.list(ws, filters), queryFn: ({ signal }) => api.get<ListResponse>(`${wsPath(ws)}/leads${filtersQuery(filters)}`, signal) });
}

export function useLead(ws: string, id: string | null) {
    return useQuery({ queryKey: leadKeys.detail(ws, id ?? ''), enabled: id !== null, queryFn: ({ signal }) => api.get<LeadDetail>(`${wsPath(ws)}/leads/${id ?? ''}`, signal) });
}

export function useLeadKpis(ws: string, days: number, pipeline: string) {
    return useQuery({
        queryKey: leadKeys.kpis(ws, days, pipeline),
        queryFn: ({ signal }) => api.get<Kpis>(`${wsPath(ws)}/leads/kpis?days=${days}${pipeline ? `&pipeline=${encodeURIComponent(pipeline)}` : ''}`, signal),
    });
}

export function useLeadFunnel(ws: string, week: 'last' | 'current', pipeline: string) {
    return useQuery({
        queryKey: leadKeys.funnel(ws, week, pipeline),
        staleTime: 5 * 60_000,
        queryFn: ({ signal }) => api.get<LeadFunnelWeek>(`${wsPath(ws)}/leads/funnel?week=${week}${pipeline ? `&pipeline=${encodeURIComponent(pipeline)}` : ''}`, signal),
    });
}

export function useLeadSettings(ws: string) {
    return useQuery({ queryKey: leadKeys.settings(ws), queryFn: ({ signal }) => api.get<LeadSettings>(`${wsPath(ws)}/leads/settings`, signal) });
}

/** Los formularios del sitio que ya mandaron algo, con sus preguntas (0.75.0). */
export function useSiteForms(ws: string) {
    return useQuery({ queryKey: leadKeys.siteForms(ws), queryFn: ({ signal }) => api.get<{ data: SiteForm[] }>(`${wsPath(ws)}/capture/site-forms`, signal) });
}

/** Qué preguntas de un formulario no se guardan: se aplica desde el próximo envío. */
export function useSaveSiteForm(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, skip }: { id: string; skip: string[] }) => api.put<{ data: SiteForm }>(`${wsPath(ws)}/capture/site-forms/${encodeURIComponent(id)}`, { skip }),
        onSuccess: invalidate,
    });
}

export function useTeam(ws: string) {
    return useQuery({ queryKey: leadKeys.team(ws), staleTime: 60_000, queryFn: ({ signal }) => api.get<{ data: TeamMember[] }>(`${wsPath(ws)}/leads/team`, signal) });
}

export function useInvalidate(ws: string) {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: leadKeys.all(ws) });
        // Al lado del chat se ven la etapa de este lead y los destacados de la persona (0.84.0).
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'inbox', 'panel'] });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'highlights'] });
    };
}

/** Lo que se le agrega a un cambio de etapa: el valor o la venta al ganar, el motivo al perder y la confirmación al sacar uno ganado. */
export interface MoveExtra {
    value?: string | null;
    lost_reason?: string | null;
    /** Sí, sácalo de ganado: su venta deja de contar (0.84.0). */
    leave_won?: boolean;
    /** Vuelve a ganado: ¿es la venta del pedido con el que ya se había ganado? (0.84.0) */
    same_order?: boolean;
    /** El motivo de la lista (0.92.0); `lost_reason` es el detalle. */
    lost_reason_key?: string | null;
    /** Lo que se contestó de los datos que pide la etapa (0.92.0). */
    fill?: StageFill;
    /** «Moverla sin esto»: le falta un dato y se mueve igual. */
    anyway?: boolean;
}

export function useMoveLead(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, stage, value, lost_reason, ...more }: { id: string; stage: string; pipeline?: string } & MoveExtra) =>
            api.post<LeadDetail>(`${wsPath(ws)}/leads/${id}/stage`, { stage, value: value ?? undefined, lost_reason: lost_reason ?? undefined, ...more }),
        onSettled: invalidate,
    });
}

/** «Deshacer» después de mover un lead (0.84.0): vuelve a como estaba, sin repetir automatizaciones. */
export function useUndoMove(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({ mutationFn: (id: string) => api.post<LeadDetail>(`${wsPath(ws)}/leads/${id}/stage/undo`), onSettled: invalidate });
}

/** POST leads/{id}/payments (0.85.0): un pago que se recibió por fuera. Repetirlo sin cambiar los datos es el mismo pago (`once`). */
export function useRecordLeadPayment(ws: string, lead: string) {
    const qc = useQueryClient();
    const url = `${wsPath(ws)}/leads/${lead}/payments`;
    return useMutation({
        mutationFn: (body: RecordedPayment & { value?: string; quote_id?: string }) => once(url, body, (data) => api.post<ChargeResult>(url, data)),
        onSettled: () => salesKeys(ws).forEach((queryKey) => void qc.invalidateQueries({ queryKey })),
    });
}

/** Los leads de un cambio en lote (0.78.0): los elegidos o todos los que cumplen los filtros de la lista. */
export type LeadSelection = { ids: string[]; pipeline?: string } | { all: true; filters: LeadFilters };

/** Cómo quedó un cambio en lote. `left`: a los que les falta un dato que pide la etapa y no se movieron (0.92.0), hasta 100. */
export interface BulkResult {
    changed: number;
    selected: number;
    won: number;
    left?: { id: string; name: string | null; missing: string[] }[];
    left_count?: number;
}

/** Los filtros de la lista, sin página ni orden: los comparten el cambio en lote y la exportación. */
function listFilters(filters: LeadFilters): LeadFilters {
    return { ...filters, page: undefined, sort: undefined };
}

export function useBulkLeads(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ selection, ...change }: { selection: LeadSelection; to_stage?: string; lost_reason?: string | null; lost_reason_key?: string | null; anyway?: boolean; owner_id?: string | null }) => {
            const filters: LeadFilters = 'ids' in selection ? { pipeline: selection.pipeline } : listFilters(selection.filters);
            return api.post<BulkResult>(`${wsPath(ws)}/leads/bulk${filtersQuery(filters)}`, {
                ...('ids' in selection ? { ids: selection.ids } : { all: true }),
                ...change,
            });
        },
        onSuccess: invalidate,
    });
}

/** La URL del archivo con los leads que cumplen los filtros (lo descarga el navegador con la sesión). */
export function leadsExportUrl(ws: string, filters: LeadFilters): string {
    return `${wsPath(ws)}/leads/export${filtersQuery(listFilters(filters))}`;
}

export function useUpdateLead(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, ...body }: { id: string; owner_id?: string | null; value?: string | null; service?: string | null; next_step?: string | null; next_step_at?: string | null }) =>
            api.patch<LeadDetail>(`${wsPath(ws)}/leads/${id}`, body),
        onSuccess: invalidate,
    });
}

export function useUpdateBrief(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, fields }: { id: string; fields: Partial<Record<BriefKey, string | null>> }) => api.patch<LeadDetail>(`${wsPath(ws)}/leads/${id}/brief`, fields),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: leadKeys.all(ws) });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'inbox', 'panel'] });
        },
    });
}

export function useLeadTasks(ws: string) {
    const qc = useQueryClient();
    const refresh = () => {
        void qc.invalidateQueries({ queryKey: leadKeys.all(ws) });
    };
    return {
        create: useMutation({
            mutationFn: ({ lead, ...body }: { lead: string; title: string; kind: 'task' | 'call'; due_at: string; note?: string | null }) => api.post<LeadTask>(`${wsPath(ws)}/leads/${lead}/tasks`, body),
            onSuccess: refresh,
        }),
        update: useMutation({
            mutationFn: ({ id, ...body }: { id: string; status?: 'open' | 'done'; due_at?: string }) => api.patch<LeadTask>(`${wsPath(ws)}/leads/tasks/${id}`, body),
            onSuccess: refresh,
        }),
    };
}

export function useAddNote(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({ mutationFn: ({ id, body }: { id: string; body: string }) => api.post<LeadDetail>(`${wsPath(ws)}/leads/${id}/notes`, { body }), onSuccess: invalidate });
}

export function useSaveLeadSettings(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({ mutationFn: (body: Record<string, unknown>) => api.put<LeadSettings>(`${wsPath(ws)}/leads/settings`, body), onSuccess: invalidate });
}

export function useSellers(ws: string) {
    const invalidate = useInvalidate(ws);
    return {
        create: useMutation({
            mutationFn: (body: { user_id: string; phone?: string; services?: string[] }) => api.post<{ sellers: Seller[] }>(`${wsPath(ws)}/leads/sellers`, body),
            onSuccess: invalidate,
        }),
        update: useMutation({
            mutationFn: ({ id, ...body }: { id: string; phone?: string | null; services?: string[]; active?: boolean }) => api.put<{ sellers: Seller[] }>(`${wsPath(ws)}/leads/sellers/${id}`, body),
            onSuccess: invalidate,
        }),
        /** `undo` lo devuelve igual (`restore`) durante unos minutos. */
        remove: useMutation({ mutationFn: (id: string) => api.delete<{ sellers: Seller[]; undo: string }>(`${wsPath(ws)}/leads/sellers/${id}`), onSuccess: invalidate }),
        restore: useMutation({ mutationFn: (undo: string) => api.post<{ sellers: Seller[] }>(`${wsPath(ws)}/leads/sellers/undo`, { undo }), onSuccess: invalidate }),
    };
}

export function usePipelines(ws: string) {
    const invalidate = useInvalidate(ws);
    return {
        create: useMutation({ mutationFn: (body: { name: string; stages: Stage[]; intake?: PipelineIntake }) => api.post<Pipeline>(`${wsPath(ws)}/leads/pipelines`, body), onSuccess: invalidate }),
        update: useMutation({
            mutationFn: ({ id, ...body }: { id: string; name: string; stages: Stage[]; intake?: PipelineIntake }) => api.put<Pipeline>(`${wsPath(ws)}/leads/pipelines/${id}`, body),
            onSuccess: invalidate,
        }),
        remove: useMutation({ mutationFn: (id: string) => api.delete(`${wsPath(ws)}/leads/pipelines/${id}`), onSuccess: invalidate }),
    };
}

/** Lo que salió de los chats y hay que revisar (lote 0.4.2): por confirmar y leads que podrían no serlo. */
export function useLeadReview(ws: string, enabled = true) {
    return useQuery({
        queryKey: leadKeys.review(ws),
        queryFn: ({ signal }) => api.get<LeadReview>(`${wsPath(ws)}/leads/review`, signal),
        enabled,
        staleTime: 60_000,
    });
}

/**
 * «Es lead» de un chat por confirmar, «No es lead» en lote (chats o leads; marca la relación del contacto) y «No es un
 * lead» desde la ficha (con relación, la marca; sin ella, solo saca ese lead del embudo).
 */
export function useLeadReviewActions(ws: string) {
    const qc = useQueryClient();
    const done = () => invalidateRelationship(qc, ws);
    return {
        confirm: useMutation({
            mutationFn: (conversationId: string) => api.post<{ lead_id: string }>(`${wsPath(ws)}/leads/review/confirm`, { conversation_id: conversationId }),
            onSuccess: done,
        }),
        dismiss: useMutation({
            mutationFn: (body: { relationship: NonBusiness; conversation_ids?: string[]; lead_ids?: string[] }) =>
                api.post<{ contacts: number; dismissed_leads: number }>(`${wsPath(ws)}/leads/review/dismiss`, body),
            onSuccess: done,
        }),
        notALead: useMutation({
            mutationFn: ({ id, relationship }: { id: string; relationship: NonBusiness | null }) =>
                api.post<{ dismissed_leads: number; relationship: NonBusiness | null }>(`${wsPath(ws)}/leads/${id}/not-a-lead`, { relationship }),
            onSuccess: done,
        }),
    };
}

/** «Configurar etapa» (0.46.0): guarda lo de una etapa abierta del embudo y vuelve a leer el tablero. */
export function useSaveStageRules(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: (v: { pipeline: string; stage: string; body: ReturnType<typeof rulesBody> }) =>
            api.put<{ stage: string; rules: StageRules; qualified_stage: string | null }>(`${wsPath(ws)}/leads/pipelines/${v.pipeline}/stages/${v.stage}`, v.body),
        onSuccess: invalidate,
    });
}

/** «Crear automatización al entrar» (0.46.0): un flujo en borrador con el disparador de esa etapa de ese embudo. */
export function useCreateStageFlow(ws: string) {
    return useMutation({
        mutationFn: (v: { name: string; pipeline: string; stage: string }) =>
            api.post<{ id: string }>(`${wsPath(ws)}/flows`, { name: v.name, lead_stage: { pipeline: v.pipeline, stage: v.stage } }),
    });
}
