import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { keys, wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/* Textos de consentimiento versionados y modo de consentimiento (cumplimiento.md §2, §3.1 y §3.3). */

/** Modo de cookies (cumplimiento.md §3.3): según el sitio, estricto o informado. */
export type ConsentMode = 'auto' | 'strict' | 'informed';

export interface ConsentText {
    kind: string;
    channel: 'whatsapp' | 'email' | (string & {});
    version: string;
    label: string;
    published_at: string | null;
}

export interface ConsentTextVersion {
    version: string;
    label: string;
    published_at: string | null;
}

/** Captura temprana del checkout (cumplimiento.md §3.2): apagada por defecto. */
export interface EarlyCaptureState {
    enabled: boolean;
    accepted_at: string | null;
    accepted_by: string | null;
}

export interface ConsentSettings {
    texts: ConsentText[];
    history: Record<string, ConsentTextVersion[]>;
    mode: ConsentMode;
    privacy_policy_url: string | null;
    early_capture: EarlyCaptureState;
    plugin_min_for_early_capture: string;
}

/** Límites de ConsentTextsController::store. */
export const TEXT_MIN = 20;
export const TEXT_MAX = 600;

const key = (ws: string) => ['ws', ws, 'consent-texts'] as const;

export function useConsentSettings(ws: string) {
    return useQuery({
        queryKey: key(ws),
        queryFn: ({ signal }) => api.get<ConsentSettings>(`${wsPath(ws)}/consent/texts`, signal),
    });
}

export function usePublishConsentText(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: { channel: string; body: string }) => api.post<ConsentSettings>(`${wsPath(ws)}/consent/texts`, data),
        onSuccess: (settings) => qc.setQueryData(key(ws), settings),
    });
}

export function useConsentMode(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (mode: ConsentMode) => api.put<ConsentSettings>(`${wsPath(ws)}/consent/mode`, { mode }),
        onSuccess: (settings) => {
            qc.setQueryData(key(ws), settings);
            void qc.invalidateQueries({ queryKey: [...key(ws), 'banners'] });
            void qc.invalidateQueries({ queryKey: keys.me });
        },
    });
}

export function useEarlyCapture(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: { enabled: boolean; accept_responsibility?: boolean }) => api.put<ConsentSettings>(`${wsPath(ws)}/consent/early-capture`, data),
        onSuccess: (settings) => qc.setQueryData(key(ws), settings),
    });
}

/* Reglas de envío a la vista y ajustables (0.34.0, revisión de módulos M10; `GET|PUT consent/sending-rules`). */

export interface SendingDay {
    /** 1 = lunes … 7 = domingo. */
    day: number;
    from: string | null;
    to: string | null;
}

export interface SendingCountry {
    country: string;
    /** Colombia y México tienen sus franjas; los demás usan el estándar de Colombia. */
    own_rules: boolean;
    timezone: string;
    contacts: number;
    days: SendingDay[];
    open_now: boolean;
    closed_reason: string | null;
    next_open: string | null;
    holidays: { date: string; name: string }[];
}

export interface SendingRules {
    country: string;
    timezone: string;
    countries: SendingCountry[];
    frequency: {
        per_day: number;
        per_week: number;
        one_channel_per_week: boolean;
        max_per_week: number;
        default_per_week: number;
        /** 0.47.0 (`ChatGuard`): no mandar promociones a quien tiene una queja abierta (7 días) ni mientras chatea (12 h). */
        skip_complaints?: boolean;
        pause_active_chat?: boolean;
    };
    week: { from: string; to: string; total: number; reasons: { reason: string; n: number }[]; last_week_total: number };
    waiting: { total: number; messages: number; campaigns: number; flows: number; next_at: string | null };
}

const rulesKey = (ws: string) => ['ws', ws, 'sending-rules'] as const;

export function useSendingRules(ws: string, enabled = true) {
    return useQuery({ queryKey: rulesKey(ws), queryFn: ({ signal }) => api.get<SendingRules>(`${wsPath(ws)}/consent/sending-rules`, signal), enabled });
}

export function useUpdateSendingRules(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: { marketing_per_week?: number; one_channel_per_week?: boolean; skip_complaints?: boolean; pause_active_chat?: boolean }) => api.put<SendingRules>(`${wsPath(ws)}/consent/sending-rules`, data),
        onSuccess: (rules) => qc.setQueryData(rulesKey(ws), rules),
    });
}

/* «Cuántos te dejan escribirles» (0.34.0, revisión de módulos M11; `GET consent/reach`). Solo cifras. */

export type ReachChannel = 'whatsapp' | 'email' | 'sms';

export interface ConsentReachChannel {
    channel: ReachChannel;
    /** Hay una cuenta activa de ese canal. */
    connected: boolean;
    granted: number;
    /** Del total de personas que cuentan. */
    pct: number;
    /** Personas con el dato (número o correo). */
    reachable: number;
    /** Tienen el dato y nunca se les pidió (no aceptaron, no dijeron que no ni están por confirmar). */
    missing: number;
    pending: number;
    granted_30d: number;
    revoked_30d: number;
    /** Ocho semanas, la más vieja primero. */
    weeks: { from: string; granted: number; revoked: number }[];
    /** Familia del origen (`form`, `checkout`, `whatsapp`…; `other` el resto), de más a menos. */
    sources: { source: string; n: number }[];
}

export type ReachTipKey = 'ask_in_chat' | 'capture_widget' | 'whatsapp_link' | 'import' | 'connect_email';

export interface ConsentReach {
    total: number;
    channels: ConsentReachChannel[];
    tips: { key: ReachTipKey; channel: ReachChannel | null; n: number | null }[];
}

export function useConsentReach(ws: string) {
    return useQuery({ queryKey: ['ws', ws, 'consent-reach'] as const, queryFn: ({ signal }) => api.get<ConsentReach>(`${wsPath(ws)}/consent/reach`, signal) });
}

/* El aviso de cookies de cada sitio (0.84.0, `GET consent/banners`). Solo cifras. */

export interface CookieSite {
    id: string;
    host: string;
    /** El aviso que tiene, o null si no vemos ninguno o es el nuestro. */
    banner: string | null;
    /**
     * Si se puede leer lo que responden: sí, no, el aviso es el nuestro (`own`) o no hay (`none`). En una web con la línea de código (0.95.0), `asks`: se
     * espera la respuesta de la plataforma (`banner`) o del aviso que tenga la web.
     */
    reads: 'yes' | 'no' | 'own' | 'none' | 'asks';
    mode: 'strict' | 'informed';
    /** Parte de las páginas vistas que se mide (0 a 1), o null si hay muy pocas. */
    measured: number | null;
    /** Nuestro aviso está encendido para esa web (0.95.0). */
    own: boolean;
    /** Se enciende aquí; con el plugin se enciende en su WordPress. */
    can_own: boolean;
    /** No vemos un aviso, pero su plugin es de antes y reconoce menos. */
    old_plugin: boolean;
}

export interface CookieBanners {
    days: number;
    sites: CookieSite[];
}

/** Bajo `consent-texts`: al cambiar el modo se vuelve a pedir, porque cambia a quién se mide. */
const bannersKey = (ws: string) => [...key(ws), 'banners'] as const;

export function useCookieBanners(ws: string) {
    return useQuery({
        queryKey: bannersKey(ws),
        queryFn: ({ signal }) => api.get<CookieBanners>(`${wsPath(ws)}/consent/banners`, signal),
    });
}

/** Nuestro aviso en una web con la línea de código (0.95.0). */
export function useOwnBanner(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ site, own }: { site: string; own: boolean }) => api.put<CookieBanners>(`${wsPath(ws)}/consent/banners/${site}`, { own }),
        onSuccess: (banners) => qc.setQueryData(bannersKey(ws), banners),
    });
}

/** Los canales que se muestran: WhatsApp y correo siempre; SMS solo si está conectado o ya hay permisos. */
export function visibleReachChannels(channels: ConsentReachChannel[]): ConsentReachChannel[] {
    return channels.filter((c) => c.channel !== 'sms' || c.connected || c.granted > 0);
}

/** A dónde lleva cada sugerencia, dentro del espacio de trabajo. */
export const REACH_TIP_PATHS: Record<ReachTipKey, string> = {
    ask_in_chat: 'bandeja',
    capture_widget: 'en-el-sitio',
    whatsapp_link: 'whatsapp-qr',
    import: 'contactos/importar',
    connect_email: 'conexiones?tarjeta=email',
};

/** Las barras de las semanas, en proporción a la semana con más movimiento (0 a 100). */
export function weekBars(weeks: ConsentReachChannel['weeks']): { from: string; granted: number; revoked: number }[] {
    const max = Math.max(1, ...weeks.map((w) => Math.max(w.granted, w.revoked)));
    return weeks.map((w) => ({ from: w.from, granted: Math.round((w.granted * 100) / max), revoked: Math.round((w.revoked * 100) / max) }));
}
