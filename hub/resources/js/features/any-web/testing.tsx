import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render } from '@testing-library/react';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import type { SiteCan, SiteDetail, SitePlatform, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import type { WebAbilities, WebGuide, WebLine, WebLook } from './types';

/* Datos de ejemplo para las pruebas de conectar una web (0.95.0). */

export const workspace = (extra: Partial<Workspace> = {}): Workspace =>
    ({
        id: 'ws_1',
        name: 'Tienda Demo',
        locale: 'es-CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        country: 'CO',
        role: 'owner',
        business_type: 'store',
        abilities: ['manageSites', 'manageMarketing', 'manageInbox'],
        ...extra,
    }) as unknown as Workspace;

const SHOP: WebAbilities = {
    shop: true,
    works: ['widgets', 'visits', 'product_feed'] as SiteCan[],
    missing: ['orders', 'coupons', 'loyalty', 'product_page', 'push', 'restock', 'live_stock', 'own_forms'] as SiteCan[],
    reads_consent: true,
};
const PLAIN: WebAbilities = { shop: false, works: ['widgets', 'visits'] as SiteCan[], missing: ['push', 'own_forms'] as SiteCan[], reads_consent: true };

export const abilities: Record<SitePlatform, WebAbilities> = {
    woocommerce: SHOP,
    wordpress: PLAIN,
    shopify: SHOP,
    tiendanube: { ...SHOP, reads_consent: false },
    wix: PLAIN,
    webflow: PLAIN,
    squarespace: { ...PLAIN, reads_consent: false },
    other: PLAIN,
};

export const look = (extra: Partial<WebLook> = {}): WebLook => ({
    url: 'https://mitienda.com',
    address: 'mitienda.com',
    problem: null,
    where: null,
    suggestion: null,
    redirected_from: null,
    platform: 'shopify',
    reading: null,
    firewall: null,
    needs_domain: false,
    known: null,
    abilities,
    ...extra,
});

const guide = (name: string, extra: Partial<WebGuide> = {}): WebGuide => ({
    name,
    before: [],
    steps: [`En ${name}, abre **Ajustes**.`, 'Pega el código antes de `</head>` y guarda.'],
    after: [],
    gone: `Suele pasar al cambiar de tema en ${name}.`,
    help: `https://ayuda.ejemplo.com/${name.toLowerCase().replace(/\W+/g, '-')}`,
    reads_consent: true,
    tag_manager: false,
    ...extra,
});

export const webLine = (extra: Partial<Omit<WebLine, 'line'>> & { line?: Partial<WebLine['line']> } = {}): WebLine => ({
    ...SHOP,
    code: '<script async src="https://growth.test/web/pk_1.js"></script>',
    via: 'code',
    guides: {
        shopify: guide('Shopify'),
        wix: guide('Wix', { before: ['Tu plan de Wix tiene que ser de pago.'] }),
        wordpress: guide('WordPress'),
        tiendanube: guide('Tiendanube', { steps: ['Pega el ID en **Google GTM ID**.'], tag_manager: true }),
        other: guide('tu web'),
        tag_manager: guide('Google Tag Manager', { steps: ['Crea una etiqueta de **HTML personalizado**.'] }),
    },
    addresses: [],
    link: null,
    ...extra,
    line: { state: 'pending', visit_at: null, html_seen_at: null, checked_at: null, check: null, ...extra.line },
});

export const site = (extra: Partial<SiteDetail> = {}): SiteDetail => ({
    id: 'st_1',
    name: 'mitienda.com',
    host: 'mitienda.com',
    url: 'https://mitienda.com',
    platform: 'shopify',
    install: 'script',
    can: ['widgets', 'visits', 'product_feed'],
    status: 'pending',
    plugin_version: null,
    wp_version: null,
    wc_version: null,
    php_version: null,
    connected_at: null,
    last_seen_at: null,
    last_event_at: null,
    backfill: null,
    health_status: { state: 'no_data', causes: [{ key: 'line_missing', severity: 'warning', params: {} }], checked_at: '' },
    addresses: [],
    moved: null,
    public_key: 'pk_1',
    rest_url: null,
    timezone: null,
    currency: 'COP',
    capabilities: {},
    settings: {},
    health: {},
    secret_rotated_at: null,
    web: webLine(),
    ...extra,
});

/** Lo que dice la línea de una web que funciona. */
export const SEEN: Partial<WebLine['line']> = { state: 'ok', visit_at: '2026-12-23T10:00:00Z', html_seen_at: '2026-12-23T09:00:00Z' };

/** La misma web, ya funcionando. */
export const working = (extra: Partial<SiteDetail> = {}): SiteDetail =>
    site({
        status: 'connected',
        connected_at: '2026-12-20T10:00:00Z',
        script_seen_at: '2026-12-23T10:00:00Z',
        health_status: { state: 'ok', causes: [], checked_at: '' },
        web: webLine({ line: SEEN }),
        ...extra,
    });

export function open(path: string, element: ReactNode, ws: Workspace = workspace(), at = path) {
    const router = createMemoryRouter(
        [
            { path, element },
            { path: '*', element: <p>Otra pantalla</p> },
        ],
        { initialEntries: [at] },
    );
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { user: { id: 'us_1' }, workspaces: [ws] } as never }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return router;
}
