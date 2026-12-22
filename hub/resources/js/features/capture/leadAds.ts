import type { LeadAdForm, LeadAdSource, LeadAdsState, LeadRecovery } from './types';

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

/** Los datos de contacto de un formulario de anuncios: van al perfil y siempre se guardan (sin ellos no hay a quién responderle). */
const CONTACT_KEYS = new Set(['email', 'work_email', 'phone_number', 'phone', 'work_phone_number', 'work_phone', 'full_name', 'first_name', 'last_name']);

/** Las preguntas que el negocio puede elegir no guardar (0.75.0). */
export function answerQuestions(form: Pick<LeadAdForm, 'questions'>): { key: string; label: string }[] {
    return form.questions.filter((q) => !CONTACT_KEYS.has(q.key)).map(({ key, label }) => ({ key, label }));
}

/** La línea de «Traer los que faltan» (0.80.0): qué texto va, con cuántos y si quedaron más por traer; null si no hay nada que decir. */
export function recoverLine(state: LeadRecovery | null): { key: string; count: number; more: boolean; tone: 'info' | 'error' } | null {
    if (!state) return null;
    if (state.status === 'error') return { key: 'capture.ads.recover.failed', count: 0, more: false, tone: 'error' };
    if (state.status === 'running') return { key: 'capture.ads.recover.running', count: 0, more: false, tone: 'info' };
    return { key: state.found > 0 ? 'capture.ads.recover.found' : 'capture.ads.recover.none', count: state.found, more: state.more, tone: 'info' };
}
