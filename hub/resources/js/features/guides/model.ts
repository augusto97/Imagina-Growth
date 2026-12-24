import type { SettingField, SettingsSection } from '@/features/platform/settings-api';

/*
 * Guías paso a paso (docs/guias-conexiones.md). Lógica pura con pruebas: qué pasos tiene cada guía, qué valores del hub se
 * copian en cada paso y qué pasos ya se ven hechos con lo guardado. Los textos viven en `locales/es-CO/guides.json`:
 * `guides.platform.<sección>` (intro, before, steps.<paso>.title/body, problems, check) y `guides.connections.<tarjeta>`.
 */

/** Las secciones de Plataforma → Ajustes que piden credenciales de un tercero (las mismas que exige la prueba del hub). */
export const GUIDE_SECTIONS = ['mail', 'ses', 'meta', 'google', 'tiktok', 'linkedin', 'microsoft', 'ai', 'payments', 'monitor'] as const;
export type GuideSection = (typeof GUIDE_SECTIONS)[number];

/** Enlaces a las consolas: el texto del botón va en `guides.links.<clave>`. */
export const GUIDE_LINKS = {
    metaBusiness: 'https://business.facebook.com/settings',
    metaSecurity: 'https://business.facebook.com/settings/security',
    metaApps: 'https://developers.facebook.com/apps',
    metaTechProvider: 'https://developers.facebook.com/docs/whatsapp/solution-providers/get-started-for-tech-providers',
    metaLoginBusiness: 'https://developers.facebook.com/docs/facebook-login/facebook-login-for-business',
    metaDataDeletion: 'https://developers.facebook.com/docs/development/create-an-app/app-dashboard/data-deletion-callback',
    metaLeadTest: 'https://developers.facebook.com/tools/lead-ads-testing',
    googleConsole: 'https://console.cloud.google.com/projectcreate',
    googleLibrary: 'https://console.cloud.google.com/apis/library',
    googleAdsApi: 'https://console.cloud.google.com/apis/library/googleads.googleapis.com',
    googleDataManagerApi: 'https://console.cloud.google.com/apis/library/datamanager.googleapis.com',
    googleAnalyticsApi: 'https://console.cloud.google.com/apis/library/analyticsadmin.googleapis.com',
    googleCalendarApi: 'https://console.cloud.google.com/apis/library/calendar-json.googleapis.com',
    googleDriveApi: 'https://console.cloud.google.com/apis/library/drive.googleapis.com',
    googleSheetsApi: 'https://console.cloud.google.com/apis/library/sheets.googleapis.com',
    googleCredentials: 'https://console.cloud.google.com/apis/credentials',
    googleBranding: 'https://console.cloud.google.com/auth/branding',
    googleAudience: 'https://console.cloud.google.com/auth/audience',
    googleDataAccess: 'https://console.cloud.google.com/auth/scopes',
    googleClients: 'https://console.cloud.google.com/auth/clients',
    googleSearchConsole: 'https://search.google.com/search-console',
    googleAdsAccess: 'https://developers.google.com/google-ads/api/docs/access-levels',
    googleVerification: 'https://developers.google.com/identity/protocols/oauth2/production-readiness/sensitive-scope-verification',
    tiktokPortal: 'https://business-api.tiktok.com/portal',
    linkedinApps: 'https://www.linkedin.com/developers/apps',
    linkedinProducts: 'https://learn.microsoft.com/linkedin/marketing/increasing-access',
    entraApps: 'https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade',
    awsSes: 'https://console.aws.amazon.com/ses/home',
    awsSns: 'https://console.aws.amazon.com/sns/v3/home',
    awsIam: 'https://console.aws.amazon.com/iam/home#/users',
    awsSandbox: 'https://docs.aws.amazon.com/ses/latest/dg/request-production-access.html',
    emailitSmtp: 'https://emailit.com/docs/guides/sending-using-smtp/',
    brevoSmtp: 'https://app.brevo.com/settings/keys/smtp',
    googleAppPasswords: 'https://myaccount.google.com/apppasswords',
    anthropicKeys: 'https://platform.claude.com/settings/keys',
    anthropicWorkspaces: 'https://platform.claude.com/settings/workspaces',
    anthropicBilling: 'https://platform.claude.com/settings/billing',
    mercadopagoApps: 'https://www.mercadopago.com.co/developers/panel/app',
    mercadopagoTests: 'https://www.mercadopago.com.co/developers/es/docs/subscriptions/integration-test/payment-approval',
    paypalApps: 'https://developer.paypal.com/dashboard/applications/live',
    paypalBusiness: 'https://www.paypal.com/co/business',
    betterStack: 'https://uptime.betterstack.com',
    betterStackDocs: 'https://betterstack.com/docs/uptime/cron-and-heartbeat-monitor/',
    googleStorage: 'https://one.google.com/storage',
    googleAdmin: 'https://admin.google.com',
    // A dónde van las copias de seguridad (0.81.0).
    awsS3: 'https://console.aws.amazon.com/s3/buckets',
    cloudflareR2: 'https://dash.cloudflare.com/?to=/:account/r2',
    backblazeBuckets: 'https://secure.backblaze.com/b2_buckets.htm',
    backblazeKeys: 'https://secure.backblaze.com/app_keys.htm',
    wasabiConsole: 'https://console.wasabisys.com',
    digitaloceanSpaces: 'https://cloud.digitalocean.com/spaces',
    hetznerConsole: 'https://console.hetzner.com',
    gcsSettings: 'https://console.cloud.google.com/storage/settings',
    // Lo que arregla cada negocio en su propia cuenta (0.81.0): se abren desde el aviso del error y desde «Antes de conectar».
    metaIntegrations: 'https://www.facebook.com/help/405094243235242',
    metaWhatsApp: 'https://business.facebook.com/wa/manage/home/',
    metaSupport: 'https://business.facebook.com/business-support-home',
    metaEvents: 'https://business.facebook.com/events_manager2',
    googleLinkedApps: 'https://myaccount.google.com/linkedapps',
    googleAds: 'https://ads.google.com',
    googleAnalytics: 'https://analytics.google.com',
    microsoftApps: 'https://myapps.microsoft.com',
    microsoftConsent: 'https://account.live.com/consent/Manage',
    tiktokAds: 'https://ads.tiktok.com',
    linkedinCampaign: 'https://www.linkedin.com/campaignmanager',
    brevoKeys: 'https://app.brevo.com/settings/keys/api',
    brevoIps: 'https://help.brevo.com/hc/en-us/articles/5740111683858',
    mailgunKeys: 'https://app.mailgun.com/settings/api_security',
    postmarkServers: 'https://account.postmarkapp.com/servers',
    resendKeys: 'https://resend.com/api-keys',
    sendgridKeys: 'https://app.sendgrid.com/settings/api_keys',
    twilioConsole: 'https://console.twilio.com',
    infobipPortal: 'https://portal.infobip.com',
    bulkgatePortal: 'https://portal.bulkgate.com',
    wompiAccount: 'https://comercios.wompi.co/my-account',
    openaiKeys: 'https://platform.openai.com/api-keys',
    openaiBilling: 'https://platform.openai.com/settings/organization/billing/overview',
    geminiKeys: 'https://aistudio.google.com/api-keys',
    openrouterKeys: 'https://openrouter.ai/settings/keys',
    openrouterCredits: 'https://openrouter.ai/settings/credits',
    claudeConnectors: 'https://claude.ai/customize/connectors',
} as const;
export type GuideLinkKey = keyof typeof GUIDE_LINKS;

export const isGuideLink = (key: string): key is GuideLinkKey => Object.hasOwn(GUIDE_LINKS, key);

/**
 * La dirección de un enlace. Los de Google Cloud se abren ya en el proyecto de la app de la plataforma (su número viene del
 * hub, 0.81.0): sin él, la consola abre el último proyecto que se usó y es fácil activar algo en el que no es.
 */
export function guideHref(key: GuideLinkKey, project?: string | null): string {
    const url = GUIDE_LINKS[key];
    return project && key !== 'googleConsole' && url.startsWith('https://console.cloud.google.com/') ? `${url}?project=${encodeURIComponent(project)}` : url;
}

/** Valores que el hub calcula para copiar (`section.info.guide.<clave>`); su nombre va en `guides.values.<clave>`. */
export type GuideValueKey =
    | 'site_url'
    | 'domain'
    | 'callback_url'
    | 'webhook_url'
    | 'whatsapp_fields'
    | 'page_fields'
    | 'instagram_fields'
    | 'whatsapp_permissions'
    | 'login_permissions'
    | 'authorized_domain'
    | 'scopes'
    | 'products'
    | 'legacy_callback_url'
    | 'picker_sites'
    | 'configuration_set'
    | 'iam_policy'
    | 'sns_policy_statement'
    | 'privacy_url'
    | 'terms_url'
    | 'deletion_url'
    | 'deletion_callback_url'
    | 'mercadopago_webhook_url'
    | 'mercadopago_events'
    | 'paypal_webhook_url';

/** Lo que ya se comprueba con lo guardado, además de los campos del paso. */
type GuideCheck = (section: SettingsSection) => boolean;

export interface GuideStep {
    id: string;
    links?: GuideLinkKey[];
    values?: GuideValueKey[];
    /** Campos de la sección que este paso llena: el paso queda listo cuando todos están configurados. */
    fields?: string[];
    /** Otra señal de que el paso está hecho (una cuenta conectada, el configuration set listo…). */
    check?: GuideCheck;
}

export interface PlatformGuide {
    section: GuideSection;
    /** Minutos aproximados sin contar las revisiones de Meta, Google o TikTok. */
    minutes: number;
    steps: GuideStep[];
}

const accountsConnected: GuideCheck = (s) => (s.info.connected_accounts ?? 0) > 0;
const sesReady: GuideCheck = (s) => s.info.last_setup?.status === 'ok';
const sectionOn: GuideCheck = (s) => s.info.configured === true;
const pickerReady: GuideCheck = (s) => s.info.picker?.ready === true;

export const PLATFORM_GUIDES: Record<GuideSection, PlatformGuide> = {
    mail: {
        section: 'mail',
        minutes: 15,
        steps: [
            { id: 'provider', links: ['emailitSmtp', 'brevoSmtp', 'googleAppPasswords'] },
            { id: 'domain' },
            { id: 'server', fields: ['smtp_host', 'smtp_port', 'smtp_encryption'] },
            { id: 'login', fields: ['smtp_username', 'smtp_password'] },
            { id: 'sender', fields: ['from_address', 'from_name'], check: sectionOn },
            { id: 'test' },
        ],
    },
    ses: {
        section: 'ses',
        minutes: 30,
        steps: [
            { id: 'region', links: ['awsSes'], fields: ['region'] },
            { id: 'identity', links: ['awsSes'] },
            { id: 'sandbox', links: ['awsSandbox'] },
            { id: 'topic', links: ['awsSns'], values: ['webhook_url', 'sns_policy_statement'], fields: ['sns_topic_arn'] },
            { id: 'user', links: ['awsIam'], values: ['iam_policy', 'configuration_set'], fields: ['key', 'secret'] },
            { id: 'prepare', check: sesReady },
        ],
    },
    meta: {
        section: 'meta',
        minutes: 60,
        steps: [
            { id: 'legal', links: ['metaDataDeletion'], values: ['privacy_url', 'terms_url', 'deletion_callback_url', 'deletion_url'] },
            { id: 'business', links: ['metaBusiness', 'metaSecurity'] },
            { id: 'app', links: ['metaApps'], values: ['site_url', 'domain', 'privacy_url', 'terms_url', 'deletion_callback_url'], fields: ['app_id', 'app_secret'] },
            { id: 'login', values: ['domain', 'callback_url'], links: ['metaLoginBusiness'] },
            { id: 'whatsapp', values: ['whatsapp_permissions'], fields: ['es_config_id'], links: ['metaTechProvider'] },
            { id: 'ads', values: ['login_permissions'], fields: ['login_config_id'] },
            { id: 'webhooks', values: ['webhook_url', 'whatsapp_fields', 'page_fields', 'instagram_fields'], fields: ['webhook_verify_token'] },
            { id: 'review', links: ['metaLeadTest'] },
            { id: 'live', check: accountsConnected },
        ],
    },
    google: {
        section: 'google',
        minutes: 45,
        steps: [
            { id: 'project', links: ['googleConsole', 'googleAdsApi', 'googleDataManagerApi', 'googleAnalyticsApi', 'googleCalendarApi', 'googleSheetsApi', 'googleDriveApi'] },
            { id: 'branding', links: ['googleBranding', 'googleSearchConsole'], values: ['authorized_domain', 'site_url', 'privacy_url', 'terms_url'] },
            { id: 'audience', links: ['googleAudience'] },
            { id: 'scopes', links: ['googleDataAccess'], values: ['scopes'] },
            { id: 'client', links: ['googleClients'], values: ['callback_url', 'legacy_callback_url'], fields: ['client_id', 'client_secret'] },
            { id: 'sheets', links: ['googleLibrary', 'googleCredentials'], values: ['picker_sites'], check: pickerReady },
            { id: 'ads', links: ['googleAdsAccess'] },
            { id: 'verification', links: ['googleVerification'] },
        ],
    },
    tiktok: {
        section: 'tiktok',
        minutes: 20,
        steps: [
            { id: 'developer', links: ['tiktokPortal'] },
            { id: 'app', links: ['tiktokPortal'], values: ['callback_url'] },
            { id: 'review' },
            { id: 'keys', fields: ['app_id', 'app_secret'] },
        ],
    },
    // LinkedIn (0.66.0): la app con sus productos, la dirección de vuelta, el webhook de Lead Sync y las llaves.
    linkedin: {
        section: 'linkedin',
        minutes: 20,
        steps: [
            { id: 'app', links: ['linkedinApps'] },
            { id: 'products', values: ['products'], links: ['linkedinProducts'] },
            { id: 'auth', values: ['callback_url'] },
            { id: 'keys', fields: ['client_id', 'client_secret'] },
            // Después de las claves: LinkedIn comprueba la dirección del webhook con el Client Secret ya guardado aquí.
            { id: 'webhook', values: ['webhook_url'] },
            { id: 'review' },
        ],
    },
    microsoft: {
        section: 'microsoft',
        minutes: 15,
        steps: [
            { id: 'register', links: ['entraApps'], values: ['callback_url'], fields: ['client_id'] },
            { id: 'secret', fields: ['client_secret'] },
            { id: 'permissions', values: ['scopes'] },
        ],
    },
    ai: {
        section: 'ai',
        minutes: 10,
        steps: [
            { id: 'account', links: ['anthropicBilling'] },
            { id: 'key', links: ['anthropicKeys'], fields: ['api_key'] },
            { id: 'limit', links: ['anthropicWorkspaces'], fields: ['monthly_budget_usd'] },
            { id: 'enable', check: sectionOn },
            { id: 'media' },
        ],
    },
    payments: {
        section: 'payments',
        minutes: 25,
        steps: [
            { id: 'accounts', links: ['paypalBusiness'] },
            { id: 'mpApp', links: ['mercadopagoApps'] },
            { id: 'mpToken', links: ['mercadopagoApps'], fields: ['mercadopago_access_token'] },
            { id: 'mpWebhook', values: ['mercadopago_webhook_url', 'mercadopago_events'], fields: ['mercadopago_webhook_secret'] },
            { id: 'paypalApp', links: ['paypalApps'], fields: ['paypal_client_id', 'paypal_client_secret'] },
            { id: 'paypalWebhook', values: ['paypal_webhook_url'], fields: ['paypal_webhook_id'] },
            { id: 'try', links: ['mercadopagoTests'] },
        ],
    },
    monitor: {
        section: 'monitor',
        minutes: 10,
        steps: [
            { id: 'account', links: ['betterStack', 'betterStackDocs'] },
            { id: 'heartbeats', fields: ['heartbeat_health', 'heartbeat_streams', 'heartbeat_queues'] },
            { id: 'alerts' },
        ],
    },
};

export function isGuideSection(key: string): key is GuideSection {
    return (GUIDE_SECTIONS as readonly string[]).includes(key);
}

export type GuideStepStatus = 'done' | 'todo' | 'unknown';

/**
 * El estado de cada paso con lo que está guardado: listo si todos sus campos están configurados (y su señal propia, si
 * la tiene, también), pendiente si falta algo, y sin estado si desde aquí no se puede saber (pasos que se hacen solo en
 * la consola del proveedor).
 */
export function stepStatus(step: GuideStep, section: SettingsSection): GuideStepStatus {
    const fields = step.fields ?? [];
    if (fields.length === 0 && !step.check) return 'unknown';
    const filled = fields.every((key) => section.fields.find((f) => f.key === key)?.configured === true);
    const checked = step.check ? step.check(section) : true;
    return filled && checked ? 'done' : 'todo';
}

export interface GuideProgress {
    statuses: GuideStepStatus[];
    done: number;
    /** Pasos que se pueden comprobar desde el panel. */
    total: number;
    complete: boolean;
}

export function guideProgress(guide: PlatformGuide, section: SettingsSection): GuideProgress {
    const statuses = guide.steps.map((s) => stepStatus(s, section));
    const total = statuses.filter((s) => s !== 'unknown').length;
    const done = statuses.filter((s) => s === 'done').length;
    return { statuses, done, total, complete: total > 0 && done === total };
}

export type GuideValue = { key: GuideValueKey; text: string; list: string[] | null; multiline: boolean };

/**
 * Los valores de un paso tal como los calculó el hub (`info.guide`); el que no vino (p. ej. la dirección del cliente
 * viejo de la agenda) no se muestra. Una lista se copia una por línea y se ve como chips.
 */
export function stepValues(step: GuideStep, section: SettingsSection): GuideValue[] {
    const source = section.info.guide ?? {};
    const out: GuideValue[] = [];
    for (const key of step.values ?? []) {
        const raw = source[key];
        if (Array.isArray(raw)) {
            const list = raw.filter((v): v is string => typeof v === 'string' && v !== '');
            if (list.length > 0) out.push({ key, text: list.join('\n'), list, multiline: false });
        } else if (typeof raw === 'string' && raw !== '') {
            out.push({ key, text: raw, list: null, multiline: raw.includes('\n') });
        }
    }
    return out;
}

/** Abierta si la sección todavía no funciona; cerrada si ya está lista (se abre con un clic). */
export function guideStartsOpen(section: SettingsSection, progress: GuideProgress): boolean {
    if (section.info.configured === true) return false;
    if (section.info.configured === false) return true;
    return !progress.complete;
}

/* ── Conexiones de cada espacio de trabajo ─────────────────────────────────────────────────────────────────────────── */

/**
 * Tarjetas de Conexiones (`CardKey` de features/connections/hub.ts) con una guía «Antes de conectar»
 * (`guides.connections.<tarjeta>`: need, steps, notes, problems). Sin importar el tipo, así Plataforma no arrastra los
 * textos de Conexiones.
 */
export const CONNECTION_GUIDES = [
    'web',
    'whatsapp',
    'messenger',
    'instagram',
    'email',
    'sms',
    'meta',
    'google',
    'tiktok',
    'linkedin',
    'calendar',
    'payments',
    // Google Sheets (0.90.0).
    'sheets',
    // Fuera de Conexiones (0.81.0): la clave propia en Ajustes → IA, los webhooks y el servidor MCP, y las acciones del agente.
    'aiKey',
    'webhooks',
    'mcp',
    'actions',
] as const;
export type ConnectionGuideCard = (typeof CONNECTION_GUIDES)[number];

/** Los paneles que hacen falta para conectar cada cosa, con un botón debajo de los pasos (0.81.0). */
export const CONNECTION_LINKS: Partial<Record<ConnectionGuideCard, readonly GuideLinkKey[]>> = {
    whatsapp: ['metaBusiness', 'metaWhatsApp'],
    messenger: ['metaBusiness'],
    instagram: ['metaBusiness'],
    meta: ['metaBusiness', 'metaEvents'],
    google: ['googleAds', 'googleAnalytics'],
    tiktok: ['tiktokAds'],
    linkedin: ['linkedinCampaign'],
    payments: ['mercadopagoApps', 'wompiAccount'],
    aiKey: ['anthropicKeys', 'openaiKeys', 'geminiKeys', 'openrouterKeys'],
    mcp: ['claudeConnectors'],
};

export function hasConnectionGuide(card: string): card is ConnectionGuideCard {
    return (CONNECTION_GUIDES as readonly string[]).includes(card);
}

/**
 * Problema y arreglo de «Si algo falla». Con `id`, un aviso puede abrir la guía justo ahí («Ver cómo se arregla», 0.81.0);
 * `links` son claves de `GUIDE_LINKS`: el botón al panel donde se arregla.
 */
export interface GuideProblem {
    problem: string;
    fix: string;
    id?: string;
    links?: string[];
    /** A quiénes les pasa, si no es a todos: los proveedores de la clave de IA (0.84.0). */
    only?: string[];
}

export const problemLinks = (p: GuideProblem): GuideLinkKey[] => textList(p.links).filter(isGuideLink);

/** Lo que abre «Ver cómo se arregla»: un problema, o la lista completa. `at` cambia en cada clic, para volver a llevar ahí. */
export interface GuideFocus {
    problem: string | null;
    at: number;
}

/** Lee del archivo de textos una lista (de textos o de problemas), sin romper si falta o vino con otra forma. */
export function textList(raw: unknown): string[] {
    return Array.isArray(raw) ? raw.filter((v): v is string => typeof v === 'string' && v.trim() !== '') : [];
}

export function problemList(raw: unknown): GuideProblem[] {
    if (!Array.isArray(raw)) return [];
    return raw.filter(
        (v): v is GuideProblem => typeof v === 'object' && v !== null && typeof (v as GuideProblem).problem === 'string' && typeof (v as GuideProblem).fix === 'string',
    );
}

/**
 * La guía de la app de LinkedIn también en su tarjeta de Conexiones (0.66.0), para quien administra la plataforma: arma
 * la sección de ajustes con lo que dice la lista de conexiones (si faltan las llaves, la dirección de vuelta, el webhook
 * y los productos), así los pasos se marcan listos igual que en Plataforma → Ajustes.
 */
export function linkedinGuideSection(info: { configured: boolean; missing: string[]; redirect_uri: string | null; guide?: { webhook_url: string; products: string[] } | null }): SettingsSection {
    const field = (key: string, type: SettingField['type']): SettingField => ({
        key,
        type,
        options: null,
        min: null,
        max: null,
        generate: null,
        value: null,
        fallback: null,
        source: null,
        configured: !info.missing.includes(`linkedin.${key}`),
        hint: null,
    });
    return {
        key: 'linkedin',
        fields: [field('client_id', 'text'), field('client_secret', 'secret')],
        info: {
            configured: info.configured,
            guide: {
                ...(info.redirect_uri ? { callback_url: info.redirect_uri } : {}),
                ...(info.guide ? { webhook_url: info.guide.webhook_url, products: info.guide.products } : {}),
            },
        },
    };
}
