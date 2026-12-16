import type { EcosystemPreset } from './api';

/*
 * Ecosistema primero (0.34.0, revisión de módulos A14): los productos de Imagina se conectan con su flujo de
 * autorización, sin copiar el token; «Conectar a mano» queda como segunda opción.
 */

/** Las pestañas de «API e integraciones», con el ecosistema primero (y por defecto). */
export const INTEGRATION_TABS = ['ecosystem', 'tokens', 'webhooks', 'mcp'] as const;
export type IntegrationTab = (typeof INTEGRATION_TABS)[number];
export const DEFAULT_INTEGRATION_TAB: IntegrationTab = 'ecosystem';

/** La pestaña de la URL (`?tab=`); con un borrador del MCP, esa. */
export function integrationTab(requested: string | null, mcpDraft: string | null): IntegrationTab {
    if (mcpDraft) return 'mcp';
    return (INTEGRATION_TABS as readonly string[]).includes(requested ?? '') ? (requested as IntegrationTab) : DEFAULT_INTEGRATION_TAB;
}

/**
 * Qué hace «Conectar» en la tarjeta de un producto: ir a la página del producto donde empieza la conexión (`open`), o
 * decir dónde está el botón en el producto (`fromProduct`), porque la conexión siempre empieza allá.
 */
export function presetConnect(preset: Pick<EcosystemPreset, 'connect_url'>): 'open' | 'fromProduct' {
    return safeConnectUrl(preset.connect_url) !== null ? 'open' : 'fromProduct';
}

/** Solo una URL https se abre. */
export function safeConnectUrl(url: string | null | undefined): string | null {
    if (!url) return null;
    try {
        return new URL(url).protocol === 'https:' ? url : null;
    } catch {
        return null;
    }
}

/** Cuántos productos de Imagina están conectados (para la franja de Conexiones). */
export const connectedProducts = (presets: EcosystemPreset[] | undefined): number => (presets ?? []).filter((p) => p.connected).length;

/** La marca de cada producto en el catálogo (0.61.0): sus iniciales y un tono propio; uno desconocido, la primera letra en gris. */
const PRODUCT_MARKS: Record<string, { initials: string; tone: 'indigo' | 'violet' | 'sky' | 'emerald' | 'amber' | 'rose' | 'teal' | 'orange' }> = {
    crm: { initials: 'CRM', tone: 'indigo' },
    base: { initials: 'B', tone: 'emerald' },
    proposals: { initials: 'P', tone: 'violet' },
    reports: { initials: 'R', tone: 'sky' },
    search: { initials: 'S', tone: 'amber' },
    turbo: { initials: 'T', tone: 'rose' },
};

export function productMark(preset: Pick<EcosystemPreset, 'key' | 'name'>): { initials: string; tone: (typeof PRODUCT_MARKS)[string]['tone'] | 'slate' } {
    const known = PRODUCT_MARKS[preset.key];
    if (known !== undefined) return known;
    const word = preset.name.replace(/^Imagina\s+/i, '').trim();
    return { initials: (word[0] ?? '·').toLocaleUpperCase('es'), tone: 'slate' };
}
