import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { isApiError } from '@/lib/api';
import { api } from '@/lib/api';
import type { ChannelAccount, Provider as ChannelProvider } from '@/features/channels/api';
import { type Destination, type DestinationsResponse, measurementKeys } from '@/features/measurement/api';

/* Conexiones con un clic (docs/auditoria-2026-11.md §6). Rutas en hub/routes/api/connections.php. */

export type ProviderKey = 'meta' | 'meta_whatsapp' | 'google' | 'tiktok' | 'linkedin';
export type RedirectProvider = Exclude<ProviderKey, 'meta_whatsapp'>;
export type ConnectionStatus = 'active' | 'expired' | 'error' | 'revoked';
export type ReturnTo = 'conexiones' | 'canales' | 'medicion' | 'agenda' | 'leads';

export interface Connection {
    id: string;
    provider: ProviderKey;
    kind: 'workspace' | 'whatsapp' | 'calendar';
    status: ConnectionStatus;
    account_name: string | null;
    scopes: string[];
    uses: string[];
    whatsapp: { waba_id: string | null; coexistence: boolean } | null;
    /** LinkedIn (0.66.0): lo autorizado, lo elegido y los productos de la app que faltan. */
    linkedin?: LinkedInInfo | null;
    expires_at: string | null;
    connected_at: string | null;
    last_error: string | null;
    used_by: {
        destinations: { id: string; platform: string; name: string | null; status: string }[];
        channels: {
            id: string;
            channel: string;
            name: string;
            identity: string | null;
            external_id: string | null;
            status: string;
            last_error: string | null;
            /** Coexistencia: avance de la copia del historial de la app de WhatsApp Business. */
            history: { progress: number; messages: number; declined: boolean } | null;
        }[];
    };
}

export interface ProviderInfo {
    key: ProviderKey;
    configured: boolean;
    missing: string[];
    redirect_uri: string | null;
    /** LinkedIn: la dirección del webhook de Lead Sync y los productos que se piden, para la guía de la app. */
    guide?: { webhook_url: string; products: string[] } | null;
    connections: Connection[];
}

/** Lo que LinkedIn autorizó (cuentas publicitarias y páginas de empresa) y lo que se eligió, por URN. */
export interface LinkedInInfo {
    ad_accounts: { urn: string; name: string }[];
    pages: { urn: string; name: string }[];
    ad_account: string | null;
    page: string | null;
    /** Lo que no se concedió porque la app no tiene el producto: `use` = leads | conversions | comments. */
    missing_products: { use: string; product: string }[];
    assets_error: string | null;
    /** Hasta cuándo sirve el refresh token (un año desde la primera autorización). */
    reconnect_by: string | null;
}

export interface LinkedInAssets {
    ad_accounts: { id: string; urn: string; name: string; currency: string | null; status: string | null; test: boolean }[];
    pages: { id: string; urn: string; name: string }[];
    ad_account: string | null;
    page: string | null;
}

export interface ConnectionsResponse {
    providers: ProviderInfo[];
    calendar_connections: number;
    /** De esas, las que hay que volver a conectar (0.77.0). */
    calendar_problems?: number;
}

export type MetaAdsCode = 'ads_scope' | 'ads_none_picked' | 'ads_access';

export interface MetaAssets {
    ad_accounts: { id: string; name: string; currency: string | null }[];
    datasets: { id: string; name: string; ad_account_id: string }[];
    pages: { id: string; name: string; instagram: { id: string; username: string | null } | null }[];
    /** Lo que Meta no entregó (0.52.1): las cuentas publicitarias o las páginas, con su mensaje. */
    /** `code` (0.59.2) dice por qué faltan los anuncios: sin el permiso, sin cuenta elegida o Meta los negó. */
    problems?: { part: 'ads' | 'pages'; message: string; code?: MetaAdsCode }[];
    /** Permisos que le faltan a la conexión para cada canal de la bandeja. */
    missing?: { messenger: string[]; instagram: string[] };
}

export interface GoogleAssets {
    ads_customers: { id: string; name: string; manager: boolean; currency: string | null; login_customer_id: string | null }[];
    properties: { id: string; name: string; account: string }[];
    /** Lo que Google no entregó (0.77.0): las cuentas de Ads o las propiedades de Analytics, con su motivo. */
    problems?: { part: 'ads' | 'analytics'; message: string }[];
    scopes: { ads: boolean; data_manager: boolean; analytics: boolean };
}

export interface TikTokAssets {
    advertisers: { id: string; name: string }[];
}

export interface Option {
    id: string;
    name: string;
}

export interface WhatsAppStart {
    state: string;
    app_id: string;
    config_id: string;
    graph_version: string;
    version: string;
}

export interface WhatsAppPhone {
    id: string;
    display_phone_number: string | null;
    verified_name: string | null;
    is_on_biz_app: boolean;
    /** Ya funciona en la API de WhatsApp (con esta app o con otra): no se vuelve a registrar (0.69.0). */
    on_api?: boolean;
}

/** Lo que se puede hacer con cada número de una cuenta conectada (0.69.0, `GET connections/{id}/whatsapp-phones`). */
export type WhatsAppPhoneState = 'connected' | 'elsewhere' | 'in_app' | 'on_api' | 'new';

export interface WabaPhone {
    id: string;
    display_phone_number: string | null;
    verified_name: string | null;
    quality_rating: string | null;
    state: WhatsAppPhoneState;
    account_status: string | null;
}

export interface WabaPhones {
    data: WabaPhone[];
    waba_id: string;
    /** Las otras apps de Meta que reciben los avisos de la cuenta; null si Meta no respondió. */
    other_apps: { id: string; name: string | null }[] | null;
}

/**
 * Lo que la SPA manda al hub al volver de la ventana de Meta (0.69.2): el código siempre; la cuenta, el número y el
 * negocio solo si la ventana los dijo (si no, el hub saca la cuenta de los permisos del token). `window_event` y
 * `window_keys` (los nombres de los campos del mensaje, nunca sus valores) quedan en la auditoría.
 */
export interface WhatsAppCompleteBody {
    state: string;
    code: string;
    event: string | null;
    waba_id?: string;
    waba_ids?: string[];
    phone_number_id?: string;
    business_id?: string;
    is_on_biz_app?: boolean;
    window_event: string | null;
    window_keys: string[];
}

export interface WhatsAppComplete {
    connection: Connection;
    data: ChannelAccount | null;
    phones: WhatsAppPhone[];
}

/** Google pide confirmar el aviso de recolección de datos de la propiedad antes de crear la clave (0.59.2). */
export const GA4_ACKNOWLEDGEMENT = 'ga4_acknowledgement';

/** El `reason` de una respuesta de error del hub, si lo trae. */
export function errorReason(e: unknown): string | null {
    if (!isApiError(e) || typeof e.body !== 'object' || e.body === null) return null;
    const reason = (e.body as { reason?: unknown }).reason;
    return typeof reason === 'string' ? reason : null;
}

export type MeasurementChoice = Partial<
    Record<
        | 'dataset_id'
        | 'ad_account_id'
        | 'ads_customer_id'
        | 'ads_login_customer_id'
        | 'conversion_action_purchase'
        | 'conversion_action_lead'
        | 'conversion_action_lead_qualified'
        | 'conversion_action_lead_won'
        | 'conversion_action_contact'
        | 'ga4_stream'
        | 'advertiser_id'
        | 'pixel_code',
        string | null
    >
>;

/** Motivo corto que manda el hub con cada error de conexión (`reason`). */
export function connectionReason(error: unknown): string | null {
    if (!isApiError(error) || typeof error.body !== 'object' || error.body === null) return null;
    const reason = (error.body as { reason?: unknown }).reason;
    return typeof reason === 'string' ? reason : null;
}

const base = (ws: string) => `${wsPath(ws)}/connections`;
export const connectionKeys = {
    all: (ws: string) => ['ws', ws, 'connections'] as const,
    assets: (ws: string, id: string, params: Record<string, string>) => ['ws', ws, 'connections', id, 'assets', params] as const,
    wabaPhones: (ws: string, id: string) => ['ws', ws, 'connections', id, 'whatsapp-phones'] as const,
};

export function useConnections(ws: string) {
    return useQuery({ queryKey: connectionKeys.all(ws), queryFn: ({ signal }) => api.get<ConnectionsResponse>(base(ws), signal) });
}

/** Lo que cambia al conectar: las conexiones, los canales y los destinos de Medición. */
function useInvalidate(ws: string) {
    const qc = useQueryClient();
    return () =>
        Promise.all([
            qc.invalidateQueries({ queryKey: connectionKeys.all(ws) }),
            qc.invalidateQueries({ queryKey: ['ws', ws, 'channels'] }),
            qc.invalidateQueries({ queryKey: ['ws', ws, 'measurement'] }),
        ]);
}

/** Pide la URL de consentimiento y navega a ella (la vuelta trae ?conexion=…&estado=…). */
export function useStartConnection(ws: string) {
    return useMutation({
        mutationFn: ({ provider, returnTo }: { provider: RedirectProvider; returnTo?: ReturnTo }) =>
            api.post<{ url: string }>(`${base(ws)}/${provider}/start`, { return: returnTo ?? 'conexiones' }),
        onSuccess: ({ url }) => window.location.assign(url),
    });
}

/** Estado que avisa el hub (ConnectionAlerts): vence en 7 días o menos, vence mañana, venció, Meta desconectó la cuenta o lleva horas reconectándola (0.75.0). */
export type AlertState =
    | 'expires_7d'
    | 'expires_1d'
    | 'expired'
    | 'disconnected'
    | 'reconnecting'
    | 'ai_key'
    /** 0.77.0: conectado, pero no está enviando (la clave, el saldo, el celular…), o Meta le puso una restricción. */
    | 'problem'
    | 'restricted'
    /** Una página o cuenta de anuncios dejó de traer leads (0.80.0). */
    | 'lead_ads'
    | 'low_balance'
    /** 0.87.0: otro asistente (por ejemplo, el agente de IA de Meta) contesta los chats del número; se cambia en Meta. */
    | 'other_assistant'
    /** 0.96.0: a una dirección que recibe correos dejó de llegarle lo de siempre; `message` dice desde cuándo y dónde mirar el reenvío. */
    | 'mail_quiet'
    /** 0.90.0: una hoja de Google dejó de llenarse; `message` dice por qué y el botón que la arregla está en su tarjeta. */
    | 'sheet';

export interface ConnectionAlert {
    /**
     * `ai` (0.77.0): la clave de IA del negocio dejó de servir; se arregla en Ajustes → IA. `leads` (0.80.0): una página o cuenta de
     * anuncios dejó de traer leads. `sheet` (0.90.0): una hoja de Google que se detuvo (`id` es la hoja).
     */
    kind: 'connection' | 'channel' | 'ai' | 'leads' | 'sheet';
    id: string;
    /** `microsoft` solo en el calendario de una persona de la agenda (0.60.0); los de IA, en `kind = ai`. */
    provider: ProviderKey | 'microsoft' | 'anthropic' | 'openai' | 'gemini' | 'openrouter' | 'mailbox' | ChannelProvider;
    /** De la conexión: del espacio de trabajo, de WhatsApp o del calendario de una persona; de una cuenta: su canal. */
    subject: 'workspace' | 'whatsapp' | 'calendar' | 'messenger' | 'instagram' | 'email' | 'sms' | 'ai' | 'leads' | 'sheets';
    state: AlertState;
    name: string | null;
    expires_at: string | null;
    message: string | null;
}

/** Lo que vence o se cayó, para el aviso con «Reconectar» del Inicio y de Conexiones. */
export function useConnectionAlerts(ws: string, enabled = true) {
    return useQuery({
        queryKey: [...connectionKeys.all(ws), 'alerts'] as const,
        queryFn: ({ signal }) => api.get<{ data: ConnectionAlert[] }>(`${base(ws)}/alerts`, signal),
        enabled,
        staleTime: 60_000,
    });
}

export function useConnectionAssets<T>(ws: string, id: string | null, params: Record<string, string> = {}, enabled = true) {
    const search = new URLSearchParams(params).toString();
    return useQuery({
        queryKey: connectionKeys.assets(ws, id ?? '-', params),
        queryFn: ({ signal }) => api.get<T>(`${base(ws)}/${id ?? ''}/assets${search ? `?${search}` : ''}`, signal),
        enabled: id !== null && enabled,
        retry: false,
        staleTime: 60_000,
    });
}

export function useUseForMeasurement(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, ...body }: MeasurementChoice & { id: string; ga4_acknowledge?: boolean }) => api.post<{ destination: Destination }>(`${base(ws)}/${id}/measurement`, body),
        onSuccess: invalidate,
    });
}

export function useUseForSocial(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, channel, page_id }: { id: string; channel: 'messenger' | 'instagram'; page_id: string }) =>
            api.post<{ data: ChannelAccount }>(`${base(ws)}/${id}/social`, { channel, page_id }),
        onSuccess: invalidate,
    });
}

/** LinkedIn: la cuenta publicitaria (leads y conversiones) y la página de empresa (comentarios) que usa la conexión. */
export function useChooseLinkedIn(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, ad_account, page }: { id: string; ad_account: string | null; page: string | null }) =>
            api.post<{ data: Connection }>(`${base(ws)}/${id}/linkedin`, { ad_account, page }),
        onSuccess: invalidate,
    });
}

export function useCheckConnection(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({ mutationFn: (id: string) => api.post<{ data: Connection }>(`${base(ws)}/${id}/check`), onSettled: invalidate });
}

export function useDisconnectConnection(ws: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({ mutationFn: (id: string) => api.delete<{ ok: true }>(`${base(ws)}/${id}`), onSuccess: invalidate });
}

export function useWhatsAppSignupApi(ws: string) {
    const invalidate = useInvalidate(ws);
    return {
        start: useMutation({ mutationFn: () => api.post<WhatsAppStart>(`${base(ws)}/meta_whatsapp/start`) }),
        complete: useMutation({
            mutationFn: (body: WhatsAppCompleteBody) =>
                api.post<WhatsAppComplete>(`${base(ws)}/meta_whatsapp/complete`, body),
            onSuccess: invalidate,
        }),
        abandon: useMutation({
            mutationFn: (body: { state: string; event: 'CANCEL' | 'ERROR'; current_step?: string; error_code?: string; session_id?: string }) =>
                api.post<{ ok: true }>(`${base(ws)}/meta_whatsapp/abandon`, body),
        }),
        chooseNumber: useMutation({
            mutationFn: ({ id, phone_number_id }: { id: string; phone_number_id: string }) =>
                api.post<{ data: ChannelAccount }>(`${base(ws)}/${id}/whatsapp-number`, { phone_number_id }),
            onSuccess: invalidate,
        }),
    };
}

/** Los números de una cuenta de WhatsApp conectada, solo mientras el diálogo está abierto (0.69.0). */
export function useWabaPhones(ws: string, connectionId: string | null) {
    return useQuery({
        queryKey: connectionKeys.wabaPhones(ws, connectionId ?? '-'),
        queryFn: ({ signal }) => api.get<WabaPhones>(`${base(ws)}/${connectionId ?? ''}/whatsapp-phones`, signal),
        enabled: connectionId !== null,
        staleTime: 30_000,
    });
}

/**
 * Los destinos de Medición (para el estado de las tarjetas de anuncios), con la misma clave de caché que Anuncios y
 * conversiones: entrar a una pantalla después de la otra no repite la consulta. Solo si el rol ve los tableros.
 */
export function useAdDestinations(ws: string, enabled: boolean) {
    return useQuery({
        queryKey: measurementKeys.destinations(ws),
        queryFn: ({ signal }) => api.get<DestinationsResponse>(`${wsPath(ws)}/measurement/destinations`, signal),
        enabled,
    });
}
