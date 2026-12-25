import { describe, expect, it } from 'vitest';
import type { SiteCan, Workspace } from '@/api/types';
import { visibleSkills } from '@/features/agent/logic';
import { exampleKind, resultsAudience, visibleDashboards } from '@/features/analytics/results';
import { businessOf, businessText } from '@/features/contacts/business';
import { availableColumns } from '@/features/contacts/list/columns';
import { businessKind } from '@/features/flows/business';
import { libraryFits } from '@/features/flows/libraryFits';
import { sellsOnline } from '@/features/inbox/lib';
import { quickStarts } from '@/features/segments/SegmentBuilderPage';
import { blocksFor } from '@/features/templates/editor/blocks';
import { sellsByChat, websCan } from './webs';

/*
 * Un negocio con la web que sea (0.95.0): lo que se ofrece en cada pantalla sale de lo que pueden sus webs. Una tienda de Shopify con la línea de código vende,
 * pero sus pedidos no llegan: se le habla de sus productos y sus listas son las de sus conversaciones. A quien ya estaba en WordPress no le cambia nada.
 */
const LINE: SiteCan[] = ['widgets', 'visits', 'product_feed'];
const SHOP: SiteCan[] = ['widgets', 'visits', 'orders', 'coupons', 'loyalty', 'product_page', 'push', 'restock', 'live_stock', 'own_forms', 'commands'];

type Shape = Pick<Workspace, 'abilities' | 'modules' | 'capabilities' | 'connections' | 'upgrade_plans' | 'business_type' | 'vertical'>;
const business = (type: Workspace['business_type'], capabilities: Workspace['capabilities']): Shape => ({ abilities: [], vertical: null, business_type: type, capabilities });

const shopify = business('store', { store: true, services: false, can: LINE, orders: false });
const both = business('both', { store: true, services: true, can: LINE, orders: false });
const wix = business('services', { store: false, services: true, can: LINE, orders: false });
const woo = business('store', { store: true, services: false, can: SHOP, orders: true });
const before = business('store', { store: true, services: false });

describe('lo que pueden las webs de un negocio', () => {
    it('sin el dato, todo como siempre', () => {
        for (const unknown of [null, undefined, {}, { capabilities: null }, { capabilities: { store: true, services: null, can: null } }, before]) {
            expect(websCan(unknown, 'orders')).toBe(true);
            expect(websCan(unknown, 'coupons')).toBe(true);
        }
        expect(websCan(shopify, 'widgets')).toBe(true);
        expect(websCan(shopify, 'coupons')).toBe(false);
        expect(websCan(woo, 'coupons')).toBe(true);
    });

    it('quien ya tiene pedidos los sigue viendo, aunque su web de ahora no los mande', () => {
        expect(websCan({ capabilities: { store: true, services: null, can: LINE, orders: true } }, 'orders')).toBe(true);
    });

    it('vende en el chat quien vende productos y no manda sus pedidos', () => {
        expect([shopify, both, wix, woo, before].map(sellsByChat)).toEqual([true, true, false, false, false]);
        expect(sellsByChat(business(null, { store: true, services: null, can: LINE, orders: false }))).toBe(true);
        expect(sellsByChat(business(null, { store: null, services: null, can: LINE, orders: false }))).toBe(false);
    });
});

describe('una tienda que vende en el chat, pantalla por pantalla', () => {
    it('sus listas son las de sus conversaciones, sin citas; si además atiende con citas, las conserva', () => {
        expect(businessOf(shopify)).toMatchObject({ store: false, services: true, servicesOnly: true, byChat: true, products: true });
        expect(businessText(businessOf(shopify))).toBe('ByChat');
        expect(availableColumns(businessOf(shopify))).not.toContain('nextAppointment');
        expect(businessOf(both)).toMatchObject({ store: false, services: true, byChat: false, products: true });
        expect(businessText(businessOf(both))).toBe('Services');
        expect(availableColumns(businessOf(both))).toContain('nextAppointment');
        expect(businessOf(wix)).toMatchObject({ store: false, services: true, byChat: false, products: false });
        for (const shop of [woo, before]) {
            expect(businessOf(shop)).toMatchObject({ store: true, services: false, servicesOnly: false, byChat: false, products: true });
            expect(businessText(businessOf(shop))).toBe('Store');
        }
    });

    it('en Resultados ve sus contactos, no los tableros de pedidos', () => {
        for (const shop of [shopify, both]) {
            expect(resultsAudience(shop)).toEqual({ store: false, services: true });
        }
        expect(visibleDashboards(resultsAudience(shopify))).toEqual(['services', 'messaging']);
        expect(resultsAudience(woo)).toEqual(resultsAudience(before));
        expect(resultsAudience(woo).store).toBe(true);
        expect([shopify, both, wix, woo, before].map(exampleKind)).toEqual(['byChat', 'services', 'services', 'store', 'store']);
    });

    it('un grupo empieza por quién preguntó y qué miró', () => {
        expect(quickStarts(false, true, true).map((q) => q.key)).toEqual(['leadHot', 'leadOpen', 'viewed', 'city', 'whatsapp']);
        expect(quickStarts(false, true).map((q) => q.key)).toEqual(['leadHot', 'leadOpen', 'upcoming', 'city', 'whatsapp']);
    });

    it('de la biblioteca le sirven las que no esperan un pedido, y las de citas solo si agenda', () => {
        const flow = (over: Partial<Parameters<typeof libraryFits>[1]>): Parameters<typeof libraryFits>[1] => ({ audience: 'store', goal: 'recover', needs_orders: false, trigger: { type: 'event', event: 'product.viewed' }, verticals: null, ...over }) as never;
        const cart = flow({ needs_orders: true, trigger: { type: 'event', event: 'cart.abandoned' } as never });
        const reminder = flow({ audience: 'services', goal: 'appointments', trigger: { type: 'event', event: 'appointment.booked' } as never });
        expect([flow({}), cart, reminder].map((f) => libraryFits(shopify, f))).toEqual([true, false, false]);
        expect([flow({}), cart, reminder].map((f) => libraryFits(both, f))).toEqual([true, false, true]);
        expect([flow({}), cart, reminder].map((f) => libraryFits(woo, f))).toEqual([true, true, false]);
        expect([shopify, both, wix, woo].map(businessKind)).toEqual(['services', 'services', 'services', 'store']);
    });

    it('un correo suyo lleva productos, sin los bloques que salen de un pedido', () => {
        const ids = (shop: Shape) => blocksFor(businessOf(shop)).map((b) => b.id);
        const store = ids(woo);
        const chat = ids(shopify);
        expect(store).toContain('igr-cart');
        expect(chat).not.toContain('igr-cart');
        expect(chat).toContain('igr-product');
        expect(ids(wix)).not.toContain('igr-product');
        expect(ids(before)).toEqual(store);
    });

    it('en la bandeja sigue mandando productos; el agente no ofrece armar un carrito ni consultar un pedido que no ve', () => {
        expect(sellsOnline(shopify)).toBe(true);
        const skills = (shop: Shape) => visibleSkills({ store: sellsOnline(shop), services: false, bookings: false, can: (what) => websCan(shop, what) });
        expect(skills(shopify)).toEqual(['products', 'quotes', 'knowledge', 'files', 'reviews']);
        expect(skills(woo)).toEqual(['products', 'cart', 'orders', 'loyalty', 'quotes', 'knowledge', 'files', 'reviews']);
        expect(skills(before)).toEqual(skills(woo));
    });
});
