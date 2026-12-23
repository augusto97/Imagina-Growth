import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/integrations.json';
import type { EcosystemPreset } from './api';
import { connectedProducts, DEFAULT_INTEGRATION_TAB, eventGroups, integrationTab, INTEGRATION_TABS, productMark, reportsMapping, reportsUrl, safeConnectUrl, visibleProducts } from './ecosystem';

/*
 * Ecosistema primero (0.34.0, revisión de módulos A14): la pestaña de los productos de Imagina es la primera y la de
 * entrada, «Conectar» solo abre una página https del producto y la franja de Conexiones cuenta los conectados.
 */

const preset = (over: Partial<EcosystemPreset> = {}): EcosystemPreset =>
    ({ key: 'crm', name: 'Imagina CRM', scopes: ['contacts:read'], events: [], connected: false, ...over });

describe('ecosistema primero', () => {
    it('el ecosistema es la primera pestaña y la de entrada', () => {
        expect(INTEGRATION_TABS[0]).toBe('ecosystem');
        expect(DEFAULT_INTEGRATION_TAB).toBe('ecosystem');
        expect(integrationTab(null, null)).toBe('ecosystem');
        expect(integrationTab('raro', null)).toBe('ecosystem');
        expect(integrationTab('tokens', null)).toBe('tokens');
        expect(integrationTab('ecosystem', 'borrador')).toBe('mcp');
    });

    it('«Conectar» solo abre una página https del producto', () => {
        expect(safeConnectUrl('https://crm.imagina.cloud/integraciones/growth')).toBe('https://crm.imagina.cloud/integraciones/growth');
        expect(safeConnectUrl('http://crm.imagina.cloud/x')).toBeNull();
        expect(safeConnectUrl('javascript:alert(1)')).toBeNull();
        expect(safeConnectUrl('no es una url')).toBeNull();
        expect(safeConnectUrl(null)).toBeNull();
        expect(safeConnectUrl(undefined)).toBeNull();
    });

    it('solo muestra los productos con un camino que funciona hoy (0.80.0)', () => {
        const list = [preset(), preset({ key: 'search', connected: true }), preset({ key: 'turbo', connect_url: 'https://turbo.imagina.cloud/growth' }), preset({ key: 'base', way: 'sync' }), preset({ key: 'x', connect_url: 'http://no' })];
        expect(visibleProducts(list).map((p) => p.key)).toEqual(['search', 'turbo', 'base']);
        expect(visibleProducts(undefined)).toEqual([]);
    });

    it('arma para Reports la dirección y las cifras en el formato de su fuente «Endpoint» (0.80.0)', () => {
        expect(reportsUrl('https://growth.test/api/v1')).toBe('https://growth.test/api/v1/analytics/kpis?from={start}&to={end}&daily=1');
        const metrics = JSON.parse(reportsMapping((k) => (texts.integrations.reports.metric as Record<string, string>)[k] ?? '', (name) => `${name} por día`)) as Array<Record<string, string>>;
        expect(metrics.slice(0, 2)).toEqual([
            { key: 'revenue', label: 'Ventas', type: 'scalar', path: 'kpis.revenue' },
            { key: 'revenue_by_date', label: 'Ventas por día', type: 'series', path: 'daily', label_field: 'date', value_field: 'revenue' },
        ]);
        expect(new Set(metrics.map((m) => m.key)).size).toBe(metrics.length);
        expect(metrics.every((m) => Boolean(m.label) && !m.label?.startsWith(' '))).toBe(true);
    });

    it('dice de qué son los avisos con palabras, no con códigos (0.84.0)', () => {
        const events = { orders: ['order.created', 'order.paid'], contacts: ['contact.created', 'customer.registered'], leads: ['lead.won'] };
        expect(eventGroups(events, ['order.*', 'customer.registered'])).toEqual(['orders', 'contacts']);
        expect(eventGroups(events, [])).toEqual([]);
    });

    it('cuenta los productos conectados', () => {
        expect(connectedProducts([preset({ connected: true }), preset({ key: 'base' }), preset({ key: 'turbo', connected: true })])).toBe(2);
        expect(connectedProducts(undefined)).toBe(0);
    });

    it('tiene los textos de la tarjeta conectada y de desconectar', () => {
        const eco: Record<string, unknown> = texts.integrations.ecosystem;
        for (const key of ['title', 'intro', 'since', 'lastUsed', 'neverUsed', 'manual', 'disconnect', 'disconnectTitle', 'disconnectBody', 'disconnected']) {
            expect(eco[key], key).toBeTypeOf('string');
        }
    });
});

describe('catálogo de productos (0.61.0)', () => {
    it('da a cada producto sus iniciales y su tono, y a uno nuevo la primera letra sin «Imagina»', () => {
        expect(productMark({ key: 'crm', name: 'Imagina CRM' })).toEqual({ initials: 'CRM', tone: 'indigo' });
        expect(productMark({ key: 'nuevo', name: 'Imagina Ventas' })).toEqual({ initials: 'V', tone: 'slate' });
    });
});
