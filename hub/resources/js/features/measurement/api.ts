import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { periodDates } from './adChats';
import type { FxMeta } from '@/components/ui/fx-note';
import type { SpendNote } from '@/components/ui/spend-note';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/* Tipos y consultas de Medición (M06). Rutas en hub/routes/api/measurement.php. */

export type Platform = 'meta' | 'google' | 'tiktok' | 'linkedin';
export type DestinationMode = 'server_only' | 'with_pixel' | 'full';
/** `processing`: Google la recibió y aún no dice si la cuenta; `not_counted`: la leyó y no venía de un anuncio (0.80.0). */
export type DeliveryStatus = 'delivered' | 'processing' | 'not_counted' | 'retrying' | 'failed' | 'skipped';

export interface Destination {
    id: string;
    platform: Platform;
    name: string | null;
    mode: DestinationMode;
    pixel_id: string | null;
    events_enabled: string[];
    /** Lo que de verdad sale con lo que hay configurado, y a lo que le falta su acción o su regla (0.80.0). */
    events_sent: string[];
    events_missing: string[];
    test_event_code: string | null;
    status: 'active' | 'paused';
    last_error: string | null;
    last_delivered_at: string | null;
    /** Cada envío por separado, y al final el gasto (0.77.0). */
    parts: DestinationPart[];
    credentials: Record<string, string | null>;
    endpoints: Record<string, boolean>;
    spend_import: boolean;
    /** Conexión con un clic que da los tokens (Conexiones), o null si los datos se pegaron a mano. */
    connection: { id: string; provider: string; status: string; account_name: string | null } | null;
    /** LinkedIn (0.66.0): la regla de conversión elegida para cada evento (null si falta). */
    linkedin?: { slots: LinkedInSlot[] } | null;
    created_at: string | null;
}

export interface DestinationPart {
    /** El envío (`ga4`, `google_data_manager`, `meta_capi`…) o `spend`, el gasto que se trae. */
    key: string;
    error: string | null;
    delivered_at: string | null;
    /** Lo último que Google recibió, aunque todavía no diga si lo cuenta (0.80.0). */
    sent_at?: string | null;
    /** El último día de gasto que ya se trajo (AAAA-MM-DD). */
    until: string | null;
}

/** Un evento de LinkedIn: su tipo, los eventos de Imagina Growth que lo envían y el ID de la regla elegida. */
export interface LinkedInSlot {
    key: string;
    type: string;
    label: string;
    events: string[];
    rule: string | null;
}

/** Una regla de conversión de la Conversions API en la cuenta publicitaria de LinkedIn. */
export interface LinkedInRule {
    id: string;
    urn: string;
    name: string;
    type: string;
    enabled: boolean;
}

export interface CatalogEvent {
    event: string;
    meta?: string;
    google?: string;
    tiktok?: string;
    linkedin?: string;
    default: boolean;
}

export interface DestinationsResponse {
    destinations: Destination[];
    events: CatalogEvent[];
}

export interface DeliveryRow {
    at: string;
    destination_id: string | null;
    platform: Platform;
    target: string;
    conversion: string;
    source_event: string;
    event_id: string;
    status: DeliveryStatus;
    http_status: number;
    error: string | null;
    error_code: string | null;
    match_keys: string[];
    attempt: number;
    final: boolean;
    test: boolean;
}

export interface DeliveriesResponse {
    data: DeliveryRow[];
    page: number;
    per_page: number;
    has_more: boolean;
}

export interface QualityStats {
    total: number;
    delivered: number;
    failed: number;
    retrying: number;
    /** Las recibidas que Google no ha confirmado y las que no venían de un anuncio (0.80.0). */
    waiting: number;
    not_counted: number;
    email_rate: number | null;
    phone_rate: number | null;
    click_id_rate: number | null;
    browser_id_rate: number | null;
    external_id_rate: number | null;
    last_errors: { at: string; conversion: string; message: string; code: string }[];
}

export interface QualityResponse {
    days: number;
    destinations: Record<string, QualityStats>;
}

export interface SpendRow {
    platform: Platform;
    currency: string;
    spend: string;
    impressions?: number;
    clicks?: number;
    campaign_id?: string;
    campaign_name?: string | null;
}

export interface SpendResponse {
    from: string;
    to: string;
    /** Las redes a las que les faltan días de este periodo (0.75.0). */
    notes: SpendNote[];
    by_platform: SpendRow[];
    by_campaign: SpendRow[];
    daily: { date: string; platform: Platform; currency: string; spend: string }[];
}

/** Lo que vendieron los chats de un anuncio o una campaña (GET measurement/ad-chats, `AdChatsReport`). */
export interface AdChatsSales {
    revenue: string;
    orders: number;
}

export interface AdChatsRow {
    id: string | null;
    name: string | null;
    /** null si falta la tasa de cambio de algún día. */
    spend: string | null;
    chats: number;
    sales: AdChatsSales;
    /** Ventas ÷ gasto; null sin gasto o con el periodo a medias. */
    return: number | null;
}

export interface AdChatsCampaign extends AdChatsRow {
    ads: AdChatsRow[];
}

export interface AdChatsResponse {
    currency: string;
    from: string;
    to: string;
    window_days: number;
    has_spend: boolean;
    missing_rate: boolean;
    /** Desde y hasta cuándo hay gasto de Meta si no cubre el periodo; así no hay retorno (0.75.0). */
    notes: SpendNote[];
    /** La tasa y la fuente cuando algún gasto venía en otra moneda; null si no hubo que convertir (revisión 2026-12). */
    fx: FxMeta | null;
    totals: { spend: string | null; chats: number; sales: AdChatsSales; return: number | null };
    campaigns: AdChatsCampaign[];
    /** Cuántas campañas hay; el hub manda las 200 que más venden (0.84.0). */
    campaigns_total?: number;
    unidentified: { chats: number; sales: AdChatsSales };
}

export interface DestinationInput {
    platform?: Platform;
    name?: string | null;
    mode?: DestinationMode;
    events_enabled?: string[] | null;
    test_event_code?: string | null;
    status?: 'active' | 'paused';
    credentials?: Record<string, string>;
    /** Los datos públicos que se quitan (0.80.0): vacío en `credentials` conserva lo guardado. */
    clear?: string[];
}

export interface TestResponse {
    ok: boolean;
    results: { target: string | null; ok: boolean; message: string }[];
}

/** Los avisos a Meta de los chats de anuncios de WhatsApp (GET measurement/whatsapp-ads, 0.75.0). */
export interface WhatsAppAds {
    /** Hay un número oficial de WhatsApp conectado. */
    available: boolean;
    enabled: boolean;
    missing_permission: boolean;
    /** false si la bitácora de envíos no respondió: no se sabe cuál fue el último. */
    log: boolean;
    last_delivered_at: string | null;
    last_event: string | null;
    delivered_30d: number;
    last_error: string | null;
    last_error_at: string | null;
}

const m = (ws: string) => `${wsPath(ws)}/measurement`;

export const measurementKeys = {
    destinations: (ws: string) => ['ws', ws, 'measurement', 'destinations'] as const,
    whatsappAds: (ws: string) => ['ws', ws, 'measurement', 'whatsapp-ads'] as const,
    quality: (ws: string, days: number) => ['ws', ws, 'measurement', 'quality', days] as const,
    deliveries: (ws: string, filters: DeliveryFilters) => ['ws', ws, 'measurement', 'deliveries', filters] as const,
    spend: (ws: string, days: number) => ['ws', ws, 'measurement', 'spend', days] as const,
    adChats: (ws: string, days: number) => ['ws', ws, 'measurement', 'ad-chats', days] as const,
};

export interface DeliveryFilters {
    platform: Platform | '';
    status: DeliveryStatus | '';
    destination: string;
    days: number;
    page: number;
}

function query(params: Record<string, string | number>): string {
    const search = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) {
        if (value !== '' && value !== 0) {
            search.set(key, String(value));
        }
    }
    const s = search.toString();
    return s === '' ? '' : `?${s}`;
}

export function useDestinations(ws: string) {
    return useQuery({ queryKey: measurementKeys.destinations(ws), queryFn: ({ signal }) => api.get<DestinationsResponse>(`${m(ws)}/destinations`, signal) });
}

export function useWhatsAppAds(ws: string) {
    return useQuery({ queryKey: measurementKeys.whatsappAds(ws), queryFn: ({ signal }) => api.get<WhatsAppAds>(`${m(ws)}/whatsapp-ads`, signal) });
}

export function useSaveWhatsAppAds(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (enabled: boolean) => api.put<WhatsAppAds>(`${m(ws)}/whatsapp-ads`, { enabled }),
        onSuccess: (data) => qc.setQueryData(measurementKeys.whatsappAds(ws), data),
    });
}

export function useQuality(ws: string, days: number) {
    return useQuery({ queryKey: measurementKeys.quality(ws, days), queryFn: ({ signal }) => api.get<QualityResponse>(`${m(ws)}/quality${query({ days })}`, signal) });
}

export function useDeliveries(ws: string, filters: DeliveryFilters) {
    return useQuery({
        queryKey: measurementKeys.deliveries(ws, filters),
        queryFn: ({ signal }) => api.get<DeliveriesResponse>(`${m(ws)}/deliveries${query({ ...filters })}`, signal),
        placeholderData: keepPreviousData,
    });
}

/** Del anuncio al chat y a la venta: los últimos `days` días hasta hoy (en la zona del negocio, la arma el hub). */
export function useAdChats(ws: string, days: number, timeZone: string) {
    return useQuery({
        queryKey: measurementKeys.adChats(ws, days),
        queryFn: ({ signal }) => api.get<AdChatsResponse>(`${m(ws)}/ad-chats${query({ ...periodDates(days, timeZone) })}`, signal),
        placeholderData: keepPreviousData,
    });
}

/**
 * El gasto de los últimos `days` días con **los mismos** días que «Chats y ventas» (`periodDates`: hasta hoy, en la fecha
 * del negocio). Antes iba hasta ayer y en UTC, y las dos pestañas daban gastos distintos para «30 días» (0.44.1).
 */
export function useSpend(ws: string, days: number, timeZone: string) {
    return useQuery({
        queryKey: measurementKeys.spend(ws, days),
        queryFn: ({ signal }) => api.get<SpendResponse>(`${m(ws)}/spend${query({ ...periodDates(days, timeZone) })}`, signal),
    });
}

export function useSaveDestination(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, input }: { id: string | null; input: DestinationInput }) =>
            id === null ? api.post<Destination>(`${m(ws)}/destinations`, input) : api.patch<Destination>(`${m(ws)}/destinations/${encodeURIComponent(id)}`, input),
        onSuccess: () => qc.invalidateQueries({ queryKey: measurementKeys.destinations(ws) }),
    });
}

export function useDeleteDestination(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete(`${m(ws)}/destinations/${encodeURIComponent(id)}`),
        onSuccess: () => qc.invalidateQueries({ queryKey: measurementKeys.destinations(ws) }),
    });
}

export function useTestDestination(ws: string) {
    return useMutation({ mutationFn: (id: string) => api.post<TestResponse>(`${m(ws)}/destinations/${encodeURIComponent(id)}/test`, {}) });
}

/** Campos de credenciales por plataforma; `secret` = no vuelve del servidor. */
export const CREDENTIAL_FIELDS: Record<Platform, { key: string; secret: boolean; required?: boolean; group: 'conversions' | 'google_ads' | 'spend' }[]> = {
    meta: [
        // Con el píxel o con la cuenta publicitaria alcanza (0.77.0): el hub dice cuál falta si no va ninguno.
        { key: 'dataset_id', secret: false, group: 'conversions' },
        { key: 'access_token', secret: true, required: true, group: 'conversions' },
        { key: 'ad_account_id', secret: false, group: 'spend' },
        { key: 'ads_access_token', secret: true, group: 'spend' },
    ],
    google: [
        { key: 'measurement_id', secret: false, group: 'conversions' },
        { key: 'api_secret', secret: true, group: 'conversions' },
        { key: 'ads_customer_id', secret: false, group: 'google_ads' },
        { key: 'ads_login_customer_id', secret: false, group: 'google_ads' },
        { key: 'conversion_action_purchase', secret: false, group: 'google_ads' },
        { key: 'conversion_action_lead', secret: false, group: 'google_ads' },
        { key: 'conversion_action_lead_qualified', secret: false, group: 'google_ads' },
        { key: 'conversion_action_lead_won', secret: false, group: 'google_ads' },
        { key: 'conversion_action_contact', secret: false, group: 'google_ads' },
        { key: 'oauth_client_id', secret: false, group: 'google_ads' },
        { key: 'oauth_client_secret', secret: true, group: 'google_ads' },
        { key: 'oauth_refresh_token', secret: true, group: 'google_ads' },
        { key: 'ads_developer_token', secret: true, group: 'spend' },
    ],
    tiktok: [
        { key: 'pixel_code', secret: false, required: true, group: 'conversions' },
        { key: 'access_token', secret: true, required: true, group: 'conversions' },
        { key: 'advertiser_id', secret: false, group: 'spend' },
        { key: 'ads_access_token', secret: true, group: 'spend' },
    ],
    // LinkedIn solo con la conexión: la cuenta sale de Conexiones y las reglas se eligen en la tarjeta del destino.
    linkedin: [],
};

/** Las reglas de conversión de LinkedIn del destino (GET) y crear la de un evento (POST, queda elegida). */
export function useLinkedInRules(ws: string, destination: string, enabled: boolean) {
    return useQuery({
        queryKey: [...measurementKeys.destinations(ws), destination, 'linkedin-rules'] as const,
        queryFn: ({ signal }) => api.get<{ data: LinkedInRule[]; slots: LinkedInSlot[] }>(`${m(ws)}/destinations/${encodeURIComponent(destination)}/linkedin-rules`, signal),
        enabled,
        retry: false,
        staleTime: 60_000,
    });
}

export function useCreateLinkedInRule(ws: string, destination: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (slot: string) => api.post<{ rule: LinkedInRule; destination: Destination }>(`${m(ws)}/destinations/${encodeURIComponent(destination)}/linkedin-rules`, { slot }),
        onSuccess: () => qc.invalidateQueries({ queryKey: measurementKeys.destinations(ws) }),
    });
}
