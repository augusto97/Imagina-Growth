import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render } from '@testing-library/react';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import type { Site, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import type { FeedDraft, FeedInUse, FeedLook, ProductFeedState, SampleProduct } from './types';

/* Datos de ejemplo para las pruebas de «Tus productos» (0.95.0). */

export const workspace = (extra: Partial<Workspace> = {}): Workspace =>
    ({ id: 'ws_1', name: 'Tienda Demo', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', role: 'owner', abilities: ['manageSites'], ...extra }) as unknown as Workspace;

export const web = (extra: Partial<Site> = {}) => ({ id: 'st_1', host: 'mitienda.com', can: ['widgets', 'visits', 'product_feed'] as Site['can'], ...extra });

export const state = (extra: Partial<ProductFeedState> = {}): ProductFeedState => ({ platform: 'other', suggested_url: null, shop: true, currency: 'COP', feed: null, draft: null, removed: null, ...extra });

export const sample = (name: string, extra: Partial<SampleProduct> = {}): SampleProduct => ({
    name,
    image: 'https://cdn.ejemplo.com/foto.jpg',
    url: `https://mitienda.com/products/${name.toLowerCase().replaceAll(' ', '-')}`,
    price: '189900.00',
    regular_price: null,
    currency: 'COP',
    stock: 'instock',
    options: 0,
    ...extra,
});

export const look = (extra: Partial<FeedLook> = {}): FeedLook => ({ products: 842, sample: [sample('Tenis urbanos'), sample('Gorra')], notes: [], question: null, other_host: null, ...extra });

export const draft = (extra: Partial<FeedDraft> = {}): FeedDraft => ({ id: 'pfd_2', source: 'url', link: 'mitienda.com/…/feed.xml', filename: null, task: null, problem: null, look: null, ...extra });

export const inUse = (extra: Partial<FeedInUse> = {}): FeedInUse => ({
    id: 'pfd_1',
    source: 'url',
    link: 'mitienda.com/…/feed.xml',
    filename: null,
    task: null,
    problem: null,
    products: 842,
    data_at: new Date(Date.now() - 3 * 3_600_000).toISOString(),
    next_at: null,
    stale: false,
    question: null,
    history: [],
    ...extra,
});

export function open(element: ReactNode, ws: Workspace = workspace(), at = '/w/ws_1/sitios/st_1') {
    const router = createMemoryRouter([{ path: '*', element }], { initialEntries: [at] });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws] } as never }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return router;
}
