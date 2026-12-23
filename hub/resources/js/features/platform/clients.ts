import type { PlatformAccount } from './api';

/* Los clientes de la plataforma (0.84.0): a quién se mira en la lista y cómo va cada uno. */

export type UsageState = 'ok' | 'warning' | 'critical';

/** Todos, con pagos atrasados, en prueba, cerca o por encima de su plan, o sin plan. */
export type ClientFilter = 'all' | 'late' | 'trial' | 'usage' | 'no_plan';
export const CLIENT_FILTERS: readonly ClientFilter[] = ['all', 'late', 'trial', 'usage', 'no_plan'];

/** El uso de un cliente es el del negocio que peor va. */
export function worstUsage(account: Pick<PlatformAccount, 'workspaces'>): UsageState {
    const states = account.workspaces.map((ws) => ws.usage.state);
    return states.includes('critical') ? 'critical' : states.includes('warning') ? 'warning' : 'ok';
}

const MATCHES: Record<ClientFilter, (account: PlatformAccount) => boolean> = {
    all: () => true,
    late: (a) => a.billing_status === 'grace' || a.billing_status === 'suspended' || a.overdue_invoices > 0,
    trial: (a) => a.billing_status === 'trial',
    usage: (a) => worstUsage(a) !== 'ok',
    no_plan: (a) => a.plan_id === null,
};

const plain = (text: string) =>
    text
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();

/** Por filtro y por texto: el nombre del cliente o el de alguno de sus negocios, sin fijarse en tildes. */
export function filterClients(accounts: readonly PlatformAccount[], filter: ClientFilter, search: string): PlatformAccount[] {
    const q = plain(search);
    return accounts.filter((a) => MATCHES[filter](a) && (q === '' || [a.name, ...a.workspaces.map((ws) => ws.name)].some((name) => plain(name).includes(q))));
}

export function clientFilterCounts(accounts: readonly PlatformAccount[]): Record<ClientFilter, number> {
    return Object.fromEntries(CLIENT_FILTERS.map((f) => [f, accounts.filter(MATCHES[f]).length])) as Record<ClientFilter, number>;
}
