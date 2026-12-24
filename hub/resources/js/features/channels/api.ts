import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { postMultipart } from '@/features/contacts/api';
import type { ChannelCapabilities } from './capabilities';

/* Canales de mensajería (M07). Rutas en hub/routes/api/messaging.php. */

export type ChannelKind = 'email' | 'whatsapp' | 'sms' | 'messenger' | 'instagram';
/** Correo con la cuenta propia del cliente en un proveedor con API (0.58.0). */
export type EmailApiProvider = 'brevo' | 'mailgun' | 'postmark' | 'resend' | 'sendgrid';
/** SMS con la cuenta propia del cliente (0.58.0: Infobip y BulkGate además de Twilio). */
export type SmsProvider = 'twilio' | 'infobip' | 'bulkgate';
export type Provider = 'ses' | 'smtp' | EmailApiProvider | 'meta_cloud' | 'zender' | 'imagina_whats' | SmsProvider | 'meta_messenger' | 'meta_instagram' | 'demo';

/** WhatsApp por WhatsApp Web (Zender, Imagina Whats): sin marketing y con topes fijos (cumplimiento.md §5.2). */
export const UNOFFICIAL_PROVIDERS: readonly Provider[] = ['zender', 'imagina_whats'];
/** `reconnecting` (0.75.0): Meta lo está pasando a otro celular; recibe y los envíos esperan a que vuelva solo. */
export type AccountStatus = 'pending' | 'active' | 'reconnecting' | 'paused' | 'error' | 'disconnected';

/** En uso: envía o va a enviar en cuanto Meta termine de reconectarlo. */
export const isConnected = (account: { status: AccountStatus }): boolean => account.status === 'active' || account.status === 'reconnecting';

/** `token`: «Cambiar token»; `reconnect`: volver a conectar; `link`: vincular el celular (Imagina Whats); `check`: se arregla en el proveedor y se vuelve a probar. */
export type ChannelFix = 'token' | 'reconnect' | 'link' | 'check';

export interface ChannelProblem {
    code: string;
    since: string | null;
    message: string;
    action: ChannelFix;
}

/**
 * Otro asistente contesta este número en Meta (0.87.0), por ejemplo su agente de IA. `all`: sus chats ya no llegan aquí; `some`: solo
 * algunos. `visible`: lo que escriben esos clientes se ve en la bandeja. `quiet`: el negocio pidió no avisar más.
 */
export interface OtherAssistantNow {
    level: 'all' | 'some';
    since: string;
    visible: boolean;
    quiet: boolean;
}

/** Cómo va el QR o el código para volver a vincular un número de Imagina Whats (0.77.0). */
export type RelinkState =
    | { state: 'connected' }
    | { state: 'no_permission'; url: string }
    | { state: 'waiting'; qr?: string | null; code?: string | null; code_expires_at?: string | null; failed?: boolean };

export interface ChannelAccount {
    id: string;
    channel: ChannelKind;
    provider: Provider;
    display_name: string;
    identity: string | null;
    status: AccountStatus;
    is_default: boolean;
    quality_rating: string | null; // GREEN | YELLOW | RED
    messaging_limit_tier: string | null;
    last_error: string | null;
    /** 0.77.0: por qué no está enviando, en palabras, y el botón que lo arregla; null si envía bien. */
    problem?: ChannelProblem | null;
    /** 0.77.0: lo que Meta le prohibió a la cuenta (iniciar conversaciones, responder) o un aviso suyo; null si nada. */
    restriction?: { message: string; start: boolean; reply: boolean } | null;
    /** 0.87.0: otro asistente contesta los chats de este número; null o sin llegar si llegan aquí. */
    other_assistant?: OtherAssistantNow | null;
    /** 0.77.0: WhatsApp, Messenger o Instagram conectados a mano con un token de Meta: se puede cambiar sin desconectar. */
    can_change_token?: boolean;
    risk_accepted_at: string | null;
    from_email: string | null;
    from_name: string | null;
    reply_to: string | null;
    domain: string | null;
    warmup: { day: number; limit: number | null; sent_today: number } | null;
    caps: { hourly: number; daily: number } | null;
    /** Qué puede mandar este número (ChannelCapabilities del hub): botones, plantillas de Meta, archivos… */
    capabilities: ChannelCapabilities;
    webhook_url: string | null;
    /** 0.58.0: la URL del webhook de los proveedores nuevos (con su token); si el hub la manda en `webhook_url`, se usa esa. */
    webhook?: string | null;
    /** 0.58.0: Mailgun, la región de la cuenta (para nombrarla en la política de privacidad); null en los demás. */
    region?: 'us' | 'eu' | null;
    /** Messenger e Instagram (Fase 5): qué suscribir en la app de Meta. */
    webhook_subscription?: { object: 'page' | 'instagram'; fields: string[] } | null;
    page_id?: string | null;
    /** Llamadas de WhatsApp (0.35.0): solo en un número oficial con las llamadas ofrecidas por la plataforma; si no, null. */
    calling?: { enabled: boolean } | null;
    /** Imagina Whats (0.36.4): si se leen los nombres de los contactos del negocio; null en los demás proveedores. */
    contact_names?: 'ok' | 'permission' | 'plan' | 'unknown' | null;
    /** Imagina Whats (0.43.1): si el aviso de mensajes entrantes quedó registrado; Zender (revisión 2026-12): si ya se pegó el secreto que genera Zender. */
    webhook_ready?: boolean | null;
    /** Imagina Whats (0.43.1): el webhook se creó a mano en Imagina Whats (con la URL y el secreto pegado aquí). */
    webhook_manual?: boolean | null;
    /** Imagina Whats (0.43.1): los eventos que se marcan al crear el webhook a mano. */
    webhook_events?: string[] | null;
    /** Imagina Whats (0.43.1) e Infobip y BulkGate (0.58.0): cuándo llegó el último aviso firmado. */
    webhook_seen_at?: string | null;
    /** 0.58.0, Infobip y BulkGate: el saldo que dio el proveedor al conectar o al comprobar (BulkGate en créditos); null si no se pudo leer. */
    sms_balance?: { amount: number | null; currency: string | null; checked_at?: string; low?: boolean } | null;
    created_at: string | null;
}

/**
 * Si se ofrecen las conexiones no oficiales de WhatsApp (Zender e Imagina Whats; Plataforma → Ajustes → Meta, 0.67.0).
 * Mientras no llega la respuesta, no: así nunca se asoman en una pantalla de una plataforma que las apagó.
 */
export function offersUnofficialWhatsApp(meta: { unofficial_whatsapp?: boolean } | undefined): boolean {
    return meta?.unofficial_whatsapp === true;
}

export interface ChannelsResponse {
    data: ChannelAccount[];
    meta: {
        /** Conexiones con un clic: WhatsApp (Embedded Signup) y Meta (Messenger e Instagram). */
        embedded_signup: { configured: boolean; missing: string[] };
        meta_login?: { configured: boolean; missing: string[] };
        zender_caps: { hourly: number; daily: number };
        /** 0.67.0: false = la plataforma solo ofrece WhatsApp oficial (sin Zender ni Imagina Whats). Ver `offersUnofficialWhatsApp`. */
        unofficial_whatsapp?: boolean;
        /** Imagina Whats: la URL de la plataforma, los topes fijos y los permisos que pide la clave. */
        imagina_whats?: { url: string; caps: { hourly: number; daily: number }; abilities: string[]; optional_abilities?: string[]; oauth?: boolean };
        /** Si el plan incluye correo por la cuenta de SES de la plataforma. */
        platform_email?: boolean;
        /** 0.58.0: los proveedores que se pueden conectar (`ses` solo con `platform_email`); ver `providers.ts`. */
        providers?: { email?: string[]; sms?: string[] };
    };
}

/** Lo que dice Imagina Whats de una clave de API antes de conectarla. */
export interface ImaginaWhatsCheck {
    workspace: string | null;
    credits: number | null;
    missing: string[];
    /** Permisos opcionales que no tiene (0.36.4): se conecta igual. */
    optional_missing?: string[];
    numbers: { id: number; phone: string | null; name: string | null; status: string; enabled: boolean }[];
}

export interface DnsRecord {
    type: 'CNAME' | 'TXT';
    name: string;
    value: string;
    purpose: 'dkim' | 'spf' | 'dmarc';
    required: boolean;
    ok: boolean | null;
}

/** 0.58.0: si el proveedor de correo (Brevo, Mailgun…) ya verificó el dominio del remitente en su panel. */
export interface ProviderDomain {
    verified: boolean;
    message: string | null;
}

/**
 * 0.58.0: el aviso de entregas, rebotes y respuestas (webhook) de un proveedor nuevo. `registered`: el hub lo creó por la
 * API; `needs_manual`: hay que pegar `url` en el panel del proveedor; `problem`: por qué no se pudo registrar.
 */
export interface WebhookSetup {
    registered?: boolean;
    url: string | null;
    needs_manual: boolean;
    problem?: string | null;
}

export interface DnsResponse {
    data: ChannelAccount;
    records: DnsRecord[];
    ses_status: string | null;
    verified: boolean;
    provider_domain?: ProviderDomain | null;
}

/** Tipos de botón de una plantilla de WhatsApp; `VOICE_CALL` es «Llamar por WhatsApp» (0.36.0; Meta lo guarda como `voice_call`). */
export type WaButtonType = 'URL' | 'QUICK_REPLY' | 'PHONE_NUMBER' | 'COPY_CODE' | 'VOICE_CALL' | 'FLOW';

/** Un formulario de WhatsApp del negocio: agendar un servicio, un cotizador o un juego de preguntas (0.81.0). */
export type ChatFormKind = 'booking' | 'quote' | 'qualify';
export interface ChatFormRef {
    kind: ChatFormKind;
    source: string;
}
export interface WhatsAppForms {
    /** Hay un número oficial conectado que los manda. */
    available: boolean;
    kinds: { kind: ChatFormKind; reason: 'plan' | 'empty' | null; sources: { id: string; name: string }[] }[];
}

export interface WaTemplateComponent {
    /** `call_permission_request`: la plantilla pide permiso para llamar (0.36.0). Meta puede devolver los tipos en minúsculas. */
    type: 'HEADER' | 'BODY' | 'FOOTER' | 'BUTTONS' | 'call_permission_request' | 'CALL_PERMISSION_REQUEST';
    format?: 'TEXT' | 'IMAGE' | 'VIDEO' | 'DOCUMENT';
    text?: string;
    buttons?: { type: WaButtonType | 'voice_call'; text?: string; url?: string; phone_number?: string; example?: string[] | string; ttl_minutes?: number }[];
    example?: Record<string, unknown>;
}

export interface WaTemplate {
    id: string;
    account_id: string;
    name: string;
    language: string;
    category: 'MARKETING' | 'UTILITY' | 'AUTHENTICATION';
    status: string;
    quality: string | null;
    components: WaTemplateComponent[];
    /** El formulario que abre su botón (0.81.0). */
    form?: ChatFormRef | null;
    rejected_reason: string | null;
    /** El motivo en palabras y qué cambiar para que Meta la apruebe (0.84.0); solo en la lista. */
    rejected_text?: string | null;
    rejected_advice?: string | null;
    synced_at: string | null;
    /** En cuántas automatizaciones y campañas se usa (0.78.0, solo en la lista). */
    usage?: { flows: number; campaigns: number } | null;
}

export interface WaTemplateForm {
    account?: string;
    name?: string;
    language?: string;
    category?: WaTemplate['category'];
    header: { format: 'NONE' | 'TEXT' | 'IMAGE' | 'VIDEO' | 'DOCUMENT'; text: string; example: string };
    body: { text: string; examples: string[] };
    footer: { text: string };
    /** `form`: lo que abre «Abrir un formulario» (`FLOW`, 0.81.0). `ttl_days`: los días que sirve el botón «Llamar por WhatsApp» (1 a 30; sin él, Meta usa 7). */
    buttons: { type: WaButtonType; text: string; url: string; tracked: boolean; phone: string; example: string; ttl_days?: number; form?: ChatFormRef | null }[];
    /** «Pedir permiso para llamar» (`call_permission_request`): sin otros botones, de marketing o de utilidad. */
    call_permission?: boolean;
    acknowledge_category_warning?: boolean;
}

export interface Suppression {
    id: number;
    channel: ChannelKind;
    reason: 'bounce' | 'complaint' | 'unsubscribe' | 'rne' | 'repep' | 'manual' | 'wa_block' | 'erased';
    created_at: string | null;
    /** Por qué no se puede quitar (0.81.0): una queja de spam, o lo pidió la persona y no ha vuelto a aceptar. */
    locked?: 'complaint' | 'person' | null;
    contact: { id: string; name: string; value: string } | null;
}

export interface SuppressionsResponse {
    data: Suppression[];
    meta: { total: number; page: number; last_page: number };
    imports: { country: 'CO' | 'MX'; rows: number; added: number; imported_at: string }[];
}

/**
 * El canal de un mensaje (`App\Domain\Messaging\Enums\Channel`): además de los que tienen cuenta en Ajustes → Canales,
 * el chat de la web, LinkedIn y los avisos del navegador (0.57.0).
 */
export type MessageChannel = ChannelKind | 'web' | 'linkedin' | 'push';

export interface ContactMessage {
    id: string;
    direction: 'out' | 'in';
    channel: MessageChannel;
    kind: string;
    source_type: string;
    source_name: string | null;
    status: string;
    preview: string | null;
    button_payload: string | null;
    failed_reason: string | null;
    cost_estimated: string | null;
    created_at: string | null;
    sent_at: string | null;
    delivered_at: string | null;
    read_at: string | null;
    opened_at: string | null;
    clicked_at: string | null;
    replied_at: string | null;
}

const channelsKey = (ws: string) => ['ws', ws, 'channels'] as const;
const templatesKey = (ws: string, account: string) => ['ws', ws, 'wa-templates', account] as const;

export function useChannels(ws: string) {
    return useQuery({ queryKey: channelsKey(ws), queryFn: ({ signal }) => api.get<ChannelsResponse>(`${wsPath(ws)}/channels`, signal) });
}

function useChannelMutation<TBody, TResult>(ws: string, fn: (body: TBody) => Promise<TResult>) {
    const qc = useQueryClient();
    return useMutation({ mutationFn: fn, onSuccess: () => qc.invalidateQueries({ queryKey: channelsKey(ws) }) });
}

/** «No avisarme más» de otro asistente en un número (0.87.0): también quita el aviso de Inicio y Conexiones. */
export function useOtherAssistantAlerts(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, quiet }: { id: string; quiet: boolean }) => api.post<{ data: ChannelAccount }>(`${wsPath(ws)}/channels/${id}/other-assistant`, { quiet }),
        onSuccess: () => Promise.all([qc.invalidateQueries({ queryKey: channelsKey(ws) }), qc.invalidateQueries({ queryKey: ['ws', ws, 'connections', 'alerts'] })]),
    });
}

export interface EmailForm {
    provider: 'ses' | 'smtp';
    from_email: string;
    from_name: string;
    reply_to?: string;
    host?: string;
    port?: number;
    username?: string;
    password?: string;
    encryption?: 'tls' | 'ssl' | 'none';
}

export const useCreateEmail = (ws: string) =>
    useChannelMutation(ws, (body: EmailForm) => api.post<{ data: ChannelAccount; dns: DnsRecord[] }>(`${wsPath(ws)}/channels/email`, body));

/** Lo que se manda a `POST channels/email/api` (0.58.0); lo arma `apiEmailBody` (providers.ts). */
export interface ApiEmailBody {
    provider: EmailApiProvider;
    api_key: string;
    from_email: string;
    from_name: string;
    reply_to?: string;
    display_name?: string;
    region?: 'us' | 'eu';
    signing_key?: string;
    /** Mailgun: el dominio de envío si no es el del remitente (un subdominio suyo). */
    sending_domain?: string;
    webhook_secret?: string;
    marketing_stream?: string;
}

export interface ApiEmailResponse {
    data: ChannelAccount;
    dns: DnsRecord[];
    provider_domain?: ProviderDomain | null;
    webhook?: WebhookSetup | null;
}

/** Correo con la cuenta del cliente en Brevo, Mailgun, Postmark, Resend o SendGrid (0.58.0). */
export const useCreateApiEmail = (ws: string) => useChannelMutation(ws, (body: ApiEmailBody) => api.post<ApiEmailResponse>(`${wsPath(ws)}/channels/email/api`, body));

export const useCheckDns = (ws: string) => useChannelMutation(ws, (id: string) => api.get<DnsResponse>(`${wsPath(ws)}/channels/${id}/dns`));

export const useConnectWhatsApp = (ws: string) =>
    useChannelMutation(ws, (body: { waba_id: string; phone_number_id: string; access_token: string; display_name?: string }) =>
        api.post<{ data: ChannelAccount; warning?: string | null }>(`${wsPath(ws)}/channels/whatsapp/manual`, body),
    );

export const useConnectZender = (ws: string) =>
    useChannelMutation(ws, (body: { base_url: string; api_secret: string; account_id: string; phone: string; display_name?: string; accept_risk: boolean }) =>
        api.post<{ data: ChannelAccount }>(`${wsPath(ws)}/channels/whatsapp/zender`, body),
    );

/** Zender: el secreto que genera Zender para el webhook que el dueño creó allá con la URL de la cuenta. */
export const useZenderWebhook = (ws: string) =>
    useChannelMutation(ws, ({ id, secret }: { id: string; secret: string }) => api.post<{ data: ChannelAccount }>(`${wsPath(ws)}/channels/${id}/zender-webhook`, { secret }));

/** La clave pegada o, después de autorizar en Imagina Whats, `authorized` (la clave nunca pasa por el navegador). */
export type ImaginaWhatsCredential = { api_key: string } | { authorized: true };

export const useCheckImaginaWhats = (ws: string) =>
    useMutation({ mutationFn: (body: ImaginaWhatsCredential) => api.post<{ data: ImaginaWhatsCheck }>(`${wsPath(ws)}/channels/whatsapp/imagina-whats/check`, body) });

/** «Conectar con Imagina Whats» (0.34.0, A14): la URL de su autorización; la vuelta llega a Conexiones. */
export const useAuthorizeImaginaWhats = (ws: string) =>
    useMutation({ mutationFn: () => api.post<{ url: string }>(`${wsPath(ws)}/channels/whatsapp/imagina-whats/authorize`) });

export const useConnectImaginaWhats = (ws: string) =>
    useChannelMutation(ws, (body: ImaginaWhatsCredential & { wa_account_id: number; display_name?: string; accept_risk: boolean }) =>
        api.post<{ data: ChannelAccount; webhook_problem: string | null }>(`${wsPath(ws)}/channels/whatsapp/imagina-whats`, body),
    );

/** Lo que se manda a `POST channels/sms/{proveedor}`; lo arma `smsBody` (providers.ts). */
export interface SmsBodies {
    twilio: { account_sid: string; auth_token: string; from?: string; messaging_service_sid?: string; display_name?: string };
    infobip: { base_url: string; api_key: string; from: string; display_name?: string };
    bulkgate: { application_id: string; application_token: string; sender_id: string; sender_value?: string; display_name?: string };
}

export interface SmsConnectResponse {
    data: ChannelAccount;
    /** Twilio, Infobip y BulkGate: la URL que se pega en su panel (`needs_manual: true`; Twilio desde la 0.69.9). */
    webhook?: WebhookSetup | null;
}

/** Conectar SMS con Twilio, Infobip o BulkGate (0.58.0). */
export const useCreateSms = <P extends SmsProvider>(ws: string, provider: P) =>
    useChannelMutation(ws, (body: SmsBodies[P]) => api.post<SmsConnectResponse>(`${wsPath(ws)}/channels/sms/${provider}`, body));

export interface SocialConnectBody {
    page_id: string;
    page_access_token: string;
    ig_user_id?: string;
    display_name?: string;
}

/** Messenger (página) o Instagram (cuenta profesional vinculada a la página). */
export const useConnectSocial = (ws: string, kind: 'messenger' | 'instagram') =>
    useChannelMutation(ws, (body: SocialConnectBody) => api.post<{ data: ChannelAccount }>(`${wsPath(ws)}/channels/${kind}`, body));

export const useUpdateChannel = (ws: string) =>
    useChannelMutation(ws, ({ id, ...body }: { id: string; display_name?: string; is_default?: boolean; status?: 'active' | 'paused'; from_name?: string; reply_to?: string | null }) =>
        api.patch<{ data: ChannelAccount }>(`${wsPath(ws)}/channels/${id}`, body),
    );

export const useDisconnectChannel = (ws: string) => useChannelMutation(ws, (id: string) => api.delete<{ ok: true }>(`${wsPath(ws)}/channels/${id}`));

/** Imagina Whats (0.43.1): el secreto del webhook que el dueño creó a mano allá. */
export const useImaginaWhatsWebhook = (ws: string) =>
    useChannelMutation(ws, ({ id, secret }: { id: string; secret: string }) =>
        api.post<{ data: ChannelAccount }>(`${wsPath(ws)}/channels/${id}/imagina-whats-webhook`, { secret }),
    );

/** Resend (0.58.0): el «Signing secret» del aviso que el dueño creó a mano allá. */
export const useEmailWebhookSecret = (ws: string) =>
    useChannelMutation(ws, ({ id, secret }: { id: string; secret: string }) => api.post<{ data: ChannelAccount }>(`${wsPath(ws)}/channels/${id}/webhook-secret`, { secret }));

export const useSyncChannel = (ws: string) =>
    useChannelMutation(ws, (id: string) => api.post<{ data: ChannelAccount; templates: number }>(`${wsPath(ws)}/channels/${id}/sync`));

/** 0.77.0: «Cambiar token» de una conexión de Meta hecha a mano. `warning`: quedó guardado, pero lo que escriban no va a llegar. */
export const useChangeChannelToken = (ws: string) =>
    useChannelMutation(ws, ({ id, access_token }: { id: string; access_token: string }) => api.post<{ data: ChannelAccount; warning: string | null }>(`${wsPath(ws)}/channels/${id}/token`, { access_token }));

/** 0.77.0: pide el QR o el código para volver a vincular el celular de un número de Imagina Whats. */
export const useStartRelink = (ws: string) =>
    useMutation({ mutationFn: ({ id, method }: { id: string; method: 'qr' | 'code' }) => api.post<{ data: RelinkState }>(`${wsPath(ws)}/channels/${id}/relink`, { method }) });

/** Pregunta cada 3 segundos hasta que el celular queda vinculado. */
export function useRelink(ws: string, id: string, enabled: boolean) {
    return useQuery({
        queryKey: ['channels', ws, 'relink', id] as const,
        queryFn: ({ signal }) => api.get<{ data: RelinkState }>(`${wsPath(ws)}/channels/${id}/relink`, signal),
        enabled,
        gcTime: 0,
        retry: false,
        refetchInterval: (q) => (q.state.data?.data.state === 'connected' || q.state.status === 'error' ? false : 3000),
    });
}

/** 0.67.0: «Regenerar la URL» del webhook de Infobip o BulkGate; la de antes deja de servir en el momento. */
export const useRotateSmsWebhook = (ws: string) =>
    useChannelMutation(ws, (id: string) => api.post<{ data: ChannelAccount; webhook: WebhookSetup }>(`${wsPath(ws)}/channels/${id}/webhook-token`));

export function useTestSend(ws: string) {
    return useMutation({
        mutationFn: ({ id, to }: { id: string; to: string }) =>
            api.post<{ status: 'queued' | 'deferred' | 'denied' | 'duplicate'; message_id: string | null; reason: string | null }>(`${wsPath(ws)}/channels/${id}/test`, { to }),
    });
}

export function useWaTemplates(ws: string, account: string | null) {
    return useQuery({
        queryKey: templatesKey(ws, account ?? 'all'),
        queryFn: ({ signal }) => api.get<{ data: WaTemplate[] }>(`${wsPath(ws)}/wa-templates${account ? `?account=${account}` : ''}`, signal),
        enabled: account !== null,
    });
}

/** Los formularios de WhatsApp que se pueden elegir en una automatización o en el botón de una plantilla (0.81.0). */
export function useWhatsAppForms(ws: string) {
    return useQuery({
        queryKey: ['ws', ws, 'whatsapp-forms'],
        queryFn: async ({ signal }) => (await api.get<{ data: WhatsAppForms }>(`${wsPath(ws)}/whatsapp-forms`, signal)).data,
    });
}

export function useSaveWaTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, form }: { id: string | null; form: WaTemplateForm }) =>
            id === null ? api.post<{ data: WaTemplate }>(`${wsPath(ws)}/wa-templates`, form) : api.put<{ data: WaTemplate }>(`${wsPath(ws)}/wa-templates/${id}`, form),
        onSuccess: () => qc.invalidateQueries({ queryKey: ['ws', ws, 'wa-templates'] }),
    });
}

export function useDeleteWaTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        /** `meta` false (0.80.0): el número está desconectado y en Meta sigue. */
        mutationFn: (id: string) => api.delete<{ ok: true; meta: boolean }>(`${wsPath(ws)}/wa-templates/${id}`),
        onSuccess: () => qc.invalidateQueries({ queryKey: ['ws', ws, 'wa-templates'] }),
    });
}

export function useSuppressions(ws: string, params: { q: string; channel: string; reason: string; page: number }) {
    const search = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== '' && v !== 1).map(([k, v]) => [k, String(v)]));
    return useQuery({
        queryKey: ['ws', ws, 'suppressions', params],
        queryFn: ({ signal }) => api.get<SuppressionsResponse>(`${wsPath(ws)}/suppressions${search.size ? `?${search}` : ''}`, signal),
        placeholderData: keepPreviousData,
    });
}

export function useSuppressionMutations(ws: string) {
    const qc = useQueryClient();
    const done = () => qc.invalidateQueries({ queryKey: ['ws', ws, 'suppressions'] });
    return {
        add: useMutation({ mutationFn: (body: { channel: ChannelKind; value: string }) => api.post<{ added: boolean }>(`${wsPath(ws)}/suppressions`, body), onSuccess: done }),
        remove: useMutation({ mutationFn: (id: number) => api.delete<{ ok: true }>(`${wsPath(ws)}/suppressions/${id}`), onSuccess: done }),
        registry: useMutation({
            mutationFn: ({ country, file }: { country: 'CO' | 'MX'; file: File }) => {
                const form = new FormData();
                form.append('country', country);
                form.append('file', file);
                // `truncated` (0.67.0): el archivo tenía más de lo que se lee de una vez; lo leído quedó importado.
                return postMultipart<{ rows: number; added: number; truncated?: boolean }>(`${wsPath(ws)}/suppressions/registry`, form);
            },
            onSuccess: done,
        }),
    };
}

export function useContactMessages(ws: string, contactId: string, page: number) {
    return useQuery({
        queryKey: ['ws', ws, 'contact-messages', contactId, page],
        queryFn: ({ signal }) => api.get<{ data: ContactMessage[]; meta: { total: number; page: number; last_page: number } }>(`${wsPath(ws)}/contacts/${contactId}/messages?page=${page}`, signal),
        placeholderData: keepPreviousData,
    });
}
