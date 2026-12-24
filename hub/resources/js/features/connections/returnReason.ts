import type { TFunction } from 'i18next';
import type { GuideLinkKey } from '@/features/guides/model';

/**
 * Códigos de error de la empresa que llegan en la vuelta de una conexión (`detalle`, 0.52.1) y tienen su texto con
 * lo que hay que revisar. Otro código se muestra tal cual para que soporte lo busque.
 */
export const KNOWN_DETAILS = [
    'redirect_uri_mismatch',
    'invalid_client',
    'unauthorized_client',
    'invalid_grant',
    'invalid_scope',
    'admin_policy_enforced',
    'org_internal',
    'no_refresh_token',
    // LinkedIn (0.66.0): la app no tiene el producto de un permiso que no se pudo quitar (la cuenta publicitaria).
    'unauthorized_scope_error',
    // Microsoft (0.69.7): la empresa exige que un administrador apruebe la app, o la cuenta no tiene buzón en la nube.
    'admin_consent_required',
    'no_mailbox',
    // Google (0.69.8): desmarcó uno de los dos permisos del calendario. Los de anuncios y Analytics, 0.81.0.
    'calendar_scopes',
    'ads_scopes',
    // Google Sheets (0.90.0): el permiso de crear hojas y escribir en ellas.
    'sheets_scopes',
] as const;

/** De quién es la app con la que se conecta: Google Sheets usa la misma app de Google que los anuncios (0.90.0). */
export const companyOf = (provider: string): string => (provider === 'sheets' ? 'google' : provider);

/** Códigos con un texto propio de esa empresa (`connections.detailBy.<empresa>.<código>`, 0.69.7); los demás, el común. */
export const PROVIDER_DETAILS: Record<string, readonly string[]> = {
    microsoft: ['invalid_client', 'unauthorized_client', 'no_refresh_token', 'invalid_scope'],
    // TikTok: código vencido o usado (40110), llaves de la app (40101, 40113) y perfil de desarrollador (40124).
    tiktok: ['invalid_grant', 'invalid_client', 'developer_not_approved'],
    linkedin: ['invalid_client', 'unauthorized_client'],
};

/** Motivos con un texto propio de esa empresa (`connections.reasonBy.<empresa>.<motivo>`, 0.81.0); los demás, el común. */
export const PROVIDER_REASONS: Record<string, readonly string[]> = {
    meta: ['exchange', 'scopes', 'not_configured'],
    google: ['not_configured'],
    tiktok: ['exchange', 'not_configured'],
    linkedin: ['exchange', 'not_configured'],
    microsoft: ['exchange', 'not_configured'],
};

/** Lo mismo que valida el hub: solo minúsculas y guion bajo, así un parámetro de la URL no inyecta texto. */
export function safeDetail(value: string | null): string | null {
    return value !== null && /^[a-z][a-z_]{1,39}$/.test(value) ? value : null;
}

/** El motivo en palabras y, si llegó, qué revisar según el código de la empresa (`card`: google, microsoft, sheets…). */
export function returnReason(t: TFunction, motivo: string | null, detalle: string | null, card?: string | null): string {
    const provider = card ? companyOf(card) : card;
    const reason =
        provider && motivo !== null && PROVIDER_REASONS[provider]?.includes(motivo)
            ? t(`connections.reasonBy.${provider}.${motivo}`)
            : t(`connections.reason.${motivo ?? 'provider'}`, { defaultValue: t('connections.reason.provider') });
    const code = safeDetail(detalle);
    if (code === null) return reason;
    if (provider && PROVIDER_DETAILS[provider]?.includes(code)) return t(`connections.detailBy.${provider}.${code}`);
    // Con un código conocido, su texto lo dice todo: «la empresa no respondió, vuelve a intentarlo» delante confundía (0.81.0).
    return (KNOWN_DETAILS as readonly string[]).includes(code) ? t(`connections.detail.${code}`) : `${reason} ${t('connections.detail.other', { code })}`;
}

/** Lo que solo se arregla en la app de la plataforma (Plataforma → Ajustes y el panel de desarrollador). */
const PLATFORM_DETAILS: readonly string[] = ['redirect_uri_mismatch', 'invalid_client', 'unauthorized_client', 'invalid_scope', 'org_internal', 'unauthorized_scope_error', 'developer_not_approved'];

/** El panel de desarrollador de cada empresa, para quien administra la plataforma. */
const CONSOLE: Record<string, GuideLinkKey> = { meta: 'metaApps', google: 'googleClients', tiktok: 'tiktokPortal', linkedin: 'linkedinApps', microsoft: 'entraApps' };
const CONSOLE_BY_DETAIL: Record<string, GuideLinkKey> = { org_internal: 'googleAudience', invalid_scope: 'googleDataAccess' };

export interface FailureHelp {
    /** Quién lo arregla: la persona, la plataforma, el administrador de su empresa o el del espacio de trabajo. */
    who: 'you' | 'platform' | 'company' | 'workspace';
    /** Dónde se arregla (`GUIDE_LINKS`). Los de la plataforma solo se le muestran a quien la administra. */
    links: GuideLinkKey[];
    /** El `id` del problema en la guía de la tarjeta que lo explica, si lo tiene. */
    problems: string[];
}

/** Qué hacer con una conexión que falló (0.81.0): quién lo arregla, el enlace al lugar exacto y qué explica la guía. */
export function failureHelp(card: string, motivo: string | null, detalle: string | null): FailureHelp {
    const provider = companyOf(card);
    const code = safeDetail(detalle);
    const problems = [code, motivo].filter((v): v is string => v !== null);
    if (motivo === 'forbidden') return { who: 'workspace', links: [], problems };
    if (motivo === 'not_configured' || (code !== null && PLATFORM_DETAILS.includes(code))) {
        const link = (provider === 'google' && code !== null ? CONSOLE_BY_DETAIL[code] : undefined) ?? CONSOLE[provider];
        return { who: 'platform', links: link ? [link] : [], problems };
    }
    if (code === 'admin_policy_enforced') return { who: 'company', links: ['googleAdmin'], problems };
    if (code === 'admin_consent_required') return { who: 'company', links: [], problems };
    if (code === 'no_refresh_token') return { who: 'you', links: provider === 'microsoft' ? ['microsoftApps', 'microsoftConsent'] : ['googleLinkedApps'], problems };
    if (provider === 'meta' && (motivo === 'exchange' || motivo === 'scopes')) return { who: 'you', links: ['metaIntegrations'], problems };
    return { who: 'you', links: [], problems };
}
