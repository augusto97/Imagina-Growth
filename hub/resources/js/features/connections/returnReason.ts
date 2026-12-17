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
] as const;

/** Lo mismo que valida el hub: solo minúsculas y guion bajo, así un parámetro de la URL no inyecta texto. */
export function safeDetail(value: string | null): string | null {
    return value !== null && /^[a-z][a-z_]{1,39}$/.test(value) ? value : null;
}

/** El motivo en palabras y, si llegó, qué revisar según el código de la empresa. */
export function returnReason(t: TFunction, motivo: string | null, detalle: string | null): string {
    const reason = t(`connections.reason.${motivo ?? 'provider'}`, { defaultValue: t('connections.reason.provider') });
    const code = safeDetail(detalle);
    if (code === null) return reason;
    const known = (KNOWN_DETAILS as readonly string[]).includes(code);
    return `${reason} ${known ? t(`connections.detail.${code}`) : t('connections.detail.other', { code })}`;
}
