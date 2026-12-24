import type { AgencyClient } from './api';

export const clientMoney: NonNullable<AgencyClient['money']> = { currency: 'COP', total: '0', orders: 0, store_total: '0', share_pct: 0, previous_total: '0', delta_pct: null, top_module: null };

/* Un cliente del panel de agencia para las pruebas (agency.test.ts y health.test.tsx): todo en orden por defecto. */
export const agencyClient = (over: Partial<AgencyClient> & { name: string }): AgencyClient => ({
    id: `ws_${over.name}`,
    account: { id: 'acc_1', name: 'Imagina La Web' },
    country: 'CO',
    currency: 'COP',
    pending: false,
    failed: false,
    health: { status: 'healthy', sites: 1, connected: 1, last_event_at: null, minutes_since_event: 5 },
    money: clientMoney,
    critical_insights: 0,
    usage: { plan: 'growth', metric: 'orders', used: 10, limit: 100, pct: 10 },
    billing: { status: 'active', trial_ends_at: null, grace_ends_at: null },
    conversations: {
        whatsapp: { state: 'active', accounts: 1, active: 1 },
        agent: { state: 'on', mode: 'auto', ai_reason: null },
        waiting: { count: 0, oldest_since: null, minutes: null },
        setup: { finished: true, completed: 6, total: 6 },
        sales: { currency: 'COP', total: '0.00', orders: 0 },
    },
    fallen: [],
    state: { level: 'ok', reason: null, signals: [], urgency: 11 },
    ...over,
});
