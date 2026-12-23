import type { EcosystemPreset } from './api';

/*
 * Ecosistema primero (0.34.0, revisión de módulos A14): los productos de Imagina se conectan con su flujo de
 * autorización, sin copiar el token; «Conectar a mano» queda como segunda opción.
 */

/** Las pestañas de «API e integraciones»: primero lo que conecta cualquiera (por defecto, los productos de Imagina) y al final lo de quien programa. */
export const INTEGRATION_TABS = ['ecosystem', 'mcp', 'webhooks', 'tokens'] as const;
export type IntegrationTab = (typeof INTEGRATION_TABS)[number];
export const DEFAULT_INTEGRATION_TAB: IntegrationTab = 'ecosystem';

/** La pestaña de la URL (`?tab=`); con un borrador del MCP, esa. */
export function integrationTab(requested: string | null, mcpDraft: string | null): IntegrationTab {
    if (mcpDraft) return 'mcp';
    return (INTEGRATION_TABS as readonly string[]).includes(requested ?? '') ? (requested as IntegrationTab) : DEFAULT_INTEGRATION_TAB;
}

/**
 * Los productos con un camino que funciona hoy (0.80.0): ya conectados, con su página para conectar o con uno propio
 * (`way`). Los demás no salen: antes la tarjeta mandaba a buscar un botón que ese producto todavía no tiene.
 */
export const visibleProducts = (presets: EcosystemPreset[] | undefined): EcosystemPreset[] =>
    (presets ?? []).filter((p) => p.connected || safeConnectUrl(p.connect_url) !== null || Boolean(p.way));

/** La dirección para la fuente «Endpoint» de Imagina Reports: Reports cambia `{start}` y `{end}` por las fechas del reporte. */
export const reportsUrl = (baseUrl: string): string => `${baseUrl}/analytics/kpis?from={start}&to={end}&daily=1`;

/** Las cifras que se copian en Reports: el total y, si la hay, la serie por día (con `_by_date`, Reports la dibuja sola). */
const REPORT_METRICS: ReadonlyArray<{ key: string; daily: boolean }> = [
    { key: 'revenue', daily: true },
    { key: 'orders', daily: true },
    { key: 'aov', daily: false },
    { key: 'sessions', daily: true },
    { key: 'chats', daily: true },
    { key: 'chat_sales', daily: true },
    { key: 'leads_new', daily: true },
    { key: 'leads_won', daily: false },
    { key: 'appointments_booked', daily: true },
];

export function reportsMapping(label: (key: string) => string, perDay: (name: string) => string): string {
    return JSON.stringify(
        REPORT_METRICS.flatMap(({ key, daily }) => [
            { key, label: label(key), type: 'scalar', path: `kpis.${key}` },
            ...(daily ? [{ key: `${key}_by_date`, label: perDay(label(key)), type: 'series', path: 'daily', label_field: 'date', value_field: key }] : []),
        ]),
    );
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

/** De qué grupos son los avisos que recibe un producto (`order.*` → Pedidos), para decirlo con palabras y no con códigos. */
export const eventGroups = (events: Record<string, string[]>, patterns: string[]): string[] =>
    Object.entries(events)
        .filter(([, codes]) => patterns.some((p) => (p.endsWith('.*') ? codes.some((c) => c.startsWith(p.slice(0, -1))) : codes.includes(p))))
        .map(([group]) => group);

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
