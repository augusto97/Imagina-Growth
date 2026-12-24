import { keepPreviousData, queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { type TemplateDetail, templateKeys } from '@/features/templates/api';
import type { StatusGroup } from './list';
import type {
    Audience,
    AudienceReach,
    BasicCampaigns,
    CalendarResponse,
    CampaignChannel,
    CampaignDetail,
    CampaignList,
    CampaignOptions,
    CampaignReport,
    CampaignSummary,
    CouponBody,
    MessageKey,
    MessageStart,
    ReviewResponse,
    SendMode,
    SendWindow,
} from './types';

export const campaignKeys = {
    all: (ws: string) => ['ws', ws, 'campaigns'] as const,
    list: (ws: string, params: string) => ['ws', ws, 'campaigns', 'list', params] as const,
    one: (ws: string, id: string) => ['ws', ws, 'campaigns', id] as const,
    report: (ws: string, id: string) => ['ws', ws, 'campaigns', id, 'report'] as const,
    options: (ws: string) => ['ws', ws, 'campaigns', 'options'] as const,
    calendar: (ws: string, year: number, country: string) => ['ws', ws, 'campaigns', 'calendar', year, country] as const,
};

const base = (ws: string) => `${wsPath(ws)}/campaigns`;
const one = (ws: string, id: string) => `${base(ws)}/${encodeURIComponent(id)}`;

/** Los filtros de la lista: los aplica el servidor, que manda una página (0.84.0). */
export interface CampaignFilters {
    group: StatusGroup;
    channel: CampaignChannel | 'all';
    q: string;
    page: number;
}

export const FIRST_PAGE: CampaignFilters = { group: 'all', channel: 'all', q: '', page: 1 };

function listParams(f: CampaignFilters): string {
    const p = new URLSearchParams();
    if (f.group !== 'all') p.set('group', f.group);
    if (f.channel !== 'all') p.set('channel', f.channel);
    if (f.q.trim() !== '') p.set('q', f.q.trim());
    if (f.page > 1) p.set('page', String(f.page));
    return p.size > 0 ? `?${p.toString()}` : '';
}

/** Una página de la lista con sus cifras y el total del mes (M6). */
export function campaignsQuery(ws: string, filters: CampaignFilters = FIRST_PAGE) {
    const params = listParams(filters);
    return queryOptions({
        queryKey: campaignKeys.list(ws, params),
        queryFn: ({ signal }) => api.get<CampaignList>(`${base(ws)}${params}`, signal),
        refetchInterval: (query) => (query.state.data?.data.some((c) => c.status === 'preparing') ? 5_000 : false),
    });
}

export function useCampaigns(ws: string, filters: CampaignFilters) {
    // Al cambiar de página o de filtro se queda lo anterior hasta que llega lo nuevo.
    return useQuery({ ...campaignsQuery(ws, filters), placeholderData: keepPreviousData });
}

/** Sin cifras: todas las del calendario comercial, o las últimas que salieron para repetir una. */
export function useBasicCampaigns(ws: string, { group = 'all', perPage, enabled = true }: { group?: StatusGroup; perPage: number; enabled?: boolean }) {
    const params = `?basic=1&per_page=${perPage}${group === 'all' ? '' : `&group=${group}`}`;
    return useQuery({ queryKey: campaignKeys.list(ws, params), queryFn: ({ signal }) => api.get<BasicCampaigns>(`${base(ws)}${params}`, signal), enabled });
}

export function useCampaign(ws: string, id: string | undefined) {
    return useQuery({
        queryKey: campaignKeys.one(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<CampaignDetail>(one(ws, id ?? ''), signal),
        enabled: id !== undefined,
    });
}

export function useCampaignReport(ws: string, id: string) {
    return useQuery({
        queryKey: campaignKeys.report(ws, id),
        queryFn: ({ signal }) => api.get<{ campaign: CampaignDetail; report: CampaignReport }>(`${one(ws, id)}/report`, signal),
        // Mientras se prepara (dura segundos) o envía, se refresca solo.
        refetchInterval: (query) => (query.state.data?.campaign.status === 'preparing' ? 3_000 : query.state.data?.campaign.status === 'sending' ? 10_000 : false),
    });
}

export function useCampaignOptions(ws: string) {
    return useQuery({ queryKey: campaignKeys.options(ws), queryFn: ({ signal }) => api.get<CampaignOptions>(`${base(ws)}/options`, signal), staleTime: 60_000 });
}

export function useCalendar(ws: string, year: number, country: string) {
    return useQuery({
        queryKey: campaignKeys.calendar(ws, year, country),
        queryFn: ({ signal }) => api.get<CalendarResponse>(`${base(ws)}/calendar?year=${year}&country=${country}`, signal),
        staleTime: 60_000,
    });
}

/** A quién llega la audiencia guardada de la campaña, por canal (para elegir el canal en «¿Qué les dices?»). */
export function useAudienceReach(ws: string, id: string, enabled = true) {
    return useQuery({
        queryKey: [...campaignKeys.one(ws, id), 'reach'] as const,
        queryFn: () => api.post<AudienceReach>(`${one(ws, id)}/audience-count`, {}),
        enabled,
        staleTime: 30_000,
    });
}

/** A qué hora saldría según la ventana legal del país y por qué se mueve (paso «¿Cuándo?»). */
export function useSendWindow(ws: string, mode: SendMode, at: string | null, enabled = true) {
    return useQuery({
        queryKey: ['ws', ws, 'campaigns', 'send-window', mode, at] as const,
        queryFn: ({ signal }) => api.get<SendWindow>(`${base(ws)}/send-window?mode=${mode}${at ? `&at=${encodeURIComponent(at)}` : ''}`, signal),
        enabled,
        staleTime: 60_000,
        placeholderData: (prev) => prev,
    });
}

export function useCreateCampaign(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        // `segments_exclude` (0.94.0): los grupos que ya nacen por fuera.
        mutationFn: (data: { name: string; channel: CampaignChannel; segments_exclude?: string[] }) => api.post<CampaignDetail>(base(ws), data),
        onSuccess: (c) => {
            void qc.invalidateQueries({ queryKey: campaignKeys.all(ws) });
            qc.setQueryData(campaignKeys.one(ws, c.id), c);
        },
    });
}

export type CampaignPatch = Partial<Pick<CampaignDetail, 'name' | 'channel' | 'channel_account_id' | 'audience' | 'template_id' | 'variants' | 'ab_config' | 'holdout_pct' | 'send_mode' | 'send_at' | 'send_until' | 'daily_cap' | 'pace'>> & {
    /** Cupón único por persona (0.34.0); null lo quita. */
    coupon?: CouponBody | null;
};

/** Acciones sobre una campaña; todas refrescan la lista y el detalle. */
export function useCampaignActions(ws: string, id: string) {
    const qc = useQueryClient();
    const refresh = (c?: CampaignDetail) => {
        void qc.invalidateQueries({ queryKey: campaignKeys.all(ws) });
        void qc.invalidateQueries({ queryKey: campaignKeys.report(ws, id) });
        if (c) qc.setQueryData(campaignKeys.one(ws, id), c);
    };
    return {
        update: useMutation({ mutationFn: (data: CampaignPatch) => api.patch<CampaignDetail>(one(ws, id), data), onSuccess: refresh }),
        review: useMutation({ mutationFn: () => api.post<ReviewResponse>(`${one(ws, id)}/review`), onSuccess: (r) => refresh(r.campaign) }),
        /** `plain_later` (0.94.0): salen ya los del cupón y los demás esperan a que Meta apruebe el mensaje sin cupón. */
        schedule: useMutation({ mutationFn: (body?: { plain_later: true }) => api.post<CampaignDetail>(`${one(ws, id)}/schedule`, body), onSuccess: refresh }),
        /** M5: queda esperando a que Meta apruebe la plantilla y se programa sola. */
        waitForMeta: useMutation({ mutationFn: () => api.post<CampaignDetail>(`${one(ws, id)}/wait-for-meta`), onSuccess: refresh }),
        pause: useMutation({ mutationFn: () => api.post<CampaignDetail>(`${one(ws, id)}/pause`), onSuccess: refresh }),
        resume: useMutation({ mutationFn: () => api.post<CampaignDetail>(`${one(ws, id)}/resume`), onSuccess: refresh }),
        cancel: useMutation({ mutationFn: () => api.post<CampaignDetail>(`${one(ws, id)}/cancel`), onSuccess: refresh }),
        duplicate: useMutation({ mutationFn: () => api.post<CampaignDetail>(`${one(ws, id)}/duplicate`), onSuccess: () => refresh() }),
        remove: useMutation({ mutationFn: () => api.delete<{ ok: boolean }>(one(ws, id)), onSuccess: () => refresh() }),
        /** La quita de la lista o la vuelve a mostrar (0.84.0): sus resultados siguen contando. */
        archive: useMutation({ mutationFn: (archived: boolean) => api.post<CampaignSummary>(`${one(ws, id)}/${archived ? 'archive' : 'restore'}`), onSuccess: () => refresh() }),
        count: useMutation({ mutationFn: (audience?: Audience) => api.post<AudienceReach>(`${one(ws, id)}/audience-count`, audience ? { audience } : {}) }),
    };
}

/**
 * El mensaje de una versión (0.62.0): en blanco, copia de una plantilla de Plantillas (o del mensaje de otra versión, así
 * nace la versión B como copia de A) o de un diseño de la galería. Una letra que no estaba se agrega como versión. El
 * mensaje propio que reemplaza se borra.
 */
export function useStartMessage(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { variant: MessageKey } & MessageStart) => api.post<{ campaign: CampaignDetail; message: TemplateDetail }>(`${one(ws, id)}/message`, body),
        onSuccess: ({ campaign, message }) => {
            qc.setQueryData(templateKeys.one(ws, message.id), message);
            void qc.invalidateQueries({ queryKey: campaignKeys.all(ws) });
            void qc.invalidateQueries({ queryKey: templateKeys.lists(ws) });
            qc.setQueryData(campaignKeys.one(ws, id), campaign);
        },
    });
}

/** «Guardar como plantilla» (0.62.0): una copia del mensaje de la campaña en Plantillas, para usarla en otras. */
export function useSaveAsTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, name }: { id: string; name: string }) => api.post<TemplateDetail>(`${wsPath(ws)}/templates/${encodeURIComponent(id)}/save-as-template`, { name }),
        onSuccess: (tpl) => {
            qc.setQueryData(templateKeys.one(ws, tpl.id), tpl);
            void qc.invalidateQueries({ queryKey: templateKeys.lists(ws) });
            void qc.invalidateQueries({ queryKey: campaignKeys.options(ws) });
        },
    });
}
