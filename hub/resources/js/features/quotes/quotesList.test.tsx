import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { preset, sampleEstimate } from './model';
import { QuotesPage } from './QuotesPage';
import type { Calculator, CalculatorList } from './types';

/* La lista del cotizador (0.61.0): el ejemplo en lugar del estado vacío genérico, sin tarjetas en cero y el enlace a la página. */

const workspace = {
    id: 'ws_1',
    name: 'Clínica Sonrisa',
    slug: 'sonrisa',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'manageMarketing'],
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const t = (key: string) => key;
const calculator = (over: Partial<Calculator> = {}): Calculator => ({
    id: 'qc_1',
    name: 'Cotiza tu tratamiento',
    kind: 'service',
    status: 'active',
    site_id: null,
    definition: preset('service', t).definition,
    capture: { fields: ['first_name', 'phone'], required: ['phone'], consent: [], cta: null, success: null, whatsapp_number: null } as unknown as Calculator['capture'],
    shortcode: '[igr_quote id="qc_1"]',
    page_url: 'https://growth.test/p/abc/cotizar/qc_1',
    updated_at: null,
    stats: { quotes_30d: 0, contacts_30d: 0, leads_30d: 0, avg_mid: null },
    ...over,
});

let list: CalculatorList;
const json = (data: unknown) => new Response(JSON.stringify(data), { status: 200, headers: { 'Content-Type': 'application/json' } });

beforeEach(() => {
    list = { can_manage: true, ai: false, currency: 'COP', sites: [], data: [] };
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            if (url.includes('/calculators')) return Promise.resolve(json(list));
            if (url.includes('/requests')) return Promise.resolve(json({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }));
            return Promise.resolve(json({ data: [] }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <MemoryRouter>
                        <QuotesPage />
                    </MemoryRouter>
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('lista del cotizador (0.61.0)', () => {
    it('el rango del ejemplo va en la moneda del negocio', () => {
        expect(sampleEstimate('COP')).toEqual({ min: '765000', max: '935000' });
        expect(sampleEstimate('MXN')).toEqual({ min: '3800', max: '4600' });
        expect(sampleEstimate('USD')).toEqual({ min: '190', max: '230' });
    });

    it('sin calculadoras muestra una de ejemplo y el botón para crear la primera', async () => {
        show();
        const example = await screen.findByRole('figure', { name: 'Una calculadora de ejemplo como la ve la persona en tu web' });
        expect(within(example).getByText(/\$765\.000\s–\s\$935\.000/)).toBeTruthy();
        expect(screen.getByText('Ejemplo')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Crear mi cotizador' }).getAttribute('href')).toBe('/w/ws_1/en-el-sitio/cotizador/nuevo');
    });

    it('sin cotizaciones en 30 días lo dice en una línea y deja abrir la página', async () => {
        list = { ...list, data: [calculator()] };
        show();
        expect(await screen.findByText(/Ninguna calculadora ha cotizado en los últimos 30 días/)).toBeTruthy();
        expect(screen.queryByText('Valor medio cotizado')).toBeNull();
        const open = screen.getByRole('link', { name: 'Abrir la página de «Cotiza tu tratamiento» en una pestaña nueva' });
        expect(open.getAttribute('href')).toBe('https://growth.test/p/abc/cotizar/qc_1');
    });
});
