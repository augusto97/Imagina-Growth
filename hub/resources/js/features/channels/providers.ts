import type { ApiEmailBody, ChannelAccount, EmailApiProvider, SmsBodies, SmsProvider, WebhookSetup } from './api';

/*
 * Más proveedores de SMS y correo (0.58.0, docs/modulos.md M07): qué proveedores se ofrecen en Conexiones según el hub
 * (`meta.providers` y `meta.platform_email` de `GET channels`), qué campos pide cada uno, los cuerpos que se mandan y la
 * URL del webhook que hay que pegar a mano. Lógica pura, con pruebas en providers.test.ts. Los pasos de cada proveedor
 * (dónde se crea la clave, qué permisos) son textos: `channels.email.api.<proveedor>` y `channels.sms.<proveedor>`.
 */

export const EMAIL_API_PROVIDERS: readonly EmailApiProvider[] = ['brevo', 'mailgun', 'postmark', 'resend', 'sendgrid'];
export const SMS_PROVIDERS: readonly SmsProvider[] = ['twilio', 'infobip', 'bulkgate'];

/** Las opciones de correo, en el orden en que se muestran: la plataforma, los proveedores con API y SMTP. */
export type EmailChoiceKey = 'ses' | EmailApiProvider | 'smtp';
const EMAIL_ORDER: readonly EmailChoiceKey[] = ['ses', ...EMAIL_API_PROVIDERS, 'smtp'];

export function isEmailApiProvider(provider: string): provider is EmailApiProvider {
    return (EMAIL_API_PROVIDERS as readonly string[]).includes(provider);
}

export function isSmsProvider(provider: string): provider is SmsProvider {
    return (SMS_PROVIDERS as readonly string[]).includes(provider);
}

/** ¿El plan incluye correo por la cuenta de SES de la plataforma? (`meta.platform_email`; si no llega, sí). */
export function platformEmailAllowed(meta: unknown): boolean {
    return !(typeof meta === 'object' && meta !== null && Reflect.get(meta, 'platform_email') === false);
}

/** `meta.providers.<canal>` como lista de textos, o null si el hub no la manda (un hub de antes de la 0.58.0). */
function listed(meta: unknown, channel: 'email' | 'sms'): string[] | null {
    if (typeof meta !== 'object' || meta === null) return null;
    const providers: unknown = Reflect.get(meta, 'providers');
    if (typeof providers !== 'object' || providers === null) return null;
    const list: unknown = Reflect.get(providers, channel);
    return Array.isArray(list) ? list.filter((p): p is string => typeof p === 'string') : null;
}

export interface EmailChoice {
    provider: EmailChoiceKey;
    /** SES fuera del plan: se ve, apagado, para decir que el plan no lo incluye. */
    disabled: boolean;
}

/**
 * Los proveedores de correo que se ofrecen. SES sale siempre, apagado si el plan no lo incluye (`platform_email` o la
 * lista sin `ses`); los de API, solo si el hub los lista (un hub viejo no sabe conectarlos); SMTP, si el hub lo lista o
 * no manda la lista.
 */
export function emailChoices(meta: unknown): EmailChoice[] {
    const list = listed(meta, 'email');
    const ses = platformEmailAllowed(meta) && (list === null || list.includes('ses'));
    return EMAIL_ORDER.flatMap((provider): EmailChoice[] => {
        if (provider === 'ses') return [{ provider, disabled: !ses }];
        if (provider === 'smtp') return list === null || list.includes('smtp') ? [{ provider, disabled: false }] : [];
        return list?.includes(provider) ? [{ provider, disabled: false }] : [];
    });
}

/** La opción elegida al abrir: la primera que se puede usar (SES si el plan lo incluye; si no, el primer proveedor). */
export function firstEmailChoice(choices: readonly EmailChoice[]): EmailChoiceKey {
    return choices.find((c) => !c.disabled)?.provider ?? 'smtp';
}

/** Los proveedores de SMS que se ofrecen (`meta.providers.sms`); un hub de antes de la 0.58.0 solo conecta Twilio. */
export function smsChoices(meta: unknown): SmsProvider[] {
    const list = listed(meta, 'sms');
    return list === null ? ['twilio'] : SMS_PROVIDERS.filter((p) => list.includes(p));
}

/** Los pasos de un proveedor (`t(…, { returnObjects: true })`) como lista de textos, sin romper si falta la llave. */
export function textSteps(raw: unknown): string[] {
    return Array.isArray(raw) ? raw.filter((v): v is string => typeof v === 'string' && v.trim() !== '') : [];
}

/* ——— Correo por API ——— */

/** El flujo de marketing de Postmark si no se escribe otro (Postmark separa el marketing en un «Broadcast stream»). */
export const POSTMARK_MARKETING_STREAM = 'broadcast';

export interface ApiEmailDraft {
    provider: EmailApiProvider;
    api_key: string;
    from_email: string;
    from_name: string;
    reply_to: string;
    region: 'us' | 'eu';
    signing_key: string;
    /** Mailgun: el dominio (o subdominio, como mg.tudominio.com) de envío si no es el del remitente; vacío = el del remitente. */
    sending_domain: string;
    marketing_stream: string;
}

/** Los campos propios de cada proveedor, además del remitente: la clave y, en Mailgun, la región, el dominio de envío y la clave de firma; en Postmark, el flujo de marketing. */
export type ApiEmailField = 'api_key' | 'region' | 'sending_domain' | 'signing_key' | 'marketing_stream';

export function apiEmailFields(provider: EmailApiProvider): ApiEmailField[] {
    if (provider === 'mailgun') return ['api_key', 'region', 'sending_domain', 'signing_key'];
    if (provider === 'postmark') return ['api_key', 'marketing_stream'];
    return ['api_key'];
}

export function emptyApiEmailDraft(provider: EmailApiProvider, fromName: string): ApiEmailDraft {
    return { provider, api_key: '', from_email: '', from_name: fromName, reply_to: '', region: 'us', signing_key: '', sending_domain: '', marketing_stream: POSTMARK_MARKETING_STREAM };
}

/** Lo que falta para poder conectar (los obligatorios vacíos), en el orden del formulario. */
export function apiEmailMissing(draft: ApiEmailDraft): ('from_email' | 'from_name' | 'api_key' | 'signing_key')[] {
    const missing: ('from_email' | 'from_name' | 'api_key' | 'signing_key')[] = [];
    if (draft.from_email.trim() === '') missing.push('from_email');
    if (draft.from_name.trim() === '') missing.push('from_name');
    if (draft.api_key.trim() === '') missing.push('api_key');
    if (draft.provider === 'mailgun' && draft.signing_key.trim() === '') missing.push('signing_key');
    return missing;
}

/** El cuerpo de `POST channels/email/api`: sin espacios de más y solo con los campos del proveedor elegido. */
export function apiEmailBody(draft: ApiEmailDraft): ApiEmailBody {
    const body: ApiEmailBody = {
        provider: draft.provider,
        api_key: draft.api_key.trim(),
        from_email: draft.from_email.trim(),
        from_name: draft.from_name.trim(),
    };
    const replyTo = draft.reply_to.trim();
    if (replyTo !== '') body.reply_to = replyTo;
    if (draft.provider === 'mailgun') {
        body.region = draft.region;
        body.signing_key = draft.signing_key.trim();
        const domain = draft.sending_domain.trim().toLowerCase();
        if (domain !== '') body.sending_domain = domain;
    }
    if (draft.provider === 'postmark') body.marketing_stream = draft.marketing_stream.trim() || POSTMARK_MARKETING_STREAM;
    return body;
}

/* ——— SMS ——— */

/** Los tipos de remitente de BulkGate (Advanced API): el del sistema, un código corto, un nombre, tu número o un perfil. */
export const BULKGATE_SENDERS = ['gSystem', 'gShort', 'gText', 'gOwn', 'gProfile'] as const;
export type BulkGateSender = (typeof BULKGATE_SENDERS)[number];

/** El nombre (gText), tu número (gOwn) y el perfil (gProfile) llevan su valor; el del sistema y el código corto, no. */
export function bulkgateNeedsValue(sender: BulkGateSender): boolean {
    return sender === 'gText' || sender === 'gOwn' || sender === 'gProfile';
}

export interface SmsDrafts {
    twilio: { account_sid: string; auth_token: string; from: string; messaging_service_sid: string };
    infobip: { base_url: string; api_key: string; from: string };
    bulkgate: { application_id: string; application_token: string; sender_id: BulkGateSender; sender_value: string };
}

export const EMPTY_SMS_DRAFTS: SmsDrafts = {
    twilio: { account_sid: '', auth_token: '', from: '', messaging_service_sid: '' },
    infobip: { base_url: '', api_key: '', from: '' },
    bulkgate: { application_id: '', application_token: '', sender_id: 'gSystem', sender_value: '' },
};

/** La URL base de Infobip como la pide el hub: con https:// si se pegó solo el dominio y sin la barra final. */
export function infobipBaseUrl(raw: string): string {
    const value = raw.trim();
    if (value === '') return '';
    const withScheme = /^[a-z][a-z\d+.-]*:\/\//i.test(value) ? value : `https://${value}`;
    return withScheme.replace(/\/+$/, '');
}

/** El host propio de una cuenta de Infobip: `xxxxx.api.infobip.com` (UE) o, fuera de la UE, `xxxxx.api-us.infobip.com` (0.69.9). */
const INFOBIP_ACCOUNT_HOST = /^[a-z\d]([a-z\d-]{0,61}[a-z\d])?\.api(-[a-z\d]{1,20})?\.infobip\.com$/;

/**
 * ¿Parece la URL base de una cuenta de Infobip (https, `xxxxx.api.infobip.com` o con la región, como
 * `xxxxx.api-us.infobip.com`, sin ruta ni puerto)? El hub lo revisa igual.
 */
export function infobipBaseUrlLooksRight(raw: string): boolean {
    let url: URL;
    try {
        url = new URL(infobipBaseUrl(raw));
    } catch {
        return false;
    }
    const host = url.hostname.toLowerCase();
    return url.protocol === 'https:' && url.port === '' && url.pathname === '/' && url.search === '' && (host === 'api.infobip.com' || INFOBIP_ACCOUNT_HOST.test(host));
}

/**
 * El remitente de un SMS, como lo lee el hub (`SmsSender`): un número (8 a 15 dígitos, con o sin +), un código corto (3 a
 * 8 dígitos, sin +) o un nombre de 3 a 11 letras y números.
 */
export function smsSenderProblem(raw: string): 'invalid' | null {
    const value = raw.trim();
    if (value === '') return null;
    if (/[a-z]/i.test(value)) return /^[a-z\d]{3,11}$/i.test(value) ? null : 'invalid';
    const digits = value.replace(/[\s().-]/g, '');
    return /^\+\d{8,15}$/.test(digits) || /^\d{3,15}$/.test(digits) ? null : 'invalid';
}

/** Los obligatorios vacíos de ese proveedor: con alguno vacío, «Conectar» no se puede tocar. */
export function smsMissing(provider: SmsProvider, drafts: SmsDrafts): string[] {
    const empty = (v: string) => v.trim() === '';
    if (provider === 'twilio') {
        const d = drafts.twilio;
        return [...(empty(d.account_sid) ? ['account_sid'] : []), ...(empty(d.auth_token) ? ['auth_token'] : [])];
    }
    if (provider === 'infobip') {
        const d = drafts.infobip;
        return [
            ...(empty(d.base_url) ? ['base_url'] : []),
            ...(empty(d.api_key) ? ['api_key'] : []),
            ...(empty(d.from) ? ['from'] : []),
        ];
    }
    const d = drafts.bulkgate;
    return [
        ...(empty(d.application_id) ? ['application_id'] : []),
        ...(empty(d.application_token) ? ['application_token'] : []),
        ...(bulkgateNeedsValue(d.sender_id) && empty(d.sender_value) ? ['sender_value'] : []),
    ];
}

/**
 * Lo que está escrito pero no sirve (se dice al tocar «Conectar», antes de mandarlo): en Infobip, una URL base que no es
 * la de una cuenta; en Infobip y Twilio, un remitente que no es un número, un código corto ni un nombre de 3 a 11 letras y
 * números. El hub lo revisa igual.
 */
export function smsProblems(provider: SmsProvider, drafts: SmsDrafts): { base_url?: 'invalid'; from?: 'invalid' } {
    if (provider === 'twilio') return smsSenderProblem(drafts.twilio.from) !== null ? { from: 'invalid' } : {};
    if (provider !== 'infobip') return {};
    const d = drafts.infobip;
    return {
        ...(d.base_url.trim() !== '' && !infobipBaseUrlLooksRight(d.base_url) ? { base_url: 'invalid' as const } : {}),
        ...(smsSenderProblem(d.from) !== null ? { from: 'invalid' as const } : {}),
    };
}

/** El cuerpo de `POST channels/sms/{proveedor}`: sin espacios de más y sin los opcionales vacíos. */
export function smsBody(provider: SmsProvider, drafts: SmsDrafts): SmsBodies[SmsProvider] {
    if (provider === 'twilio') {
        const d = drafts.twilio;
        const body: SmsBodies['twilio'] = { account_sid: d.account_sid.trim(), auth_token: d.auth_token.trim() };
        if (d.from.trim() !== '') body.from = d.from.trim();
        if (d.messaging_service_sid.trim() !== '') body.messaging_service_sid = d.messaging_service_sid.trim();
        return body;
    }
    if (provider === 'infobip') {
        const d = drafts.infobip;
        return { base_url: infobipBaseUrl(d.base_url), api_key: d.api_key.trim(), from: d.from.trim() };
    }
    const d = drafts.bulkgate;
    const body: SmsBodies['bulkgate'] = { application_id: d.application_id.trim(), application_token: d.application_token.trim(), sender_id: d.sender_id };
    if (bulkgateNeedsValue(d.sender_id)) body.sender_value = d.sender_value.trim();
    return body;
}

/* ——— El webhook ——— */

/** La URL para pegar a mano en el panel del proveedor (`needs_manual`), o null si no hay nada que pegar. */
export function manualWebhookUrl(webhook: WebhookSetup | null | undefined): string | null {
    return webhook?.needs_manual === true && typeof webhook.url === 'string' && webhook.url !== '' ? webhook.url : null;
}

/** La URL del webhook de una cuenta (`webhook_url`, o `webhook` si el hub la manda con ese nombre). */
export function webhookUrlOf(account: Pick<ChannelAccount, 'webhook_url' | 'webhook'>): string | null {
    return account.webhook_url ?? account.webhook ?? null;
}

/**
 * Los SMS cuyo webhook se pega a mano en el panel del proveedor: Infobip y BulkGate (la URL lleva su token) y Twilio
 * (0.69.9: sin ella no llegan las respuestas ni las bajas; los estados llegan solos).
 */
export const MANUAL_WEBHOOK_PROVIDERS: readonly SmsProvider[] = ['twilio', 'infobip', 'bulkgate'];

/** Los que llevan un token en la URL del webhook y la pueden regenerar (Twilio firma sus avisos: su URL no es secreta). */
export const TOKEN_WEBHOOK_PROVIDERS: readonly SmsProvider[] = ['infobip', 'bulkgate'];

/**
 * El único correo por API cuyo aviso se puede crear a mano: Resend (con una clave «Sending access» el hub no puede), y
 * después se pega aquí su «Signing secret». Brevo, Mailgun, Postmark y SendGrid solo sirven creados por el hub, porque
 * llevan una clave que solo él conoce: si faltan, se arregla la clave y «Volver a intentar».
 */
export const MANUAL_EMAIL_WEBHOOK_PROVIDERS: readonly EmailApiProvider[] = ['resend'];

export interface CardWebhook {
    /** La URL para copiar, si se pega a mano y el hub la manda. */
    url: string | null;
    /** Se pega a mano siempre (Twilio, Infobip, BulkGate). */
    manual: boolean;
    /** El hub dice que todavía no está (`webhook_ready: false`). */
    missing: boolean;
    /** Además se pega aquí el secreto de firma del proveedor (Resend). */
    secret: boolean;
}

/**
 * Lo que la tarjeta de una cuenta dice del webhook: en Twilio, Infobip y BulkGate, la URL y dónde pegarla (siempre); en un correo
 * por API, solo si falta (`webhook_ready: false`), con «Volver a intentar» y, en Resend, la URL y el secreto para crearlo a
 * mano. Nada en los demás.
 */
export function cardWebhook(account: Pick<ChannelAccount, 'provider' | 'status' | 'webhook_url' | 'webhook' | 'webhook_ready'>): CardWebhook | null {
    if (account.status === 'disconnected') return null;
    const url = webhookUrlOf(account);
    if ((MANUAL_WEBHOOK_PROVIDERS as readonly string[]).includes(account.provider)) return url ? { url, manual: true, missing: account.webhook_ready === false, secret: false } : null;
    if (!isEmailApiProvider(account.provider) || account.webhook_ready !== false) return null;
    const byHand = (MANUAL_EMAIL_WEBHOOK_PROVIDERS as readonly string[]).includes(account.provider);
    return { url: byHand ? url : null, manual: false, missing: true, secret: byHand };
}

export interface SmsCardInfo {
    /** Cuándo llegó el último aviso del proveedor. */
    seenAt: string | null;
    /** El saldo que dio el proveedor; `credits` en BulkGate (no es dinero). */
    balance: { amount: number; currency: string | null; credits: boolean; low: boolean } | null;
}

/** Lo que la tarjeta de un SMS dice además del webhook: cuándo llegó el último aviso y el saldo, con si queda poco (0.80.0); null si no hay nada. */
export function smsCardInfo(account: Pick<ChannelAccount, 'provider' | 'status' | 'webhook_seen_at' | 'sms_balance'>): SmsCardInfo | null {
    if (account.status === 'disconnected' || !(MANUAL_WEBHOOK_PROVIDERS as readonly string[]).includes(account.provider)) return null;
    const b = account.sms_balance;
    const balance =
        b && typeof b.amount === 'number' && Number.isFinite(b.amount)
            ? { amount: b.amount, currency: b.currency, credits: account.provider === 'bulkgate' || (b.currency ?? '').toLowerCase() === 'credits', low: b.low === true }
            : null;
    const seenAt = account.webhook_seen_at ?? null;
    return seenAt || balance ? { seenAt, balance } : null;
}

/** El «Signing secret» de Resend: sin espacios y empieza por `whsec_` (el hub lo vuelve a revisar). */
export function webhookSecretProblem(secret: string): 'empty' | 'format' | null {
    const value = secret.trim();
    if (value === '') return 'empty';
    return /^whsec_\S{16,}$/.test(value) ? null : 'format';
}
