import { useTranslation } from 'react-i18next';
import { itemVisible, navContext } from '@/components/layout/nav';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useVerticals } from '@/features/verticals/api';
import { sellsByChat } from '@/lib/webs';

/*
 * Tienda, servicios o ambos (rediseño v2 §11): la misma regla del menú (`itemVisible` con `audience`), así la sección
 * Clientes muestra pedidos solo donde hay tienda y leads, citas y cotizaciones solo donde hay servicios. Sin ningún dato
 * (null) se muestra todo. Una tienda que no manda sus pedidos (0.95.0, `sellsByChat`) lleva a sus clientes como leads: nunca verá uno
 * de sus pedidos aquí.
 */

export interface Business {
    /** Tiene tienda: pedidos, carritos, RFM. */
    store: boolean;
    /** Vende servicios: leads, citas, cotizaciones. */
    services: boolean;
    /** Solo servicios: la lista y el perfil hablan de leads y citas, nunca de pedidos. */
    servicesOnly: boolean;
    /** Una tienda que vende en el chat porque su web no manda los pedidos, y nada de servicios (0.95.0): como `servicesOnly`, pero sin hablar de citas. */
    byChat?: boolean;
    /** Vende productos, lleguen o no sus pedidos (0.95.0): lo que muestra productos, como los bloques de un correo. */
    products?: boolean;
    /**
     * El embudo (0.41.0): una tienda también sigue a sus posibles compradores. Depende del plan (módulo `services`),
     * no del tipo de negocio; sin el dato de los módulos, sí.
     */
    leads: boolean;
    vertical: string | null;
}

export function businessOf(workspace: Parameters<typeof navContext>[0]): Business {
    const ctx = navContext(workspace);
    const products = itemVisible({ audience: 'store' }, ctx);
    const own = itemVisible({ audience: 'services' }, ctx);
    const noOrders = sellsByChat(workspace);
    const store = products && !noOrders;
    const services = own || noOrders;
    const leads = !Array.isArray(ctx.modules) || ctx.modules.includes('services');
    return { store, services, servicesOnly: services && !store, byChat: noOrders && !own, products, leads, vertical: workspace.vertical ?? null };
}

/** El final de la llave de un texto según el negocio: el de una tienda, el de servicios o el de una tienda que vende en el chat (0.95.0). */
export function businessText(business: Pick<Business, 'servicesOnly' | 'byChat'>): 'Store' | 'Services' | 'ByChat' {
    return business.byChat ? 'ByChat' : business.servicesOnly ? 'Services' : 'Store';
}

export function useBusiness(): Business {
    return businessOf(useWorkspace().workspace);
}

/**
 * Cómo se llama a la persona en la vertical (cliente, paciente, estudiante, prospecto), de `GET verticals`
 * (VerticalCatalog → terms, en caché 5 min). Mientras llega, o sin vertical, «cliente».
 */
export function usePersonTerms(): { one: string; many: string } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const verticals = useVerticals(workspace.id, (workspace.vertical ?? null) !== null);
    const profile = verticals.data?.data.find((v) => v.key === workspace.vertical);
    return {
        one: profile?.terms.client ?? t('contacts.terms.client'),
        many: profile?.terms.clients ?? t('contacts.terms.clients'),
    };
}
