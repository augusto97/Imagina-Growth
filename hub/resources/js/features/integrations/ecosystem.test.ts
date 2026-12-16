import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/integrations.json';
import type { EcosystemPreset } from './api';
import { connectedProducts, DEFAULT_INTEGRATION_TAB, integrationTab, INTEGRATION_TABS, presetConnect, productMark, safeConnectUrl } from './ecosystem';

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
        expect(presetConnect({ connect_url: 'https://crm.imagina.cloud/integraciones/growth' })).toBe('open');
        expect(presetConnect({ connect_url: null })).toBe('fromProduct');
    });

    it('cuenta los productos conectados', () => {
        expect(connectedProducts([preset({ connected: true }), preset({ key: 'base' }), preset({ key: 'turbo', connected: true })])).toBe(2);
        expect(connectedProducts(undefined)).toBe(0);
    });

    it('tiene los textos de la tarjeta conectada y de desconectar', () => {
        const eco = texts.integrations.ecosystem as Record<string, string>;
        for (const key of ['introTitle', 'intro', 'fromProduct', 'since', 'lastUsed', 'neverUsed', 'manual', 'disconnect', 'disconnectTitle', 'disconnectBody', 'disconnected']) {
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
