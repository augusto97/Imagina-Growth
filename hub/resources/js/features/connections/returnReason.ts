import type { TFunction } from 'i18next';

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
    // Google (0.69.8): desmarcó uno de los dos permisos del calendario.
    'calendar_scopes',
] as const;

/** Textos que ya dicen todo: van solos, sin el motivo genérico delante (0.69.7). */
const STANDALONE: readonly string[] = ['admin_consent_required', 'no_mailbox', 'calendar_scopes'];

/** Códigos con un texto propio de esa empresa (`connections.detailBy.<empresa>.<código>`, 0.69.7); los demás, el común. */
export const PROVIDER_DETAILS: Record<string, readonly string[]> = {
    microsoft: ['invalid_client', 'unauthorized_client', 'no_refresh_token'],
    // TikTok: código vencido o usado (40110), llaves de la app (40101, 40113) y perfil de desarrollador (40124).
    tiktok: ['invalid_grant', 'invalid_client', 'developer_not_approved'],
};

/** Lo mismo que valida el hub: solo minúsculas y guion bajo, así un parámetro de la URL no inyecta texto. */
export function safeDetail(value: string | null): string | null {
    return value !== null && /^[a-z][a-z_]{1,39}$/.test(value) ? value : null;
}

/** El motivo en palabras y, si llegó, qué revisar según el código de la empresa (`provider`: google, microsoft…). */
export function returnReason(t: TFunction, motivo: string | null, detalle: string | null, provider?: string | null): string {
    const reason = t(`connections.reason.${motivo ?? 'provider'}`, { defaultValue: t('connections.reason.provider') });
    const code = safeDetail(detalle);
    if (code === null) return reason;
    if (provider && PROVIDER_DETAILS[provider]?.includes(code)) return t(`connections.detailBy.${provider}.${code}`);
    if (STANDALONE.includes(code)) return t(`connections.detail.${code}`);
    const known = (KNOWN_DETAILS as readonly string[]).includes(code);
    return `${reason} ${known ? t(`connections.detail.${code}`) : t('connections.detail.other', { code })}`;
}
