import type { AgencyEarningsAccount, ClientEarnings, ClientPrice } from './api';

/* La cuenta de una agencia para las pruebas: el 10 de diciembre, con un plan de $390.000. */

export const priceOf = (over: Partial<ClientPrice> = {}): ClientPrice => ({
    amount: '400000.00', currency: 'COP', every: 'month', day: 5, month: null, monthly: '400000.00', from: '2026-10-01', until: null, next_charge: '2027-01-05', saved_today: false, ...over,
});

export const earningsClient = (name: string, over: Partial<ClientEarnings> = {}): ClientEarnings => ({
    id: `ws_${name}`, name, currency: 'COP', state: 'none', price: null, counts: false, counted: null, cost: { currency: 'COP', plan: '195000.00', ai: '0.00', total: '195000.00' }, left: null, ...over,
});

export const earningsAccount = (over: Partial<AgencyEarningsAccount> = {}): AgencyEarningsAccount => ({
    id: 'acc_1', name: 'Imagina La Web', own: 'ws_agency', today: '2026-12-10', month: '2026-12', currency: 'COP', income: [], last_month: [],
    cost: { clients: 2, currency: 'COP', name: 'Agencia', plan: '390000.00', ai: '0.00', ai_month: '2026-11', ai_unknown: false, total: '390000.00' },
    left: [], total: null, rates: { COP: 1 }, missing: 0, gone: [], due: [], clients: [], ...over,
});
