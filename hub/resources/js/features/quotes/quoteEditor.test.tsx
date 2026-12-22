import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { preset } from './model';
import { QuoteEditorPage } from './QuoteEditorPage';
import { QuotesPage } from './QuotesPage';
import type { Calculator, CalculatorList, QuoteRequest } from './types';

/* El editor de la calculadora por partes y las cotizaciones recibidas (0.61.0). */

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
    abilities: ['viewWorkspace', 'manageMarketing', 'manageServices'],
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const t = (key: string) => key;
const calculator = (over: Partial<Calculator> = {}): Calculator => ({
    id: 'qc_1',
    name: 'Pintura de interiores',
    kind: 'area',
    status: 'draft',
    site_id: null,
    definition: preset('area', t).definition,
    capture: { required: true, fields: ['first_name', 'phone'], require: 'phone', consent_channels: ['whatsapp'], title: null, cta: null, success: null, whatsapp_number: null },
    shortcode: '[igr_quote id="qc_1"]',
    page_url: 'https://growth.test/p/abc/cotizar/qc_1',
    updated_at: '2026-12-01T10:00:00Z',
    stats: { quotes_30d: 0, contacts_30d: 0, leads_30d: 0, avg_mid: null },
    ...over,
});

let list: CalculatorList;
let requests: QuoteRequest[];
let calls: { method: string; url: string; body: unknown }[];
const json = (data: unknown) => new Response(JSON.stringify(data), { status: 200, headers: { 'Content-Type': 'application/json' } });

beforeEach(() => {
    list = { can_manage: true, ai: false, currency: 'COP', sites: [], data: [calculator()] };
    requests = [];
    calls = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const method = init?.method ?? 'GET';
            const body: unknown = typeof init?.body === 'string' ? JSON.parse(init.body) : null;
            calls.push({ method, url, body });
            if (url.includes('/quotes/page-preview')) return Promise.resolve(json({ url: '/api/w/ws_1/quotes/page-preview/abc' }));
            if (url.includes('/preview')) return Promise.resolve(json({ min: '320000', max: '390000', mid: '355000', answers: {}, lines: [{ label: 'Área (20 m²)', amount: '240000' }] }));
            if (method === 'PATCH') return Promise.resolve(json({ ...calculator(), ...(body as object), updated_at: '2026-12-02T10:00:00Z' }));
            if (url.includes('/calculators/qc_1')) return Promise.resolve(json(list.data[0]));
            if (url.includes('/calculators')) return Promise.resolve(json(list));
            if (url.includes('/requests')) return Promise.resolve(json({ data: url.includes('calculator=qc_2') ? [] : requests, meta: { current_page: 1, last_page: 1, total: requests.length } }));
            return Promise.resolve(json({ data: [] }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(path: string) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <MemoryRouter initialEntries={[path]}>
                        <Routes>
                            <Route path="/w/:ws/en-el-sitio/cotizador" element={<QuotesPage />} />
                            <Route path="/w/:ws/en-el-sitio/cotizador/:calculatorId" element={<QuoteEditorPage />} />
                        </Routes>
                    </MemoryRouter>
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('editor de la calculadora (0.61.0)', () => {
    it('cabecera compacta con el enlace sin publicar, el QR y Publicar; los precios muestran el resultado con el rango', async () => {
        const user = userEvent.setup();
        show('/w/ws_1/en-el-sitio/cotizador/qc_1');
        expect(await screen.findByRole('heading', { name: 'Pintura de interiores' })).toBeTruthy();
        expect(screen.getByText('growth.test/p/abc/cotizar/qc_1')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Copiar enlace' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Publicar' })).toBeTruthy();
        expect(screen.getByRole('radiogroup', { name: 'Partes del cotizador' })).toBeTruthy();
        expect(screen.getByRole('radio', { name: 'Preguntas' })).toHaveProperty('ariaChecked', 'true');
        expect(screen.getByRole('radio', { name: 'Inicio' })).toHaveProperty('ariaChecked', 'true');

        // La vista previa abre la página en las preguntas…
        const frame = await screen.findByTitle('Vista previa del cotizador', {}, { timeout: 2000 });
        expect(frame.getAttribute('src')).toBe('/api/w/ws_1/quotes/page-preview/abc');

        // …y al ir a «Precios» muestra el resultado con las respuestas de ejemplo y el desglose.
        await user.click(screen.getByRole('radio', { name: 'Precios' }));
        expect(screen.getByRole('radio', { name: 'Resultado' })).toHaveProperty('ariaChecked', 'true');
        expect(screen.getByTitle('Vista previa del cotizador').getAttribute('src')).toBe('/api/w/ws_1/quotes/page-preview/abc/result?a%5Barea%5D=20&a%5Btipo%5D=interior');
        expect(await screen.findByText(/\$320\.000\s–\s\$390\.000/, {}, { timeout: 2000 })).toBeTruthy();
        expect(screen.getByText('Área (20 m²)')).toBeTruthy();

        // Cambiar una respuesta de prueba vuelve a pintar el resultado con ella (las preguntas de prueba van con su clave de texto).
        await user.selectOptions(screen.getByLabelText('quotes.presets.area.kind'), 'exterior');
        expect(screen.getByTitle('Vista previa del cotizador').getAttribute('src')).toContain('a%5Btipo%5D=exterior');

        // El QR de un borrador pide publicar primero.
        await user.click(screen.getByRole('button', { name: 'Código QR y compartir' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByRole('heading', { name: 'Publícalo para compartirlo' })).toBeTruthy();
        expect(within(dialog).getByRole('button', { name: 'Publicar' })).toBeTruthy();
    });

    it('con cambios aparece la barra para guardar o descartar; guardar manda la calculadora', async () => {
        const user = userEvent.setup();
        show('/w/ws_1/en-el-sitio/cotizador/qc_1');
        await screen.findByRole('heading', { name: 'Pintura de interiores' });
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
        await user.click(screen.getByRole('radio', { name: 'Dónde' }));
        const name = screen.getByLabelText('Nombre');
        await user.clear(name);
        await user.type(name, 'Pintura de casas');
        expect(screen.getByRole('heading', { name: 'Pintura de casas' })).toBeTruthy();
        expect(screen.getByText('Tienes cambios sin guardar.')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Descartar' }));
        expect(screen.getByRole('heading', { name: 'Pintura de interiores' })).toBeTruthy();
        await user.type(screen.getByLabelText('Nombre'), ' 2');
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        const patch = calls.find((c) => c.method === 'PATCH');
        expect(patch?.url).toContain('/quotes/calculators/qc_1');
        expect(patch?.body).toMatchObject({ name: 'Pintura de interiores 2', site_id: null });
        // Después de guardar sigue en la misma parte.
        expect(await screen.findByRole('radio', { name: 'Dónde' })).toHaveProperty('ariaChecked', 'true');
    });

    it('dice por dónde le llega la copia y, con WhatsApp oficial, se elige la plantilla (0.78.0)', async () => {
        const user = userEvent.setup();
        list.copy = { whatsapp: 'template', email: false, templates: [{ id: 'tpl_1', name: 'Tu cotización' }] };
        show('/w/ws_1/en-el-sitio/cotizador/qc_1');
        await screen.findByRole('heading', { name: 'Pintura de interiores' });
        await user.click(screen.getByRole('radio', { name: 'Contacto' }));
        expect(screen.getByText(/Hoy no le llega ninguna copia/)).toBeTruthy();
        await user.selectOptions(screen.getByLabelText('Plantilla de WhatsApp para enviarla'), 'tpl_1');
        expect(screen.getByText('Le llega su precio con el enlace por WhatsApp.')).toBeTruthy();
        expect(screen.getByText(/{{ cotizacion.enlace }}/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(calls.find((c) => c.method === 'PATCH')?.body).toMatchObject({ capture: { whatsapp_template: 'tpl_1' } }));
    });

    it('publicada: copia y abre el enlace, y en «Más acciones» lleva a sus cotizaciones', async () => {
        const user = userEvent.setup();
        list = { ...list, data: [calculator({ status: 'active' })] };
        show('/w/ws_1/en-el-sitio/cotizador/qc_1');
        await screen.findByRole('heading', { name: 'Pintura de interiores' });
        expect(screen.getByRole('button', { name: 'Copiar enlace' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Abrir la página' }).getAttribute('href')).toBe('https://growth.test/p/abc/cotizar/qc_1');
        expect(screen.queryByRole('button', { name: 'Publicar' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Más acciones' }));
        expect(screen.getByRole('menuitem', { name: 'Ver cotizaciones recibidas' }).getAttribute('href')).toBe('/w/ws_1/en-el-sitio/cotizador?calculadora=qc_1#cotizaciones');
        expect(screen.getByRole('menuitem', { name: 'Pausar' })).toBeTruthy();
    });
});

describe('cotizaciones recibidas (0.61.0)', () => {
    it('dice en palabras lo que pidió cada persona (las opciones van con su clave de texto) y filtra por calculadora', async () => {
        const user = userEvent.setup();
        list = { ...list, data: [calculator({ status: 'active' }), calculator({ id: 'qc_2', name: 'Pisos', kind: 'service', definition: preset('service', t).definition })] };
        requests = [
            {
                id: 'qt_1',
                created_at: '2026-12-10T15:00:00Z',
                calculator: 'Pintura de interiores',
                calculator_id: 'qc_1',
                estimate_min: '686000',
                estimate_max: '839000',
                currency: 'COP',
                answers: { area: '40', tipo: 'exterior' },
                lead_id: 'ld_1',
                contact: { id: 'ct_1', name: 'Ana Pérez', email: null, phone: null },
            },
        ];
        show('/w/ws_1/en-el-sitio/cotizador');
        const card = (await screen.findByRole('heading', { name: /Cotizaciones recibidas/ })).closest('#cotizaciones') as HTMLElement;
        const table = await within(card).findByRole('table');
        expect(within(table).getByText('40 m² · quotes.presets.area.exterior')).toBeTruthy();
        expect(within(table).getByText(/\$686\.000\s–\s\$839\.000/)).toBeTruthy();
        expect(within(table).getByRole('link', { name: 'Ana Pérez' }).getAttribute('href')).toBe('/w/ws_1/contactos/ct_1');
        expect(within(table).getByText('Lead')).toBeTruthy();
        await user.selectOptions(within(card).getByLabelText('Calculadora'), 'qc_2');
        expect(await within(card).findByText(/Esta calculadora todavía no tiene cotizaciones/)).toBeTruthy();
        expect(calls.some((c) => c.url.includes('/requests?page=1&calculator=qc_2'))).toBe(true);
    });
});
