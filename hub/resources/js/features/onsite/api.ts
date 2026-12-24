import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { postMultipart } from '@/features/contacts/api';
import type { CheckSetup, OnsiteOptions, WebChatStatsDetail, WidgetCaptureRow, WidgetDetail, WidgetDraft, WidgetKind, WidgetStatsDetail, WidgetSummary } from './types';

export const onsiteKeys = {
    all: (ws: string) => ['ws', ws, 'onsite'] as const,
    list: (ws: string, status: string) => ['ws', ws, 'onsite', 'list', status] as const,
    one: (ws: string, id: string) => ['ws', ws, 'onsite', 'widget', id] as const,
    stats: (ws: string, id: string, days: number) => ['ws', ws, 'onsite', 'widget', id, 'stats', days] as const,
    chatStats: (ws: string, id: string, days: number) => ['ws', ws, 'onsite', 'widget', id, 'chat-stats', days] as const,
    captures: (ws: string, id: string) => ['ws', ws, 'onsite', 'widget', id, 'captures'] as const,
    options: (ws: string) => ['ws', ws, 'onsite', 'options'] as const,
    templatePreview: (ws: string, key: string, page = 'product') => ['ws', ws, 'onsite', 'template-preview', key, page] as const,
};

const base = (ws: string) => `${wsPath(ws)}/onsite`;
const one = (ws: string, id: string) => `${base(ws)}/widgets/${encodeURIComponent(id)}`;

export function useWidgets(ws: string, status = '') {
    return useQuery({
        queryKey: onsiteKeys.list(ws, status),
        queryFn: async ({ signal }) => (await api.get<{ data: WidgetSummary[] }>(`${base(ws)}/widgets${status ? `?status=${status}` : ''}`, signal)).data,
    });
}

export function useWidget(ws: string, id: string | undefined) {
    return useQuery({
        queryKey: onsiteKeys.one(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<WidgetDetail>(one(ws, id ?? ''), signal),
        enabled: id !== undefined,
    });
}

export function useOnsiteOptions(ws: string) {
    return useQuery({
        queryKey: onsiteKeys.options(ws),
        queryFn: ({ signal }) => api.get<OnsiteOptions>(`${base(ws)}/options`, signal),
        staleTime: 60_000,
    });
}

/** Crea en Meta el mensaje con el que sale el código por WhatsApp, o lo manda otra vez si Meta lo rechazó (0.90.0). */
export function useCreateCheckTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (account: string | null) => api.post<{ data: CheckSetup['whatsapp'] }>(`${wsPath(ws)}/wa-templates/check-code`, { account }),
        onSuccess: ({ data }) => {
            qc.setQueryData<OnsiteOptions>(onsiteKeys.options(ws), (o) => (o?.web_chat?.check ? { ...o, web_chat: { ...o.web_chat, check: { ...o.web_chat.check, whatsapp: data } } } : o));
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'wa-templates'] });
        },
    });
}

export function useWidgetStats(ws: string, id: string, days: number) {
    return useQuery({
        queryKey: onsiteKeys.stats(ws, id, days),
        queryFn: ({ signal }) => api.get<WidgetStatsDetail>(`${one(ws, id)}/stats?days=${days}`, signal),
    });
}

/** Los resultados del chat de la web (0.26.0): la misma ruta, con la forma de `WebChatStats` (y su propia clave de caché). */
export function useWebChatStats(ws: string, id: string, days: number) {
    return useQuery({
        queryKey: onsiteKeys.chatStats(ws, id, days),
        queryFn: ({ signal }) => api.get<WebChatStatsDetail>(`${one(ws, id)}/stats?days=${days}`, signal),
    });
}

export function useWidgetCaptures(ws: string, id: string) {
    return useInfiniteQuery({
        queryKey: onsiteKeys.captures(ws, id),
        initialPageParam: null as string | null,
        queryFn: ({ pageParam, signal }) =>
            api.get<{ data: WidgetCaptureRow[]; next_cursor?: string | null }>(`${one(ws, id)}/captures${pageParam ? `?cursor=${encodeURIComponent(pageParam)}` : ''}`, signal),
        getNextPageParam: (last) => last.next_cursor ?? null,
    });
}

/** El CSV con todos los datos capturados (0.81.0): lo descarga el navegador. */
export const capturesExportUrl = (ws: string, id: string): string => `${one(ws, id)}/captures/export`;

export function useCreateWidget(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        /** Con `template` (galería) el hub decide el tipo y los textos; sin él, `kind` con sus valores por defecto. */
        mutationFn: (data: { name: string; site_id: string | null } & ({ kind: WidgetKind; template?: undefined } | { template: string; kind?: undefined })) =>
            api.post<WidgetDetail>(`${base(ws)}/widgets`, data),
        onSuccess: (w) => {
            void qc.invalidateQueries({ queryKey: onsiteKeys.all(ws) });
            qc.setQueryData(onsiteKeys.one(ws, w.id), w);
        },
    });
}

/** Acciones sobre un widget; todas refrescan la lista y el detalle. */
export function useWidgetActions(ws: string, id: string) {
    const qc = useQueryClient();
    const refresh = (w?: WidgetDetail) => {
        void qc.invalidateQueries({
            queryKey: onsiteKeys.all(ws),
            predicate: (q) => q.queryKey[3] === 'list',
        });
        if (w) qc.setQueryData(onsiteKeys.one(ws, id), w);
    };
    return {
        save: useMutation({
            mutationFn: (data: Partial<WidgetDraft>) => api.patch<WidgetDetail>(one(ws, id), data),
            onSuccess: refresh,
        }),
        activate: useMutation({
            mutationFn: () => api.post<WidgetDetail>(`${one(ws, id)}/activate`),
            onSuccess: refresh,
        }),
        pause: useMutation({
            mutationFn: () => api.post<WidgetDetail>(`${one(ws, id)}/pause`),
            onSuccess: refresh,
        }),
        archive: useMutation({
            mutationFn: () => api.post<WidgetDetail>(`${one(ws, id)}/archive`),
            onSuccess: refresh,
        }),
        duplicate: useMutation({
            mutationFn: () => api.post<WidgetDetail>(`${one(ws, id)}/duplicate`),
            onSuccess: () => refresh(),
        }),
        remove: useMutation({
            mutationFn: () => api.delete<{ ok: boolean }>(one(ws, id)),
            onSuccess: () => refresh(),
        }),
    };
}

/** Un mensaje de la prueba del chat en la vista previa: el visitante (`user`) o tu agente (`assistant`). */
export interface ChatTryMessage {
    role: 'user' | 'assistant';
    content: string;
}

/** Lo que responde la prueba (lo mismo que «Pruébalo» del agente; aquí solo se usa esto). */
export interface ChatTryResult {
    status: string;
    reply: string | null;
    handoff_reason: string | null;
    error?: { message: string } | null;
}

/**
 * Escribir en la vista previa del chat (0.26.0): el mismo `POST agent/sandbox` de «Pruébalo», con el borrador y el canal
 * web (las secciones y procedimientos de ese canal). Va aquí y no con `useSandbox` de `features/agent` para no cargar los
 * textos del agente con esta pantalla (docs/rendimiento.md §7.1).
 */
export function useChatTry(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (messages: ChatTryMessage[]) =>
            api.post<ChatTryResult>(`${wsPath(ws)}/agent/sandbox`, {
                messages,
                config: 'draft',
                situation: { channel: 'web' },
            }),
        // La prueba queda en el registro de turnos del agente, como la de «Pruébalo».
        onSuccess: () => void qc.invalidateQueries({ queryKey: ['ws', ws, 'agent'] }),
    });
}

/** La miniatura real de una plantilla de la galería (0.34.0, W11): el widget que crearía «Usar», pintado por el hub. */
export function useTemplatePreview(ws: string, key: string, enabled: boolean, page: 'product' | 'service' = 'product') {
    return useQuery({
        queryKey: onsiteKeys.templatePreview(ws, key, page),
        queryFn: ({ signal }) =>
            api.get<{ html: string | null; reason: 'bundles_missing' | 'not_available' | null }>(
                `${base(ws)}/templates/${encodeURIComponent(key)}/preview${page === 'service' ? '?page=service' : ''}`,
                signal,
            ),
        enabled,
        staleTime: 5 * 60_000,
        retry: false,
    });
}

/** Subir la imagen de un popup o formulario (0.34.0, W11): devuelve la URL pública que va en `design.image_url`. */
export function useUploadWidgetImage(ws: string, id: string) {
    return useMutation({
        mutationFn: (file: File) => {
            const form = new FormData();
            form.append('file', file);
            return postMultipart<{ url: string }>(`${one(ws, id)}/images`, form);
        },
    });
}
