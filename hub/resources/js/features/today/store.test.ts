import { describe, expect, it } from 'vitest';
import { SECTIONS, itemVisible, locate, type NavContext } from '@/components/layout/nav';
import { STORE_LISTS, firstWithPeople, storeList } from './store';

/* «Hoy» de la tienda (0.27.0, K4). */

describe('storeList', () => {
    it('elige la lista de ?lista= y, si no existe, la primera', () => {
        expect(STORE_LISTS).toEqual(['next_purchase', 'vip_risk']);
        expect(storeList('vip_risk')).toBe('vip_risk');
        expect(storeList(null)).toBe('next_purchase');
        expect(storeList('sg_otro')).toBe('next_purchase');
    });
});

describe('firstWithPeople', () => {
    it('abre la primera lista que tenga a alguien y espera a saberlo (0.81.0)', () => {
        expect(firstWithPeople({ next_purchase: 3, vip_risk: undefined })).toBe('next_purchase');
        expect(firstWithPeople({ next_purchase: 0, vip_risk: 17 })).toBe('vip_risk');
        expect(firstWithPeople({ next_purchase: 0, vip_risk: 0 })).toBe('next_purchase');
        expect(firstWithPeople({ next_purchase: undefined, vip_risk: 17 })).toBeNull();
        expect(firstWithPeople({ next_purchase: 0, vip_risk: undefined })).toBeNull();
    });
});

describe('menú', () => {
    const items = SECTIONS.flatMap((s) => s.items);
    const today = items.find((i) => i.key === 'today');
    const store = items.find((i) => i.key === 'todayStore');
    const ctx = (businessType: NavContext['businessType']): NavContext => ({ abilities: ['viewAllContacts', 'useLeads', 'useInbox'], businessType });

    it('una tienda ve «Hoy en tu tienda» y un negocio de servicios, su «Hoy»', () => {
        expect(store).toBeDefined();
        expect(today).toBeDefined();
        if (!store || !today) return;
        expect(itemVisible(store, ctx('store'))).toBe(true);
        expect(itemVisible(today, ctx('store'))).toBe(false);
        expect(itemVisible(store, ctx('services'))).toBe(false);
        expect(itemVisible(today, ctx('services'))).toBe(true);
        expect([itemVisible(store, ctx('both')), itemVisible(today, ctx('both'))]).toEqual([true, true]);
        // Quien no ve toda la base no lo ve.
        expect(itemVisible(store, { abilities: ['useInbox'], businessType: 'store' })).toBe(false);
    });

    it('la URL de la tienda es su propia entrada, no la de «Hoy»', () => {
        expect(locate(SECTIONS, '/w/ws_1/hoy/tienda', '/w/ws_1')?.item?.key).toBe('todayStore');
        expect(locate(SECTIONS, '/w/ws_1/hoy', '/w/ws_1')?.item?.key).toBe('today');
    });
});
