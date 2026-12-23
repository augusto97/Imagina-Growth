import type { PackagePurchase, PurchaseDetail, SessionPackage } from './types';

/* Datos de prueba de los paquetes de sesiones: solo los usan las pruebas. */

export const yoga: SessionPackage = {
    id: 'pkg_1', name: '10 clases de yoga', services: [{ id: 'bs_1', name: 'Clase de yoga', active: true, color: null, slug: 'clase' }], sessions: 10, price: '450000.00', currency: 'COP',
    per_session: '45000.00', savings: '5000.00', valid_days: 90, return_hours: 24, book_after_expiry: false, on_page: true, on_chat: true, offer_when: null, state: 'on_sale', issue: null, sold: 0, in_use: 0,
};

export const bought: PackagePurchase = {
    id: 'pku_1', package_id: 'pkg_1', name: '10 clases de yoga', status: 'active', services: yoga.services, total: 10, used: 4, available: 6, lost: 0, price: '450000.00', currency: 'COP', per_session: '45000.00',
    expires_at: '2027-03-22T04:59:59Z', expires_in_days: 89, return_hours: 24, valid_days: 90, book_after_expiry: false, paid_at: '2026-12-01T15:00:00Z', created_at: '2026-12-01T14:00:00Z', counts: true, via: 'inbox',
    manual: false, method: 'PSE', refunded: null, link: null, contact: { id: 'ct_1', name: 'Laura Ríos', email: null, phone: null },
};

export const detail: PurchaseDetail = {
    ...bought, note: null, sold_by: 'Ana Gómez', can_manage: true,
    movements: [
        { id: 'pkm_3', kind: 'adjust', amount: -1, at: '2026-12-05T15:00:00Z', by: 'Ana Gómez', reason: 'Vino sin cita', appointment_id: null, appointment_at: null },
        { id: 'pkm_2', kind: 'use', amount: -1, at: '2026-12-02T15:00:00Z', by: null, reason: null, appointment_id: 'ap_1', appointment_at: '2026-12-04T15:00:00Z' },
        { id: 'pkm_1', kind: 'purchase', amount: 10, at: '2026-12-01T15:00:00Z', by: null, reason: null, appointment_id: null, appointment_at: null },
    ],
    appointments: [
        { id: 'ap_2', status: 'confirmed', starts_at: '2026-12-28T15:00:00Z', service: 'Clase de yoga', spent: true, returnable: false },
        { id: 'ap_1', status: 'no_show', starts_at: '2026-12-04T15:00:00Z', service: 'Clase de yoga', spent: true, returnable: true },
    ],
    refund: { suggested: '270000.00', max: '450000.00', currency: 'COP', scheduled: 1 },
};
