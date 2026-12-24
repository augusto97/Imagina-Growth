import type { Me, Workspace } from '@/api/types';
import type { QuoteCan, QuoteDetail, QuoteFormData, QuoteLineData, QuoteRow, QuoteSettings, QuoteSettingsState, TemplateStatus } from './types';

/** Datos de las pruebas de las cotizaciones. */

export const workspace = {
    id: 'ws_1', name: 'Negocio de prueba', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', country: 'CO', abilities: ['useLeads', 'manageServices', 'viewAllContacts'], modules: ['services'],
} as unknown as Workspace;

export const me = { id: 'usr_1', name: 'Laura Díaz' } as unknown as Me;

export const cans = (more: Partial<QuoteCan> = {}): QuoteCan => ({ edit: true, send: true, remind: false, charge: false, pay: false, renew: false, accept: false, decline: false, cancel: false, delete: true, ...more });

export const row = (more: Partial<QuoteRow> = {}): QuoteRow => ({
    id: 'sqt_1', number: null, name: 'Cotización', title: null, state: 'draft', is_template: false, version: 1, revision: 1, total: '100000.00', currency: 'COP', count: 1, missing: 0,
    contact: { id: 'ct_1', name: 'María López', phone: '+573001112233', can_open: true }, conversation_id: 'cnv_1', lead_id: null, owner: { id: 'usr_1', name: 'Laura Díaz' }, via: 'inbox', valid_until: null, expires_at: null,
    sent_at: null, viewed_at: null, views: 0, reminded_at: null, accepted_at: null, decline: null, updated_at: '2027-01-04T13:00:00Z', money: null, can: cans(), ...more,
});

export const lineData = (more: Partial<QuoteLineData> = {}): QuoteLineData => ({
    id: 'sqi_1', name: 'Instalación', detail: null, unit: null, quantity: '1.000', price: '100000.00', discount_type: 'percent', discount: null, tax_rate: null, optional: false, chosen: false, source: 'hand', product_id: null, service_id: null, ...more,
});

export const input = (more: Partial<QuoteFormData> = {}): QuoteFormData => ({
    title: null, lines: [lineData()], taxes: 'none', tax_rate: null, deposit_type: 'none', deposit: null, terms: null, valid_days: 15, valid_until: null, verify: false, ...more,
});

export const detail = (more: Partial<QuoteDetail> = {}): QuoteDetail => {
    const data = more.input ?? input();
    return {
        ...row(more), input: data, lines: data.lines.map(() => ({ now: null, moved: false, gone: false })),
        totals: { subtotal: '100000.00', saved: '0.00', tax: '0.00', total: '100000.00', deposit: '0.00', balance: '100000.00', missing: 0 }, url: null, accepted: null, payments: [], history: [], ...more,
    };
};

export const template = (more: Partial<TemplateStatus> = {}): TemplateStatus => ({ status: 'approved', number: '300 555 0000', template: { id: 'tpl_1', name: 'tu_cotizacion_esta_lista' }, reason: null, advice: null, ...more });

/** Embudo → Ajustes → Cotizaciones. La necesita toda prueba que pinte los ajustes del embudo. */
export const settingsState = (settings: Partial<QuoteSettings> = {}, more: Partial<QuoteSettingsState> = {}): QuoteSettingsState => ({
    settings: { taxes: 'none', tax_rate: null, first_number: 1001, verify: false, win_on_accept: false, pay_by_hand: null, terms: null, ...settings }, next_number: 1001, last_number: null, template: template(), gateway: null, can_edit: true, ...more,
});
