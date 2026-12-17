import type { LeadAdSource, LeadAdsState } from './types';

/*
 * Lógica pura de Leads de anuncios (probada con Vitest): qué cuentas publicitarias de LinkedIn faltan por prender y la
 * línea de la última revisión de una cuenta en palabras (0.66.0).
 */

/** Las cuentas publicitarias autorizadas en LinkedIn que todavía no reciben leads aquí (las prendidas o con error no). */
export function linkedinAccountsToAdd(state: Pick<LeadAdsState['linkedin'], 'ad_accounts' | 'accounts'>): { urn: string; name: string }[] {
    const taken = new Set(state.accounts.map((a) => a.ad_account).filter((urn): urn is string => typeof urn === 'string'));
    return state.ad_accounts.filter((a) => !taken.has(a.urn));
}

/** La cuenta que se propone al prender: la elegida en la conexión si está libre, si no la primera libre. */
export function linkedinDefaultAccount(state: Pick<LeadAdsState['linkedin'], 'ad_accounts' | 'accounts' | 'ad_account'>): string {
    const free = linkedinAccountsToAdd(state);
    return free.find((a) => a.urn === state.ad_account)?.urn ?? free[0]?.urn ?? '';
}

export type SyncLine = { key: 'syncError'; error: string } | { key: 'syncedAt'; at: string } | { key: 'notSynced' };

/** La última revisión de una cuenta de LinkedIn: el error en palabras si falló, cuándo se revisó o que todavía no. */
export function linkedinSyncLine(source: Pick<LeadAdSource, 'sync_error' | 'last_sync_at'>): SyncLine {
    if (source.sync_error) return { key: 'syncError', error: source.sync_error };
    if (source.last_sync_at) return { key: 'syncedAt', at: source.last_sync_at };
    return { key: 'notSynced' };
}
