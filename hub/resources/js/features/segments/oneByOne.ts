import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { TodayLastMessage } from '@/features/today/types';

/*
 * «Escribirles uno por uno» (0.27.0, K4): formas de la API de routes/api/segments.php (`one-by-one`), los hooks y la
 * lógica pura (probada en oneByOne.test.tsx). La misma lista sirve para un grupo (`sg_…`) y para las listas de la
 * tienda de «Hoy» (`next_purchase`, `vip_risk`).
 */

export type OneByOneMode = 'text' | 'template' | 'email' | 'none';

/** Por dónde saldría el mensaje: texto en el chat (ventana abierta), plantilla de WhatsApp o correo. */
export interface OneByOneReach {
    mode: OneByOneMode;
    channel: string | null;
    reason: string | null;
}

/** `SendPolicy::check()` sin reservar: consentimiento, horario legal, ventana y frecuencia. */
export interface OneByOnePolicy {
    status: 'allow' | 'defer' | 'deny';
    reason: string | null;
    until: string | null;
}

export interface OneByOneFacts {
    orders_count: number;
    last_order_at: string | null;
    expected_next_order_at: string | null;
    churn_band: string | null;
    rfm_segment: string | null;
}

export interface OneByOneItem {
    contact: { id: string; name: string | null };
    last_message: TodayLastMessage | null;
    reach: OneByOneReach;
    policy: OneByOnePolicy;
    facts: OneByOneFacts;
    /** Ya le escribiste desde esta lista (se recuerda 7 días). */
    sent: { at: string | null; channel: string | null } | null;
    /** Solo en «Ventas que se quedaron en los chats» (0.50.0): qué se quedó, cuánto valía y por qué. */
    lost?: OneByOneLost | null;
}

/** La venta que se quedó (`OneByOneList::lost`): la causa, el valor y de dónde sale, la señal, el chat y el pedido. */
export interface OneByOneLost {
    cause: 'no_reply' | 'unpaid_order' | 'cart_sent' | 'slow_reply' | 'complaint' | 'went_quiet';
    value: string | null;
    value_source: 'order' | 'cart' | 'lead' | 'average' | null;
    signal_at: string;
    conversation_id: string;
    order_number: string | null;
    pay_url: boolean;
}

export interface OneByOneResponse {
    items: OneByOneItem[];
    total: number;
    page: number;
    per_page: number;
    pages: number;
    source: { key: string; label: string };
}

export interface OneByOneSuggestion {
    text: string | null;
    source: 'ai' | 'fallback';
    reason: string | null;
    reach: OneByOneReach;
}

export interface OneByOneSendResult {
    status: 'queued' | 'duplicate' | 'deferred' | 'denied';
    message_id: string | null;
    until: string | null;
    reason: string | null;
    channel: string | null;
    mode: OneByOneMode;
}

export const oneByOneKeys = {
    all: (ws: string) => ['ws', ws, 'one-by-one'] as const,
    list: (ws: string, source: string, page: number) => ['ws', ws, 'one-by-one', 'list', source, page] as const,
    suggestion: (ws: string, source: string, contact: string) => ['ws', ws, 'one-by-one', 'suggest', source, contact] as const,
};

export function useOneByOne(ws: string, source: string, page: number, enabled = true) {
    return useQuery({
        queryKey: oneByOneKeys.list(ws, source, page),
        enabled: enabled && source !== '',
        placeholderData: keepPreviousData,
        queryFn: ({ signal }) => api.get<OneByOneResponse>(`${wsPath(ws)}/one-by-one?source=${encodeURIComponent(source)}&page=${page}`, signal),
    });
}

/** El mensaje sugerido de una persona: solo se pide al abrirla (el servidor guarda 12 h lo que escribió la IA). */
export function useOneByOneSuggestion(ws: string, source: string, contact: string, enabled: boolean) {
    return useQuery({
        queryKey: oneByOneKeys.suggestion(ws, source, contact),
        enabled,
        staleTime: 30 * 60_000,
        retry: false,
        queryFn: () => api.post<OneByOneSuggestion>(`${wsPath(ws)}/one-by-one/suggest`, { source, contact }),
    });
}

export function useSendOneByOne(ws: string, source: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: { contact: string; text: string; client_id: string }) => api.post<OneByOneSendResult>(`${wsPath(ws)}/one-by-one/send`, { source, ...input }),
        onSettled: () => {
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'one-by-one', 'list', source] });
        },
    });
}

/** Lo que se ve de cada persona: ya le escribiste, se le puede escribir, más tarde (horario legal) o no se puede. */
export type RowState = 'sent' | 'ready' | 'later' | 'blocked';

export const ROW_STATES: RowState[] = ['ready', 'later', 'blocked', 'sent'];

export function rowState(item: Pick<OneByOneItem, 'sent' | 'reach' | 'policy'>): RowState {
    if (item.sent) return 'sent';
    if (item.reach.mode === 'none' || item.policy.status === 'deny') return 'blocked';
    return item.policy.status === 'defer' ? 'later' : 'ready';
}

/** Cuántas personas de la página hay en cada estado, para los filtros. */
export function countByState(items: OneByOneItem[]): Record<RowState, number> {
    const counts: Record<RowState, number> = { ready: 0, later: 0, blocked: 0, sent: 0 };
    for (const item of items) counts[rowState(item)] += 1;
    return counts;
}

/** Motivos con texto propio en `segments.oneByOne.why.*`; los demás dicen `other`. */
export const WHY_REASONS = [
    'no_template',
    'no_channel',
    // 0.59.0: tiene WhatsApp o correo, pero el negocio no tiene ese canal conectado.
    'no_account',
    'no_contact',
    'window_closed',
    'no_consent',
    'no_address',
    'suppressed',
    'unsubscribed',
    'excluded_registry',
    'contact_blocked',
    'not_customer',
    'outside_hours',
    'sunday',
    'holiday',
    'frequency_day',
    'frequency_week',
    'frequency_channel_week',
    'frequency_preference',
    // 0.47.0 (`ChatGuard`): una queja abierta o un chat en curso.
    'open_complaint',
    // 0.91.0: tiene abierta una queja, un reclamo, una devolución o una garantía.
    'open_case',
    'active_chat',
    'meta_marketing_limit',
    'channel_unavailable',
    'quality_low',
    'template_other_number',
    'unofficial_marketing',
    'channel_no_marketing',
    'outside_human_agent_window',
    // Lo contesta otro asistente conectado al mismo número (0.87.0).
    'other_assistant',
] as const;

/** Por qué no se le puede escribir ahora (o null si sí): la clave del texto. */
export function whyKey(item: Pick<OneByOneItem, 'sent' | 'reach' | 'policy'>): string | null {
    const state = rowState(item);
    if (state === 'ready' || state === 'sent') return null;
    const reason = item.reach.mode === 'none' ? item.reach.reason : item.policy.reason;
    return `segments.oneByOne.why.${reason && (WHY_REASONS as readonly string[]).includes(reason) ? reason : 'other'}`;
}

/** Una variable de plantilla de WhatsApp va en una línea y hasta 400 caracteres (`ReactivationWriter::TEMPLATE_MAX`). */
export const TEMPLATE_MAX = 400;

export function maxLength(mode: OneByOneMode): number {
    return mode === 'template' ? TEMPLATE_MAX : 1000;
}

/** ¿Se puede enviar este texto? Con texto, dentro del largo y si a la persona se le puede escribir ahora. */
export function canSendRow(item: Pick<OneByOneItem, 'sent' | 'reach' | 'policy'>, text: string, mode: OneByOneMode = item.reach.mode): boolean {
    const trimmed = text.trim();
    return rowState(item) === 'ready' && mode !== 'none' && trimmed.length > 0 && trimmed.length <= maxLength(mode);
}

/** La ruta de la lista de un grupo. */
export function oneByOnePath(ws: string, segmentId: string): string {
    return `/w/${ws}/segmentos/${segmentId}/uno-por-uno`;
}
