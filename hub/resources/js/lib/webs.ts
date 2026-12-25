import type { SiteCan, Workspace, WorkspaceCapabilities } from '@/api/types';

/**
 * ¿Alguna web del negocio puede eso (0.95.0)? Lo dice `capabilities.can` de /api/me (`BusinessWebs` del hub, con `SiteCapabilities`). La que se conectó con
 * la línea de código (Shopify, Wix y las demás) muestra el chat, los formularios y las visitas, pero no manda pedidos, no crea cupones ni lleva puntos: lo que
 * depende de eso no se ofrece, o dice por qué. Sin el dato, sí: todo sigue como siempre.
 *
 * `orders` también es verdad para quien ya tiene pedidos, de antes de cambiar de web o por la API: sus pantallas siguen teniendo qué mostrar.
 */
export function websCan(business: { capabilities?: WorkspaceCapabilities | null } | null | undefined, what: SiteCan): boolean {
    const known = business?.capabilities;
    if (what === 'orders' && typeof known?.orders === 'boolean') {
        return known.orders;
    }
    return !Array.isArray(known?.can) || known.can.includes(what);
}

/**
 * Vende productos, pero en una web que no nos manda sus pedidos (`StrategyContext::sellsByChat` en el hub): cierra en el chat. Sus ventas son los cobros por enlace,
 * los leads ganados y lo que llega por la API, así que sus cifras y sus listas son las de sus conversaciones; de lo que vende se le habla como a una tienda.
 */
export function sellsByChat(workspace: Pick<Workspace, 'business_type' | 'capabilities'>): boolean {
    const type = workspace.business_type ?? null;
    const sells = type !== null ? type !== 'services' : workspace.capabilities?.store === true;
    return sells && !websCan(workspace, 'orders');
}
