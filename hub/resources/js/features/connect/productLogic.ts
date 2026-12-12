import type { Workspace } from '@/api/types';

/*
 * Lógica pura de /conectar-producto (0.34.0, revisión de módulos A14; docs/api-publica.md §8.1): un producto de Imagina
 * (CRM, Base, Propuestas, Reports, Search, Turbo) manda aquí a la persona para conectarse sin copiar el token. Elige el
 * negocio, aprueba y vuelve al producto con un código de un solo uso.
 */

/** Lo que el producto manda y la pantalla reenvía tal cual al hub (nada más). */
export const PRODUCT_PARAMS = ['client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'webhook_url'] as const;

export type ProductParams = Partial<Record<(typeof PRODUCT_PARAMS)[number], string>>;

export function productParams(search: URLSearchParams): ProductParams {
    const out: ProductParams = {};
    for (const key of PRODUCT_PARAMS) {
        const value = search.get(key);
        if (value !== null && value !== '') out[key] = value;
    }
    return out;
}

/** La consulta para el hub, en el mismo orden siempre (también la clave de la caché). */
export function productQuery(params: ProductParams): string {
    const q = new URLSearchParams();
    for (const key of PRODUCT_PARAMS) {
        const value = params[key];
        if (value !== undefined) q.set(key, value);
    }
    return q.toString();
}

/** Los negocios donde la persona puede conectar productos (administra la API). */
export function productWorkspaces(workspaces: Workspace[] | undefined): Workspace[] {
    return (workspaces ?? []).filter((w) => w.abilities.includes('manageApi'));
}

/** ¿El plan del negocio incluye la API? Sin la lista de módulos no se sabe: se deja elegir y el hub decide. */
export function workspaceHasApi(workspace: Workspace): boolean {
    return workspace.modules === undefined || workspace.modules.includes('api');
}

/** El negocio elegido al abrir: con uno solo que tenga la API, ese; con varios, ninguno (la persona elige). */
export function initialProductWorkspace(eligible: Workspace[]): string {
    const usable = eligible.filter(workspaceHasApi);
    return eligible.length === 1 && usable.length === 1 ? (usable[0]?.id ?? '') : '';
}

/** Los errores que el hub manda a esta pantalla en lugar de volver al producto (`?error=`). */
export type ProductLinkError = 'invalid_client' | 'invalid_redirect_uri' | 'invalid_request' | 'other';

export function productLinkError(search: URLSearchParams): ProductLinkError | null {
    const error = search.get('error');
    if (error === null) return null;
    return error === 'invalid_client' || error === 'invalid_redirect_uri' || error === 'invalid_request' ? error : 'other';
}

/** El texto de un alcance (`contacts:read` → `integrations.scope.contacts_read`). */
export const scopeKey = (scope: string): string => `integrations.scope.${scope.replace(':', '_')}`;
