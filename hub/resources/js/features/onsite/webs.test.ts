import { describe, expect, it } from 'vitest';
import { couponsWork, embedWays, kindWorks, leftOut } from './webs';
import type { OnsiteOptions } from './types';

type Web = OnsiteOptions['sites'][number];
const web = (id: string, more: Partial<Web> = {}): Web => ({ id, name: `${id}.com`, url: `https://${id}.com`, status: 'connected', ...more });
const store = web('tienda', { can: ['widgets', 'visits', 'orders', 'coupons', 'loyalty', 'commands'], coupons: true });
const wix = web('pagina', { can: ['widgets', 'visits', 'product_feed'], coupons: true });
const shopify = web('mitienda', { can: ['widgets', 'visits', 'product_feed'], coupons: false });
const needs = { store_bar: 'orders', sticky_buy: 'orders', cart_suggest: 'orders', popularity: 'orders', referral_welcome: 'loyalty' } as const;

describe('qué puede salir en cada web (0.95.0)', () => {
    it('no ofrece lo que no sale en ninguna; sin saberlo, todo como siempre', () => {
        const only = { sites: [shopify], needs, coupons: false };
        expect(kindWorks(only, 'popup')).toBe(true);
        expect(kindWorks(only, 'sticky_buy')).toBe(false);
        expect(couponsWork(only)).toBe(false);
        expect(kindWorks({ sites: [store, wix], needs, coupons: true }, 'sticky_buy')).toBe(true);
        for (const unknown of [{ sites: [], needs, coupons: true }, { sites: [web('x')], needs }, { sites: [web('x', { can: [] })] }]) {
            expect(kindWorks(unknown, 'sticky_buy')).toBe(true);
            expect(couponsWork(unknown)).toBe(true);
        }
    });

    it('dice en qué web no va a salir y por qué', () => {
        const both = { sites: [store, wix], needs, coupons: true };
        expect(leftOut(both, 'sticky_buy', null, false)).toEqual({ webs: ['pagina.com'], reason: 'store', everywhere: false });
        expect(leftOut(both, 'sticky_buy', 'tienda', false)).toBeNull();
        expect(leftOut(both, 'referral_welcome', 'pagina', true)).toEqual({ webs: ['pagina.com'], reason: 'loyalty', everywhere: true });
        // La página de Wix promete el cupón de la tienda del mismo negocio; Shopify no tiene quién lo cree.
        expect(leftOut(both, 'popup', null, true)).toBeNull();
        expect(leftOut({ sites: [shopify], needs, coupons: false }, 'popup', null, true)).toEqual({ webs: ['mitienda.com'], reason: 'coupon', everywhere: true });
        expect(leftOut({ sites: [shopify], needs, coupons: false }, 'popup', null, false)).toBeNull();
    });

    it('en un WordPress manda la versión del plugin, y una web sin conectar no cuenta', () => {
        const old = web('vieja', { can: ['widgets', 'commands'], coupons: false });
        expect(leftOut({ sites: [old], needs, coupons: false }, 'popup', null, true)).toBeNull();
        expect(leftOut({ sites: [{ ...shopify, status: 'pending' }], needs, coupons: false }, 'popup', null, true)).toBeNull();
        expect(leftOut(undefined, 'popup', null, true)).toBeNull();
    });

    it('elige cómo se pone dentro de una página', () => {
        expect(embedWays([store, wix], null)).toEqual({ wordpress: true, html: true });
        expect(embedWays([store, wix], 'pagina')).toEqual({ wordpress: false, html: true });
        expect(embedWays([], null)).toEqual({ wordpress: true, html: false });
        expect(embedWays([web('x')], null)).toEqual({ wordpress: true, html: false });
    });
});
