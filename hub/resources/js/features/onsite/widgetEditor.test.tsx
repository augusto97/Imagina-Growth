import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { PHONE_QUERY } from '@/hooks/useMedia';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { OnsiteOptions, Targeting, WidgetDetail, WidgetStatsDetail } from './types';
import { WidgetEditorPage } from './WidgetEditorPage';

/* El editor de un popup o formulario (0.84.0): qué se ve primero, un solo aviso a la vista y los resultados sin cajas dentro de cajas. */

const user = userEvent.setup({ pointerEventsCheck: 0 });
const workspace = {
    id: 'ws_1',
    name: 'Pinturas Andinas',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    country: 'CO',
    settings: {},
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'],
    capabilities: { store: true, services: false },
    business_type: 'store',
} as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace], require_two_factor: false } as unknown as Me;

const targeting = (patch: Partial<Targeting> = {}): Targeting => ({
    trigger: { type: 'time', value: 8 },
    pages: { include: [], exclude: [] },
    page_types: [],
    devices: [],
    new_visitors: null,
    segments: [],
    utm: {},
    cart_value_min: null,
    countries: [],
    cities: [],
    frequency: { max_views: 2, cooldown_days: 7 },
    hide_for_subscribers: true,
    referral: false,
    ...patch,
});
const content = { title: 'Bienvenido', body: 'Déjanos tu correo', fields: [{ key: 'email', required: true, label: 'Correo' }], cta: 'Quiero', success: 'Listo', footer: '' };
const design = { position: 'center', theme: { background: '#ffffff', text: '#111827', accent: '#4F46E5', button_text: '#ffffff' } };
const variant = (key: string, weight: number) => ({ key, weight, design, content });
const popup = (patch: Partial<WidgetDetail> = {}): WidgetDetail =>
    ({
        id: 'wg_popup',
        name: 'Bienvenida con cupón de WhatsApp',
        kind: 'popup',
        status: 'active',
        live: true,
        priority: 0,
        site_id: null,
        variants_count: 1,
        gives_coupon: false,
        starts_at: null,
        ends_at: null,
        updated_at: null,
        created_at: null,
        targeting: targeting(),
        variants: [variant('a', 100)],
        consent_config: { channels: ['email'], double_opt_in: false, template_id: null },
        coupon_config: { enabled: false, kind: 'percent', amount: '0', expires_in_days: 0, prefix: '', minimum_amount: null },
        quiz: null,
        ab: { auto_winner: false, winner: null },
        ...patch,
    }) as unknown as WidgetDetail;

const options = {
    kinds: ['popup'],
    templates: [],
    page_types: ['home', 'product'],
    devices: ['desktop', 'mobile', 'tablet'],
    triggers: ['exit_intent', 'time', 'scroll', 'immediate', 'click'],
    sites: [{ id: 'st_1', name: 'Tienda', url: 'https://tienda.co', status: 'connected' }],
    segments: [],
    consent_texts: [],
    email_templates: [],
    categories: [],
    brands: [],
    workspace: { currency: 'COP', country: 'CO', timezone: 'America/Bogota' },
    popup_widgets: { plugin: '0.1.10', old_sites: [{ id: 'st_1', name: 'Tienda', plugin_version: '0.1.9' }] },
} as unknown as OnsiteOptions;

const row = (key: string, views: number, submissions: number) => ({
    key,
    views,
    visitors: views,
    submissions,
    whatsapp: 0,
    new_contacts: submissions,
    known_contacts: 0,
    orders: 0,
    buyers: 0,
    revenue: '0.00',
    submit_rate: views ? submissions / views : null,
    conversion_rate: null,
});
const stats = (keys: string[], views = 3120): WidgetStatsDetail =>
    ({
        range: { from: '2026-11-24', to: '2026-12-23' },
        currency: 'COP',
        totals: { ...row('a', views, views ? 186 : 0), orders: 20, buyers: 18, revenue: '11058800.00' },
        daily: [{ date: '2026-12-01', views: 10, submissions: 2 }],
        variants: keys.map((k) => row(k, views, 90)),
        winner: null,
        ab: null,
    });

let current: WidgetDetail;
let results: WidgetStatsDetail;

function open() {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <TooltipProvider>
                    <MemoryRouter initialEntries={['/w/ws_1/en-el-sitio/wg_popup']}>
                        <Routes>
                            <Route path="/w/:ws/en-el-sitio/:widgetId" element={<WidgetEditorPage />} />
                        </Routes>
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}
const tab = async (name: string) => user.click(await screen.findByRole('tab', { name }));

beforeEach(() => {
    current = popup();
    results = stats(['a']);
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path.endsWith('/options')
                ? options
                : path.includes('/stats')
                  ? results
                  : path.includes('/captures')
                    ? { data: [], next_cursor: null }
                    : path.endsWith('/widgets/wg_popup')
                      ? current
                      : { data: [] },
        ),
    );
    vi.spyOn(api, 'post').mockResolvedValue({ html: '<p>vista</p>' });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('lo primero que se ve', () => {
    it('no repite las reglas arriba: están en su pestaña', async () => {
        open();
        await tab('Contenido');
        expect(screen.queryByText('Cuándo se muestra')).toBeNull();
        await tab('Reglas');
        const panel = screen.getByRole('tabpanel');
        expect(within(panel).getByText('Cuándo se muestra')).toBeInTheDocument();
        expect(within(panel).getByText(/A los 8 segundos de abrir la página · en todas las páginas · no a quien ya te dejó sus datos/)).toBeInTheDocument();
    });

    it('el aviso del plugin sale una vez: junto a la vista previa y, en Resultados, arriba de las cifras', async () => {
        open();
        const text = 'Actualiza el plugin a la 0.1.10 para ver este popup como lo dejas aquí';
        await tab('Contenido');
        const preview = await screen.findByRole('complementary', { name: 'Vista previa' });
        expect(within(preview).getByText(text)).toBeInTheDocument();
        expect(screen.getAllByText(text)).toHaveLength(1);
        await tab('Resultados');
        expect(await screen.findAllByText(text)).toHaveLength(1);
        expect(screen.queryByRole('complementary', { name: 'Vista previa' })).toBeNull();
    });

    it('en el celular la vista previa abre en celular', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: query === PHONE_QUERY, media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
        open();
        await tab('Contenido');
        expect(within(screen.getByRole('radiogroup', { name: 'Dispositivo de la vista previa' })).getByRole('radio', { name: 'Celular' })).toBeChecked();
    });
});

describe('guardar', () => {
    it('la barra sale abajo cuando hay cambios, y «Descartar» los quita', async () => {
        current = popup({ status: 'draft', live: false });
        open();
        const title = await screen.findByLabelText('Título');
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
        await user.type(title, ' a la tienda');
        const bar = screen.getByRole('region', { name: 'Cambios sin guardar' });
        await user.click(within(bar).getByRole('button', { name: 'Descartar' }));
        expect(title).toHaveValue('Bienvenido');
        expect(screen.queryByRole('region', { name: 'Cambios sin guardar' })).toBeNull();
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(current);
        await user.type(title, '!');
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(patch).toHaveBeenCalledTimes(1));
    });
});

describe('las reglas menos usadas', () => {
    it('van plegadas; si ya hay una puesta, abiertas', async () => {
        open();
        await tab('Reglas');
        const more = screen.getByText('Más condiciones').closest('details');
        expect(more).not.toHaveAttribute('open');
        cleanup();
        current = popup({ targeting: targeting({ countries: ['CO'] }) });
        open();
        await tab('Reglas');
        expect(screen.getByText('Más condiciones').closest('details')).toHaveAttribute('open');
        // Los países se leen por su nombre.
        expect(screen.getByRole('checkbox', { name: 'Colombia' })).toBeChecked();
        expect(screen.getByText(/desde Colombia/)).toBeInTheDocument();
    });
});

describe('resultados', () => {
    it('ocupan la página, sin la vista previa, y con una sola versión no repiten la tabla', async () => {
        open();
        const totals = await screen.findByLabelText('Resultados de los últimos 30 días');
        expect(totals).toHaveTextContent('Vistas3.120');
        expect(totals).toHaveTextContent('Dejaron sus datos186');
        expect(totals).toHaveTextContent('Ventas$');
        expect(screen.queryByRole('complementary', { name: 'Vista previa' })).toBeNull();
        expect(screen.queryByText('Por variante')).toBeNull();
        await tab('Contenido');
        expect(screen.getByRole('complementary', { name: 'Vista previa' })).toBeInTheDocument();
    });

    it('con dos versiones las compara', async () => {
        current = popup({ variants: [variant('a', 50), variant('b', 50)] as unknown as WidgetDetail['variants'], variants_count: 2 });
        results = stats(['a', 'b']);
        open();
        expect(await screen.findByText('Por variante')).toBeInTheDocument();
    });

    it('sin vistas dice qué revisar, una vez y sin ceros', async () => {
        results = stats(['a'], 0);
        open();
        expect(await screen.findByText('Nadie lo ha visto en los últimos 30 días')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Revisar mi sitio' })).toHaveAttribute('href', '/w/ws_1/sitios/st_1');
        expect(screen.queryByLabelText('Resultados de los últimos 30 días')).toBeNull();
    });
});
