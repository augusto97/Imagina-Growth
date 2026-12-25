import type { Workspace } from '@/api/types';
import { itemVisible, navContext } from '@/components/layout/nav';
import { sellsByChat } from '@/lib/webs';
import { DASHBOARDS, type DashboardSlug } from './api';

/*
 * Qué tableros aplican a cada negocio y cómo se agrupan en la navegación de Resultados (rediseño v2 §11.2): un negocio
 * sin tienda no ve ventas, pedidos, carritos ni catálogo; una tienda no ve el de leads. Se decide igual que el menú
 * (`itemVisible` con `audience`): el tipo de negocio del asistente, la vertical o lo que dicen los sitios. Una tienda que no
 * manda sus pedidos (0.95.0, `sellsByChat`) ve los de sus conversaciones: los de pedidos, carritos y catálogo saldrían vacíos.
 */

export interface ResultsAudience {
    store: boolean;
    services: boolean;
}

export function resultsAudience(workspace: Pick<Workspace, 'abilities' | 'modules' | 'capabilities' | 'connections' | 'upgrade_plans' | 'business_type' | 'vertical'>): ResultsAudience {
    const ctx = { ...navContext(workspace), abilities: [] };
    const byChat = sellsByChat(workspace);
    return { store: !byChat && itemVisible({ audience: 'store' }, ctx), services: byChat || itemVisible({ audience: 'services' }, ctx) };
}

/** De qué hablan los ejemplos de Resultados: de pedidos, de citas o, en una tienda que vende en el chat (0.95.0), de contactos y ventas. */
export function exampleKind(workspace: Parameters<typeof resultsAudience>[0]): 'store' | 'services' | 'byChat' {
    const audience = resultsAudience(workspace);
    return audience.store ? 'store' : workspace.business_type !== 'both' && sellsByChat(workspace) ? 'byChat' : 'services';
}

/** Grupos de tableros en el orden de la navegación (el nombre en analytics.groups.<key>). */
export const DASHBOARD_GROUPS: { key: 'sales' | 'customers' | 'traffic' | 'leads' | 'messages'; dashboards: DashboardSlug[] }[] = [
    { key: 'sales', dashboards: ['overview', 'funnel', 'products', 'coupons', 'profitability'] },
    { key: 'customers', dashboards: ['customers', 'geography', 'hdyhau'] },
    { key: 'traffic', dashboards: ['channels', 'searches'] },
    { key: 'leads', dashboards: ['services'] },
    { key: 'messages', dashboards: ['messaging'] },
];

/** Tableros que hablan de pedidos, carritos o catálogo (o, como la encuesta, viven en la página de gracias de la tienda). */
export const STORE_DASHBOARDS: readonly DashboardSlug[] = ['overview', 'funnel', 'channels', 'customers', 'products', 'searches', 'geography', 'coupons', 'profitability', 'hdyhau'];
/** Tableros de un negocio de servicios (leads). */
export const SERVICES_DASHBOARDS: readonly DashboardSlug[] = ['services'];

/** Los tableros que aplican, en el orden de los grupos. */
export function visibleDashboards(audience: ResultsAudience): DashboardSlug[] {
    const order = DASHBOARD_GROUPS.flatMap((g) => g.dashboards);
    return order.filter((d) => DASHBOARDS.includes(d)).filter((d) => (STORE_DASHBOARDS.includes(d) ? audience.store : SERVICES_DASHBOARDS.includes(d) ? audience.services : true));
}

/** Los grupos con sus tableros visibles (sin los grupos vacíos). */
export function visibleGroups(audience: ResultsAudience): { key: string; dashboards: DashboardSlug[] }[] {
    const visible = visibleDashboards(audience);
    return DASHBOARD_GROUPS.map((g) => ({ key: g.key, dashboards: g.dashboards.filter((d) => visible.includes(d)) })).filter((g) => g.dashboards.length > 0);
}

/** Tableros que dependen por completo de las visitas del navegador: sin el seguimiento de la web no tienen qué mostrar. */
export const TRAFFIC_ONLY: readonly DashboardSlug[] = ['funnel', 'searches'];
/** Las cifras del resumen de ventas que salen de las visitas del navegador (0.33.0, R13). */
export const TRAFFIC_KPIS: readonly string[] = ['conversion_rate', 'sessions', 'revenue_per_visitor'];

/**
 * Por qué una cifra de visitas no tiene dato (R13): sin visitas en el periodo y con un sitio sin el seguimiento de la
 * web, `tracking` («—» y «Falta el seguimiento de la web» en las tres cifras, nunca «0» ni «0 %»); sin visitas con el
 * seguimiento al día, `no_visits` (la conversión y la venta por visita dicen «—»; las visitas, 0). Con visitas, null.
 */
export function trafficGap(sessions: number | null | undefined, noTracking: boolean): 'tracking' | 'no_visits' | null {
    if ((sessions ?? 0) > 0) {
        return null;
    }
    return noTracking ? 'tracking' : 'no_visits';
}

/** Si una cifra de visitas va con «—» según el motivo de `trafficGap`. */
export function trafficTileBlank(key: string, gap: 'tracking' | 'no_visits' | null): boolean {
    if (gap === null || !TRAFFIC_KPIS.includes(key)) {
        return false;
    }
    return gap === 'tracking' || key !== 'sessions';
}

/** Tableros que usan las visitas en parte (las ventas sí salen): llevan el aviso de salud de la web. */
export const TRAFFIC_PARTIAL: readonly DashboardSlug[] = ['overview', 'channels', 'products', 'geography', 'services'];
