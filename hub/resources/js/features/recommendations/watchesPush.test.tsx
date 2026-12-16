import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import type { Paged, WatchRow, WatchSettings, WatchSummary } from './api';
import { WatchesPage } from './WatchesPage';

/*
 * «Avísame» por el navegador (0.57.0): el canal «Navegador» y el texto del aviso por tipo, solo con `push_available`;
 * la suscripción sin contacto («Solo en el navegador») en la lista.
 */

const workspace = (abilities: string[]) =>
    ({
        id: 'ws_1',
        name: 'Tenis del Eje',
        slug: 'eje',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        abilities,
        requires_two_factor: false,
    }) as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const settings = (over: Partial<WatchSettings> = {}): WatchSettings => ({
    enabled: true,
    channels: ['whatsapp', 'email'],
    templates: {
        back_in_stock: { whatsapp: null, email: null, sms: null, push: { title: 'Volvió: {{ producto.nombre }}', body: 'Ya puedes comprarlo otra vez.' } },
        price_drop: { whatsapp: null, email: null, sms: null, push: { title: 'Bajó de precio: {{ producto.nombre }}', body: 'Ahora cuesta {{ producto.precio }}.' } },
    },
    library: { back_in_stock: {}, price_drop: {} },
    available_templates: [],
    push_available: true,
    ...over,
});

const summary = (s: WatchSettings): WatchSummary => ({
    days: 90,
    currency: 'COP',
    totals: {
        active: 1,
        active_back_in_stock: 1,
        active_price_drop: 0,
        notified: 0,
        notified_in_range: 0,
        cancelled: 0,
        orders_after: 0,
        revenue_after: '0',
        buyers_after: 0,
        conversion_rate: null,
    },
    weekly: [],
    top_products: [],
    sale_window_days: 7,
    settings: s,
});

const row: WatchRow = {
    id: 'pw_1',
    kind: 'back_in_stock',
    status: 'active',
    channel: 'push',
    product: { id: 'p_1', name: 'Tenis urbanos', image: null, in_stock: false },
    contact: null,
    threshold: null,
    notified_price: null,
    created_at: '2026-12-10 15:00:00',
    notified_at: null,
    next_attempt_at: null,
    last_reason: null,
};

let calls: { url: string; method: string; body: unknown }[] = [];
let current: WatchSettings = settings();
let none = false;

const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } });

beforeEach(() => {
    calls = [];
    current = settings();
    none = false;
    document.cookie = 'XSRF-TOKEN=prueba';
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const method = init?.method ?? 'GET';
            const body: unknown = typeof init?.body === 'string' ? JSON.parse(init.body) : null;
            calls.push({ url, method, body });
            if (url.includes('/watches/summary')) {
                const base = summary(current);
                return Promise.resolve(json(none ? { ...base, totals: { ...base.totals, active: 0, active_back_in_stock: 0 } } : base));
            }
            if (url.includes('/watches/settings')) return Promise.resolve(json({ settings: current }));
            const page: Paged<WatchRow> = { data: [row], page: 1, per_page: 25, total: 1 };
            return Promise.resolve(json(page));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(abilities = ['viewWorkspace', 'manageMarketing']) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: workspace(abilities), me }}>
                    <MemoryRouter>
                        <WatchesPage />
                    </MemoryRouter>
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

const patches = () => calls.filter((c) => c.method === 'PATCH');

describe('«Avísame» por el navegador', () => {
    it('ofrece el canal «Navegador» y lo guarda al final de la lista de canales', async () => {
        const user = userEvent.setup();
        show();
        const browser = await screen.findByRole('checkbox', { name: 'Navegador' });
        expect(browser).not.toBeChecked();
        await user.click(browser);
        await waitFor(() => expect(patches()).toHaveLength(1));
        expect(patches()[0]?.url).toContain('/api/w/ws_1/onsite-commerce/watches/settings');
        expect(patches()[0]?.body).toEqual({ channels: ['whatsapp', 'email', 'push'] });
        // La tabla de plantillas sigue siendo de WhatsApp, correo y SMS.
        expect(screen.queryByRole('columnheader', { name: 'Navegador' })).not.toBeInTheDocument();
    });

    it('el texto del aviso por tipo, con contador y vista previa, se guarda solo con lo que cambió', async () => {
        const user = userEvent.setup();
        show();
        const section = await screen.findByRole('region', { name: 'Aviso del navegador' });
        const title = within(section).getByLabelText('Título');
        expect(title).toHaveValue('Volvió: {{ producto.nombre }}');
        expect(title).toHaveAttribute('maxLength', '60');
        expect(within(section).getByLabelText('Texto')).toHaveAttribute('maxLength', '140');
        const preview = within(section).getByRole('group', { name: 'Vista previa del aviso en Android' });
        expect(within(preview).getByText('Volvió: Tenis urbanos')).toBeInTheDocument();
        expect(within(preview).getByRole('img', { name: 'Foto del producto' })).toBeInTheDocument();

        const save = within(section).getByRole('button', { name: 'Guardar cambios' });
        expect(save).toBeDisabled();
        await user.click(within(section).getByRole('radio', { name: 'Avísame si baja' }));
        const body = within(section).getByLabelText('Texto');
        expect(body).toHaveValue('Ahora cuesta {{ producto.precio }}.');
        await user.clear(body);
        expect(within(section).getByText('Escribe este texto.')).toBeInTheDocument();
        expect(save).toBeDisabled();
        await user.type(body, '  ¡Ahora más barato!  ');
        await user.click(save);
        await waitFor(() => expect(patches()).toHaveLength(1));
        expect(patches()[0]?.body).toEqual({ templates: { price_drop: { push: { title: 'Bajó de precio: {{ producto.nombre }}', body: '¡Ahora más barato!' } } } });
    });

    it('sin `push_available` no ofrece el navegador y lleva a encender los avisos', async () => {
        current = settings({ push_available: false });
        show();
        await screen.findByRole('checkbox', { name: 'WhatsApp' });
        expect(screen.queryByRole('checkbox', { name: 'Navegador' })).not.toBeInTheDocument();
        expect(screen.queryByRole('region', { name: 'Aviso del navegador' })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Abrir avisos del navegador' })).toHaveAttribute('href', '/w/ws_1/en-el-sitio/avisos-del-navegador');
    });

    it('también lee `push_available` junto a los ajustes del resumen', async () => {
        current = settings({ push_available: undefined });
        vi.mocked(fetch).mockImplementation((input: RequestInfo | URL) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            if (url.includes('/watches/summary')) return Promise.resolve(json({ ...summary(current), push_available: true }));
            return Promise.resolve(json({ data: [], page: 1, per_page: 25, total: 0 }));
        });
        show();
        expect(await screen.findByRole('checkbox', { name: 'Navegador' })).toBeInTheDocument();
    });

    it('una suscripción sin contacto dice que es solo en el navegador', async () => {
        show();
        expect(await screen.findByText('Solo en el navegador')).toBeInTheDocument();
        expect(screen.getByText('· Navegador')).toBeInTheDocument();
    });

    it('sin `manageMarketing` se ven los textos pero no se cambian', async () => {
        show(['viewWorkspace']);
        const section = await screen.findByRole('region', { name: 'Aviso del navegador' });
        expect(within(section).getByLabelText('Título')).toBeDisabled();
        expect(within(section).queryByRole('button', { name: 'Guardar cambios' })).not.toBeInTheDocument();
        expect(screen.getByRole('checkbox', { name: 'Navegador' })).toBeDisabled();
    });
});

describe('Sin avisos todavía (0.61.0)', () => {
    it('muestra el ejemplo de la tienda y del mensaje en lugar de cuatro indicadores en cero', async () => {
        none = true;
        show();
        expect(await screen.findByText('Ejemplo')).toBeTruthy();
        const product = screen.getByRole('figure', { name: 'Ficha de un producto agotado con el aviso abierto, de ejemplo' });
        expect(within(product).getByText('Avisarme')).toBeTruthy();
        expect(screen.getByText('Cuando vuelve, le llega:')).toBeTruthy();
        expect(screen.queryByText('Esperando aviso')).toBeNull();
    });

    it('con avisos muestra los indicadores', async () => {
        show();
        expect(await screen.findByText('Esperando aviso')).toBeTruthy();
        expect(screen.queryByText('Cuando vuelve, le llega:')).toBeNull();
    });
});
