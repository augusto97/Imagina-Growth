import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { QuizEditor } from './editors/QuizEditor';
import { WidgetCard } from './OnsitePage';
import type { Quiz, WidgetSummary } from './types';
import type { SiteCan } from '@/api/types';
import { WhereItAppears } from './WhereItAppears';
import { BANNER_SHORTCODES, embedPlace } from './where';

/* Quiz con fotos, widgets en tarjetas en el celular y dónde aparece cada uno (0.34.0, revisión de módulos W12). */

const workspace = { id: 'ws_1', name: 'Pinturas', currency: 'COP', locale: 'es-CO', abilities: ['manageMarketing', 'viewDashboards'] } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me;

function wrapper({ children }: { children: ReactNode }) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <MemoryRouter>{children}</MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const quiz = (image?: string): Quiz => ({
    questions: [
        {
            id: 'q1',
            text: '¿Dónde vas a pintar?',
            options: [
                { key: 'interior', label: 'Interior', ...(image ? { image } : {}) },
                { key: 'exterior', label: 'Exterior' },
            ],
        },
    ],
    outcomes: { rules: [], fallback: { products: { product_ids: [], category_ids: [], brands: [], max_price: null, kind: null }, message: '' }, limit: 4 },
});

describe('dónde aparece en la tienda: lógica', () => {
    it('el formulario incrustado siempre necesita su código; el quiz solo si va dentro de la página', () => {
        expect(embedPlace('embedded_form', 'wg_01ABC')).toEqual({ code: '[igr_form id="wg_01ABC"]', block: 'form', required: true });
        expect(embedPlace('quiz', 'wg_01ABC', { display: 'embedded' })).toEqual({ code: '[igr_quiz id="wg_01ABC"]', block: 'quiz', required: true });
        expect(embedPlace('quiz', 'wg_01ABC', { display: 'popup' })?.required).toBe(false);
        expect(embedPlace('quiz', 'wg_01ABC')?.required).toBe(false);
    });

    it('los demás tipos se muestran solos y un ID raro no arma código', () => {
        expect(embedPlace('popup', 'wg_01ABC')).toBeNull();
        expect(embedPlace('bar', 'wg_01ABC')).toBeNull();
        expect(embedPlace('embedded_form', 'wg_1"] [x')).toBeNull();
        expect(embedPlace('embedded_form', '')).toBeNull();
    });

    it('los banners: el de la cuenta por defecto y el de arriba con placement', () => {
        expect(BANNER_SHORTCODES.map((s) => s.code)).toEqual(['[igr_banner]', '[igr_banner placement="top"]']);
    });
});

describe('dónde aparece en la tienda: pantalla', () => {
    it('muestra el código con «Copiar» y el bloque con el ID', () => {
        render(<WhereItAppears kind="embedded_form" widgetId="wg_01ABC" />, { wrapper });
        expect(screen.getByText('Dónde aparece en tu tienda')).toBeInTheDocument();
        expect(screen.getByDisplayValue('[igr_form id="wg_01ABC"]')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Copiar/ })).toBeInTheDocument();
        expect(screen.getByText(/Formulario de Imagina Growth.*wg_01ABC/)).toBeInTheDocument();
        expect(screen.getByText(/Solo se ve donde pongas su código/)).toBeInTheDocument();
    });

    it('el quiz como popup dice que el código es opcional; un popup no muestra nada', () => {
        render(<WhereItAppears kind="quiz" widgetId="wg_01ABC" design={{ display: 'popup' }} />, { wrapper });
        expect(screen.getByDisplayValue('[igr_quiz id="wg_01ABC"]')).toBeInTheDocument();
        expect(screen.getByText(/Como popup se abre solo/)).toBeInTheDocument();
        cleanup();
        const other = render(<WhereItAppears kind="popup" widgetId="wg_01ABC" />, { wrapper });
        expect(other.container).toBeEmptyDOMElement();
    });
});

describe('dónde aparece en una web sin nuestro plugin (0.95.0)', () => {
    const wix = { id: 'st_2', name: 'Mi página', url: 'https://pagina.com', status: 'connected', can: ['widgets', 'visits', 'product_feed'] as SiteCan[] };
    const store = { id: 'st_1', name: 'Mi tienda', url: 'https://tienda.co', status: 'connected', can: ['widgets', 'orders', 'commands'] as SiteCan[] };
    const tag = `<div data-igr-slot="form" data-igr-ctx='{"widgetId":"wg_01ABC"}'></div>`;

    it('da la etiqueta que llena la línea de código, sin hablar de bloques de WordPress', () => {
        render(<WhereItAppears kind="embedded_form" widgetId="wg_01ABC" sites={[wix]} />, { wrapper });
        expect(screen.getByRole('textbox', { name: 'Código del formulario' })).toHaveValue(tag);
        expect(screen.queryByDisplayValue('[igr_form id="wg_01ABC"]')).toBeNull();
        expect(screen.queryByText(/WordPress/)).toBeNull();
    });

    it('con una tienda y otra página salen las dos, cada una con su nombre; con una elegida, solo la suya', () => {
        render(<WhereItAppears kind="embedded_form" widgetId="wg_01ABC" sites={[store, wix]} />, { wrapper });
        expect(screen.getByRole('textbox', { name: 'En tu WordPress' })).toHaveValue('[igr_form id="wg_01ABC"]');
        expect(screen.getByRole('textbox', { name: 'En tus otras webs' })).toHaveValue(tag);
        cleanup();
        render(<WhereItAppears kind="embedded_form" widgetId="wg_01ABC" sites={[store, wix]} siteId="st_1" />, { wrapper });
        expect(screen.getByRole('textbox', { name: 'Código del formulario' })).toHaveValue('[igr_form id="wg_01ABC"]');
        expect(screen.queryByDisplayValue(tag)).toBeNull();
    });
});

describe('quiz con foto en cada respuesta', () => {
    it('el botón de la foto abre el enlace y lo guarda en la opción', () => {
        const onChange = vi.fn();
        render(<QuizEditor quiz={quiz()} options={undefined} onChange={onChange} widgetId="wg_01ABC" canManage={false} />, { wrapper });
        expect(screen.queryByLabelText('Enlace de la foto de la respuesta 1')).toBeNull();
        const toggle = screen.getByRole('button', { name: 'Foto de la respuesta 1' });
        expect(toggle).toHaveAttribute('aria-pressed', 'false');

        fireEvent.click(toggle);
        expect(toggle).toHaveAttribute('aria-pressed', 'true');
        // Sin permiso para cambiar no hay botón de subir: solo el enlace.
        expect(screen.queryByRole('button', { name: /Subir imagen/ })).toBeNull();
        fireEvent.change(screen.getByLabelText('Enlace de la foto de la respuesta 1'), { target: { value: 'https://cdn.co/interior.jpg' } });
        const next = onChange.mock.calls.at(-1)?.[0] as Quiz;
        expect(next.questions[0]?.options[0]?.image).toBe('https://cdn.co/interior.jpg');
        expect(next.questions[0]?.options[1]).not.toHaveProperty('image');
    });

    it('una respuesta con foto la muestra de una, con la miniatura, subir y quitar', () => {
        const onChange = vi.fn();
        const { container } = render(<QuizEditor quiz={quiz('https://cdn.co/interior.jpg')} options={undefined} onChange={onChange} widgetId="wg_01ABC" canManage />, { wrapper });
        expect(screen.getByLabelText('Enlace de la foto de la respuesta 1')).toHaveValue('https://cdn.co/interior.jpg');
        expect(container.querySelector('img')?.getAttribute('src')).toBe('https://cdn.co/interior.jpg');
        expect(screen.getByRole('button', { name: /Subir imagen/ })).toBeInTheDocument();
        expect(screen.getByText(/salen en tarjetas/)).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Quitar la imagen' }));
        const next = onChange.mock.calls.at(-1)?.[0] as Quiz;
        expect(next.questions[0]?.options[0]?.image).toBeUndefined();
    });
});

describe('widgets en tarjetas en el celular', () => {
    const widget: WidgetSummary = {
        id: 'wg_01ABC',
        name: 'Cupón de bienvenida',
        kind: 'popup',
        status: 'active',
        live: true,
        priority: 0,
        site_id: null,
        variants_count: 2,
        gives_coupon: true,
        starts_at: null,
        ends_at: null,
        updated_at: null,
        created_at: null,
        stats: { views: 1200, visitors: 900, submissions: 84, new_contacts: 60, known_contacts: 24, orders: 9, buyers: 9, revenue: '1250000.00', submit_rate: 0.07, conversion_rate: 0.01 },
    };

    it('nombre, tipo, estado y las cifras en una línea, con el enlace al editor', () => {
        render(
            <ul>
                <WidgetCard widget={widget} store />
            </ul>,
            { wrapper },
        );
        const link = screen.getByRole('link');
        expect(link).toHaveAttribute('href', '/w/ws_1/en-el-sitio/wg_01ABC');
        expect(within(link).getByText('Cupón de bienvenida')).toBeInTheDocument();
        expect(within(link).getByText('Activo')).toBeInTheDocument();
        // En palabras y en un renglón, sin repetir los nombres de las columnas en cada fila (0.84.0).
        expect(link.textContent.replace(/\u00a0/g, ' ')).toContain('1.200 vistas · 84 dejaron sus datos (7%) · $1.250.000 en ventas');
        expect(link).toHaveTextContent('Popup · Con cupón · A/B 2 variantes');
    });

    it('sin tienda no nombra las ventas y sin cifras no pone rayas', () => {
        render(
            <ul>
                <WidgetCard widget={{ ...widget, revenue: '9.00' } as WidgetSummary} store={false} />
                <WidgetCard widget={{ ...widget, id: 'wg_2', stats: null }} store={false} />
            </ul>,
            { wrapper },
        );
        const [seen, none] = screen.getAllByRole('link');
        expect(seen).not.toHaveTextContent('ventas');
        expect(none).not.toHaveTextContent(/—|vistas/);
    });
});
