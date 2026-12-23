import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { MessagesSquare } from 'lucide-react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api } from '@/lib/api';
import { KindGlyph } from './labels';
import { TemplateThumb } from './TemplateThumb';
import { MissingOrError } from './Missing';
import { OnsitePage } from './OnsitePage';
import type { OnsiteOptions, WidgetKind, WidgetSummary } from './types';
import { KIND_SHAPE, pageTypesFor } from './where';
import { WhereItAppears } from './WhereItAppears';
import { WidgetEditorPage } from './WidgetEditorPage';

/*
 * Popups y formularios, 0.61.0: la miniatura de cada tipo, una sola explicación cuando nadie los ha visto, «Más ideas»
 * con los tipos que faltan y, en un negocio de servicios, sin las páginas ni los textos de la tienda.
 */

const services = {
    id: 'ws_1',
    name: 'Clínica Sonrisa',
    currency: 'COP',
    locale: 'es-CO',
    abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'],
    business_type: 'services',
} as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [services] } as unknown as Me;

function wrap(node: ReactNode, workspace: Workspace = services) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <TooltipProvider>
                    <MemoryRouter>{node}</MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const widget = (over: Partial<WidgetSummary> = {}): WidgetSummary => ({
    id: 'wg_1',
    name: 'Agenda tu valoración',
    kind: 'embedded_form',
    status: 'active',
    live: true,
    priority: 100,
    site_id: null,
    variants_count: 1,
    gives_coupon: false,
    starts_at: null,
    ends_at: null,
    updated_at: null,
    created_at: null,
    stats: { views: 0, submissions: 0, submit_rate: null, new_contacts: 0, revenue: '0.00' } as unknown as WidgetSummary['stats'],
    ...over,
});

const options = {
    kinds: ['popup', 'embedded_form'],
    templates: [
        { key: 'contact_form', kind: 'embedded_form', objective: 'contact', audience: 'services', gives_coupon: false },
        { key: 'exit_coupon', kind: 'popup', objective: 'exit', audience: 'both', gives_coupon: true },
        { key: 'lead_popup', kind: 'popup', objective: 'capture', audience: 'both', gives_coupon: false },
        { key: 'wa_button', kind: 'wa_widget', objective: 'contact', audience: 'both', gives_coupon: false },
    ],
    page_types: ['home', 'product', 'category', 'cart', 'blog', 'other'],
    sites: [],
} as unknown as OnsiteOptions;

describe('popups y formularios (0.61.0)', () => {
    it('cada tipo tiene su lugar en la página para la miniatura', () => {
        const kinds: WidgetKind[] = [
            'popup',
            'embedded_form',
            'bar',
            'spin_wheel',
            'teaser',
            'two_step',
            'quiz',
            'wa_widget',
            'web_chat',
            'referral_welcome',
            'store_bar',
            'sticky_buy',
            'cart_suggest',
            'popularity',
        ];
        for (const k of kinds) expect(KIND_SHAPE[k], k).toBeTruthy();
        expect(KIND_SHAPE.embedded_form).toBe('inline');
        expect(KIND_SHAPE.wa_widget).toBe('bubble');
        const { container } = render(<KindGlyph kind="popup" />);
        expect(container.firstElementChild?.getAttribute('aria-hidden')).toBe('true');
    });

    it('sin tienda no ofrece las páginas de la tienda (salvo las que ya tenía elegidas)', () => {
        const types = ['home', 'product', 'category', 'cart', 'thankyou', 'account', 'blog', 'other'];
        expect(pageTypesFor(types, 'popup', true)).toEqual(types);
        expect(pageTypesFor(types, 'popup', false)).toEqual(['home', 'blog', 'other']);
        expect(pageTypesFor(types, 'popup', false, ['cart'])).toEqual(['home', 'cart', 'blog', 'other']);
        expect(pageTypesFor(types, 'cart_suggest', true)).not.toContain('cart');
    });

    const listed = (rows: WidgetSummary[], over: Partial<OnsiteOptions> = {}) =>
        vi.spyOn(api, 'get').mockImplementation((url: string) => {
            if (url.endsWith('/onsite/widgets')) return Promise.resolve({ data: rows });
            if (url.endsWith('/onsite/options')) return Promise.resolve({ ...options, ...over });
            return Promise.reject(new Error(url));
        });

    it('sin vistas lo dice en una frase, con el enlace a su sitio y sin una sola cifra en cero, y propone los tipos que faltan', async () => {
        listed([widget(), widget({ id: 'wg_2', name: 'Pide información' })], { sites: [{ id: 'st_1', name: 'Mi web' }] as unknown as OnsiteOptions['sites'] });
        render(wrap(<OnsitePage />));
        expect(await screen.findByText(/Están activos, pero todavía nadie los ha visto\./)).toBeInTheDocument();
        expect(await screen.findByRole('link', { name: 'Revisa que tu web esté conectada' })).toHaveAttribute('href', '/w/ws_1/sitios/st_1');
        // Ni la franja de arriba ni las filas repiten ceros: nombre y estado.
        const table = screen.getByRole('table');
        expect(
            within(table)
                .getAllByRole('columnheader')
                .map((th) => th.textContent),
        ).toEqual(['Nombre', 'Estado', 'Más acciones']);
        expect(within(table).getAllByText('Activo')).toHaveLength(2);
        for (const row of [table, screen.getByRole('list', { name: 'Tus popups y formularios' })]) expect(row.textContent).not.toMatch(/—|\b0\b/);
        expect(await screen.findByText('Más ideas para tu web')).toBeInTheDocument();
        // Ya usa un formulario incrustado: las ideas son de otros tipos, y sin tienda no hay cupones.
        expect(screen.queryByRole('button', { name: /^Usar esta plantilla: .*formulario/i })).toBeNull();
        expect(screen.getAllByRole('button', { name: /^Usar la plantilla «/ }).length).toBeGreaterThan(0);
    });

    it('con todo apagado dice qué hacer y no manda a revisar la web', async () => {
        listed([widget({ status: 'draft', live: false })]);
        render(wrap(<OnsitePage />));
        expect(await screen.findByText(/Activa uno para empezar a recibir datos/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Revisa que tu web esté conectada' })).toBeNull();
    });

    it('con vistas muestra las cifras una vez, y en el celular cada fila las dice con palabras', async () => {
        const seen = { views: 3120, submissions: 186, submit_rate: 0.0596, new_contacts: 139, revenue: '0.00' } as unknown as WidgetSummary['stats'];
        listed([widget({ stats: seen, gives_coupon: true, variants_count: 2 }), widget({ id: 'wg_2', name: 'Sin publicar', status: 'draft', live: false })]);
        render(wrap(<OnsitePage />));
        const totals = await screen.findByLabelText('Lo que consiguieron en los últimos 30 días');
        expect(totals).toHaveTextContent('Vistas3.120');
        expect(totals).toHaveTextContent('Dejaron sus datos186');
        const phone = screen.getByRole('list', { name: 'Tus popups y formularios' });
        const [first, draft] = within(phone).getAllByRole('listitem');
        expect(first).toHaveTextContent('3.120 vistas · 186 dejaron sus datos (6%)');
        expect(first).toHaveTextContent('Con cupón · A/B 2 variantes');
        // Un borrador no se ha visto: su estado basta.
        expect(draft).not.toHaveTextContent(/vistas/);
    });

    it('dice «en tu web» a un negocio sin tienda', () => {
        render(wrap(<WhereItAppears kind="embedded_form" widgetId="wg_1" />));
        expect(screen.getByText('Dónde aparece en tu web')).toBeInTheDocument();
    });
});

describe('un enlace a algo que ya no existe (0.61.0)', () => {
    it('dice «No encontramos…» con el botón para volver; otro error deja «Reintentar»', () => {
        const props = { onRetry: () => undefined, title: 'No encontramos esto', description: 'Puede que lo hayan borrado.', back: '/w/ws_1/en-el-sitio', backLabel: 'Volver' };
        render(wrap(<MissingOrError error={new ApiError(404, 'not_found', 'No query results')} {...props} />));
        expect(screen.getByText('No encontramos esto')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Volver' })).toHaveAttribute('href', '/w/ws_1/en-el-sitio');
        cleanup();
        render(wrap(<MissingOrError error={new ApiError(500, 'server', 'Falló')} {...props} />));
        expect(screen.queryByText('No encontramos esto')).toBeNull();
        expect(screen.getByRole('button', { name: 'Reintentar' })).toBeInTheDocument();
    });

    it('el editor de un popup que no existe lo dice y vuelve a la lista', async () => {
        vi.spyOn(api, 'get').mockRejectedValue(new ApiError(404, 'not_found', 'No query results'));
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        render(
            <QueryClientProvider client={client}>
                <WorkspaceContext.Provider value={{ workspace: services, me }}>
                    <MemoryRouter initialEntries={['/w/ws_1/en-el-sitio/wg_no_existe']}>
                        <Routes>
                            <Route path="/w/:ws/en-el-sitio/:widgetId" element={<WidgetEditorPage />} />
                        </Routes>
                    </MemoryRouter>
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
        expect(await screen.findByText('No encontramos este popup o formulario')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Volver a Popups y formularios' })).toHaveAttribute('href', '/w/ws_1/en-el-sitio');
    });
});

describe('miniatura del chat de la web (0.61.0)', () => {
    it('pinta el chat abierto con el saludo y las sugerencias, dicho «en tu web» sin tienda', () => {
        render(wrap(<TemplateThumb templateKey="web_chat" name="Chat con tu agente" icon={MessagesSquare} />));
        const thumb = screen.getByRole('img', { name: 'Así se ve «Chat con tu agente» en tu web' });
        expect(thumb).toHaveAttribute('data-thumb', 'chat');
        expect(thumb.textContent).toContain('¡Hola! ¿En qué te puedo ayudar?');
        expect(thumb.textContent).toContain('¿Qué medios de pago aceptan?');
    });
});
