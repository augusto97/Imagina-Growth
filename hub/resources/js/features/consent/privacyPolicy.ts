import type { TFunction } from 'i18next';
import type { PlanModule } from '@/api/types';
import type { ChannelAccount } from '@/features/channels/api';

/*
 * La política de privacidad guiada (0.34.0, revisión de módulos M13; cumplimiento.md §11, generador de cláusulas
 * [validar con el abogado]): con el nombre del responsable, un contacto y para qué usa los datos, arma un texto base con lo
 * que la plataforma hace con los datos de sus clientes, para que el negocio lo revise con su abogado y lo publique. No se
 * guarda nada: el negocio publica el texto en su sitio y pega el enlace en «Política de privacidad». Lógica pura con
 * pruebas (privacyPolicy.test.tsx).
 */

export const POLICY_PURPOSES = ['whatsapp', 'email', 'sms', 'analytics', 'ads', 'ai'] as const;
export type PolicyPurpose = (typeof POLICY_PURPOSES)[number];
export type PolicyPurposes = Record<PolicyPurpose, boolean>;

/**
 * Los proveedores que tratan datos por cuenta de la plataforma (subencargados, cumplimiento.md §1), en este orden. Desde
 * la 0.58.0 también los de correo y SMS con la cuenta propia del negocio (Mailgun según la región de su cuenta).
 */
export const POLICY_PROCESSORS = [
    'hosting',
    'meta',
    'amazon_ses',
    'amazon_in',
    'brevo',
    'mailgun',
    'mailgun_eu',
    'postmark',
    'resend',
    'sendgrid',
    'twilio',
    'infobip',
    'bulkgate',
    'anthropic',
    'google',
    'tiktok',
] as const;
export type PolicyProcessor = (typeof POLICY_PROCESSORS)[number];

/**
 * Con qué proveedores envía el negocio el correo y los SMS (0.58.0), según sus cuentas conectadas: null si no tiene
 * cuentas de ese canal (entonces se nombra el de la plataforma: Amazon SES o Twilio); una lista vacía si las que tiene no
 * se nombran (su propio servidor SMTP).
 */
export interface PolicyChannels {
    email: PolicyProcessor[] | null;
    sms: PolicyProcessor[] | null;
    /** Los correos de sus clientes entran a la bandeja (0.96.0) y los recibe Amazon. */
    receives: boolean;
}

const ACCOUNT_PROCESSOR: Partial<Record<string, PolicyProcessor>> = {
    ses: 'amazon_ses',
    brevo: 'brevo',
    postmark: 'postmark',
    resend: 'resend',
    sendgrid: 'sendgrid',
    twilio: 'twilio',
    infobip: 'infobip',
    bulkgate: 'bulkgate',
};

/** Los proveedores de correo y SMS de las cuentas conectadas (las desconectadas no cuentan), y si recibe correos (`GET mailboxes`). */
export function policyChannels(
    accounts: readonly Pick<ChannelAccount, 'channel' | 'provider' | 'status' | 'region'>[] | null | undefined,
    boxes?: { via: string; data: readonly unknown[] },
): PolicyChannels {
    const pick = (channel: 'email' | 'sms'): PolicyProcessor[] | null => {
        const list = (accounts ?? []).filter((a) => a.channel === channel && a.status !== 'disconnected');
        if (list.length === 0) return null;
        return list.flatMap((a) => {
            const processor = a.provider === 'mailgun' ? (a.region === 'eu' ? 'mailgun_eu' : 'mailgun') : ACCOUNT_PROCESSOR[a.provider];
            return processor ? [processor] : [];
        });
    };
    return { email: pick('email'), sms: pick('sms'), receives: boxes !== undefined && boxes.via === 'amazon' && boxes.data.length > 0 };
}

/** La ley que se cita: Colombia, México, Venezuela o, para otro país, el estándar de Colombia sin citar leyes. */
export type PolicyLaw = 'CO' | 'MX' | 'VE' | 'other';

export interface PolicyInput {
    business: string;
    /** El nombre de la plataforma que ve el negocio (su marca blanca, si tiene). */
    platform: string;
    country: string;
    contact: string;
    purposes: PolicyPurposes;
    /** Y-m-d de la vigencia. */
    date: string;
    locale: string;
    /** Recibe llamadas de WhatsApp (0.35.0): se dice qué se guarda de una llamada y que no se graba. */
    calls?: boolean;
    /** Los proveedores de correo y SMS de sus cuentas (0.58.0); sin esto, Amazon SES y Twilio. */
    channels?: PolicyChannels;
    /** El proveedor de los servidores de la plataforma y su país (`workspace.hosting`); sin él, un texto sin nombre. */
    hosting?: PolicyHosting | null;
}

export interface PolicyHosting {
    provider: string | null;
    country: string | null;
}

export interface PolicySection {
    key: string;
    title: string;
    paragraphs: string[];
    /** Una lista después de los párrafos (los proveedores). */
    items?: string[];
}

export function policyLaw(country: string): PolicyLaw {
    return country === 'CO' || country === 'MX' || country === 'VE' ? country : 'other';
}

/** Lo que se marca al abrir: WhatsApp, correo y medición; la IA si el plan la trae; SMS y anuncios, apagados. */
export function defaultPurposes(modules: readonly PlanModule[] | null | undefined): PolicyPurposes {
    const ai = modules == null || modules.includes('ai') || modules.includes('ai_agent');
    return { whatsapp: true, email: true, sms: false, analytics: true, ads: false, ai };
}

/**
 * Los proveedores que hay que nombrar según lo que el negocio usa (el alojamiento, siempre, con el proveedor de
 * `workspace.hosting`; Meta también con las llamadas
 * de WhatsApp). El correo y los SMS, con los proveedores de sus cuentas (`channels`, 0.58.0) o, si no tiene, los de la
 * plataforma.
 */
export function policyProcessors(p: PolicyPurposes, calls = false, channels?: PolicyChannels): PolicyProcessor[] {
    const email = new Set<PolicyProcessor>(p.email ? (channels?.email ?? ['amazon_ses']) : []);
    const sms = new Set<PolicyProcessor>(p.sms ? (channels?.sms ?? ['twilio']) : []);
    const on = (k: PolicyProcessor): boolean => {
        switch (k) {
            case 'hosting':
                return true;
            case 'meta':
                return p.whatsapp || p.ads || calls;
            case 'anthropic':
                return p.ai;
            case 'google':
            case 'tiktok':
                return p.ads;
            case 'amazon_in':
                return channels?.receives === true;
            default:
                return email.has(k) || sms.has(k);
        }
    };
    return POLICY_PROCESSORS.filter(on);
}

/** La línea del alojamiento con el proveedor y el país que da el servidor (config `igr.legal.hosting_*`). */
export function hostingLine(t: TFunction, hosting: PolicyHosting | null | undefined): string {
    const provider = hosting?.provider?.trim() ?? '';
    const country = hosting?.country?.trim() ?? '';
    if (provider === '') return t('consent.policyGuide.processor.hostingUnknown');
    return country === '' ? t('consent.policyGuide.processor.hostingNoCountry', { provider }) : t('consent.policyGuide.processor.hosting', { provider, country });
}

/** El contacto para temas de datos: un correo o un número (con o sin +, espacios y guiones). */
export function contactProblem(contact: string): 'missing' | 'invalid' | null {
    const value = contact.trim();
    if (value === '') return 'missing';
    if (/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value)) return null;
    const digits = value.replace(/[\s().-]/g, '');
    return /^\+?\d{7,15}$/.test(digits) ? null : 'invalid';
}

/** El nombre del documento según el país: en México es «Aviso de privacidad». */
export function policyTitle(t: TFunction, country: string): string {
    const law = policyLaw(country);
    return t(`consent.policyGuide.docTitle.${law === 'VE' ? 'other' : law}`);
}

function longDate(ymd: string, locale: string): string {
    const [y, m, d] = ymd.split('-').map(Number);
    return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }).format(
        new Date(Date.UTC(y ?? 2026, (m ?? 1) - 1, d ?? 1, 12)),
    );
}

/** Las secciones del texto, en orden. Solo nombra las finalidades y los proveedores que el negocio marcó. */
export function policySections(t: TFunction, input: PolicyInput): PolicySection[] {
    const k = (key: string, values: Record<string, string> = {}) => t(`consent.policyGuide.section.${key}`, values);
    const law = policyLaw(input.country);
    const p = input.purposes;
    const contact = input.contact.trim();
    const business = input.business.trim();

    const data = [k('data.base'), k('data.orders')];
    if (p.analytics) data.push(k('data.browsing'));
    // Llamadas de WhatsApp (0.35.0): se guarda cuándo, cuánto duró y quién atendió; nunca el audio ni el texto.
    if (input.calls === true) data.push(k('data.calls'));
    data.push(k('data.none'));

    const purposes = [k('purposes.primary')];
    for (const key of ['whatsapp', 'email', 'sms', 'analytics', 'ads', 'ai'] as const) {
        if (p[key]) purposes.push(k(`purposes.${key}`));
    }
    if (law === 'MX' && (p.whatsapp || p.email || p.sms || p.analytics || p.ads)) purposes.push(k('purposes.secondaryMX'));

    const consent = [k('consent.body', { contact })];
    if (law === 'CO') consent.push(k('consent.hoursCO'));

    return [
        { key: 'responsible', title: k('responsible.title'), paragraphs: [k('responsible.body', { business, contact })] },
        { key: 'data', title: k('data.title'), paragraphs: data },
        { key: 'purposes', title: k('purposes.title'), paragraphs: purposes },
        { key: 'consent', title: k('consent.title'), paragraphs: consent },
        {
            key: 'processors',
            title: k('processors.title'),
            paragraphs: [k('processors.body', { platform: input.platform })],
            items: policyProcessors(p, input.calls === true, input.channels).map((x) => (x === 'hosting' ? hostingLine(t, input.hosting) : t(`consent.policyGuide.processor.${x}`))),
        },
        { key: 'transfer', title: k('transfer.title'), paragraphs: [k('transfer.body', { where: t(`consent.policyGuide.outside.${law}`) })] },
        { key: 'rights', title: k('rights.title'), paragraphs: [k(`rights.${law}`)] },
        {
            key: 'exercise',
            title: k('exercise.title'),
            paragraphs: [k('exercise.body', { contact }), k(`exercise.${law === 'MX' ? 'MX' : law === 'CO' ? 'CO' : 'other'}`)],
        },
        { key: 'retention', title: k('retention.title'), paragraphs: [k('retention.body')] },
        { key: 'validity', title: k('validity.title'), paragraphs: [k('validity.body', { date: longDate(input.date, input.locale) })] },
    ];
}

/** El texto para copiar: el título, cada sección con su título y sus párrafos, y los proveedores con guiones. */
export function policyText(title: string, sections: readonly PolicySection[]): string {
    const parts = [title];
    for (const s of sections) {
        const block = [s.title, ...s.paragraphs, ...(s.items ?? []).map((i) => `- ${i}`)];
        parts.push(block.join('\n'));
    }
    return parts.join('\n\n');
}
