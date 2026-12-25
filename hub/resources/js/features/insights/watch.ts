import { CATEGORIES, type InsightCategory, type InsightsSummary } from './api';

/*
 * Recomendaciones sin nada abierto (0.61.0): qué temas revisamos en este negocio y cuándo las cifras de arriba sobran.
 * Funciones puras.
 */

/**
 * Los temas que revisamos según el negocio: una tienda no ve «Contactos y citas» y un negocio de servicios no ve «Ventas». Donde no llegan pedidos (0.95.0,
 * `websCan(…, 'orders')`) tampoco van las ventas de la tienda ni quién vuelve a comprar: todo eso sale de los pedidos.
 */
export function watchedCategories(audience: { store: boolean; services: boolean }, orders = true): InsightCategory[] {
    return CATEGORIES.filter((c) => (c === 'sales' ? audience.store && orders : c === 'customers' ? orders : c === 'services' ? audience.services : true));
}

/**
 * Las tres cifras de arriba (dinero en juego, abiertas, atendidas) solo cuando dicen algo: con todo en cero, en la
 * pestaña de abiertas y sin nada en la lista, la pantalla explica qué revisamos en vez de mostrar una fila de ceros.
 */
export function showSummary(meta: InsightsSummary | undefined, status: string, listed: number): boolean {
    if (meta === undefined) {
        return false;
    }
    const empty = meta.open === 0 && meta.impact_open === 0 && meta.actioned_month === 0 && (meta.snoozed ?? 0) === 0;
    return !(empty && status === 'open' && listed === 0);
}
