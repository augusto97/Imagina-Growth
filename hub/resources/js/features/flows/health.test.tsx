import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { FlowBuilderPage } from './builder/FlowBuilderPage';
import { filterText } from './filterText';
import { FlowsPage } from './FlowsPage';
import type { FlowDetail, FlowHealth, FlowOptions, FlowSummary } from './types';

/*
 * El estado de cada automatización en palabras (0.89.0, docs/diseno/se-mantiene-solo.md §3): se entiende de un vistazo en la lista, se
 * filtra por él, dice la causa con el botón que la arregla y se ve igual dentro de la automatización.
 */

const OWNER: Ability[] = ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'manageSites'];
const VIEWER: Ability[] = ['viewWorkspace', 'viewDashboards'];

const workspaceOf = (abilities: Ability[]) =>
    ({ id: 'ws_1', name: 'Tienda Café', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities, onboarding: { business: 'store' } }) as unknown as Workspace;

const health = (patch: Partial<FlowHealth> = {}): FlowHealth => ({
    state: 'working',
    cause: null,
    message: '12 personas en los últimos 7 días',
    hint: null,
    action: null,
    since: null,
    failing: [],
    can_accept: false,
    ...patch,
});

const site = health({
    state: 'stopped',
    cause: 'site',
    message: 'Tu web cafe.co no manda datos desde el martes.',
    hint: 'Revisa que la web abra y que el plugin Imagina Growth siga activo.',
    action: { label: 'Revisar tu web', path: 'sitios/st_1' },
    since: '2026-11-24T15:00:00Z',
});

const silent = (path: string): FlowHealth =>
    health({
        state: 'stopped',
        cause: 'conditions',
        message: 'Llegaron 34 carritos abandonados desde el viernes y ninguno cumple tus condiciones.',
        action: { label: 'Ver las condiciones', path },
        since: '2026-11-20T15:00:00Z',
        failing: [1],
        can_accept: true,
    });

function flow(patch: Partial<FlowSummary> = {}): FlowSummary {
    return {
        id: 'fl_1',
        name: 'Carrito abandonado',
        description: 'Le escribe a quien deja el carrito.',
        status: 'active',
        template_key: null,
        trigger: { type: 'event', event: 'cart.abandoned', filters: [] },
        goal: null,
        holdout_pct: 0,
        has_published: true,
        activated_at: '2026-10-01T10:00:00Z',
        updated_at: null,
        stats: { entered: 0, live: 0, converted: 0 },
        month: null,
        health: health(),
        ...patch,
    };
}

const cartFilters = [
    { prop: 'items_count', operator: 'gte', value: 1 },
    { prop: 'subtotal', operator: 'gte', value: 500000 },
];

const four = () => [
    flow({ id: 'fl_ok', name: 'Bienvenida' }),
    flow({ id: 'fl_wait', name: 'Cumpleaños', health: health({ state: 'waiting', message: 'El próximo cumpleaños es el 3 de enero.' }) }),
    flow({ id: 'fl_half', name: 'Reponer producto', health: health({ state: 'review', cause: 'not_reached', message: '18 de 30 personas no recibieron nada en los últimos 30 días.', action: { label: 'Pedir permiso', path: 'en-el-sitio' } }) }),
    flow({ id: 'fl_off', name: 'Carrito abandonado', health: site }),
    flow({ id: 'fl_pause', name: 'Segunda compra', status: 'paused', health: null }),
];

const options: FlowOptions = { nodes: [], events: ['cart.abandoned'], templates: [], segments: [], flows: [], date_attributes: [], threshold_metrics: [] };

function detailOf(patch: Partial<FlowDetail> = {}): FlowDetail {
    return {
        ...flow(),
        reentry_policy: { mode: 'once' },
        exclusions: [],
        graph: { nodes: [{ id: 'trigger', type: 'trigger', config: {} }], edges: [] },
        has_draft: false,
        draft_version: null,
        current_version: { id: 'fv_1', version: 1, published_at: null },
        versions: [],
        issues: {},
        webhook: null,
        webhook_secret: null,
        pending: [],
        revision: 'r1',
        ...patch,
    };
}

let list: FlowSummary[];
let detail: FlowDetail;

function open(path: string, abilities: Ability[] = OWNER) {
    vi.spyOn(api, 'get').mockImplementation(((url: string) => {
        if (url === '/api/w/ws_1/flows') return Promise.resolve({ data: list, archived_count: 0, meta: { month: { from: '', to: '' }, currency: 'COP', control_days: 90, min_group: 30, window_days: 5 } });
        if (url === '/api/w/ws_1/flows/options') return Promise.resolve(options);
        if (url === '/api/w/ws_1/flows/fl_1') return Promise.resolve(detail);
        if (url.startsWith('/api/w/ws_1/flows/fl_1/runs')) return Promise.resolve({ data: [], meta: { total: 0, page: 1, last_page: 1 } });
        return new Promise(() => undefined);
    }));
    const workspace = workspaceOf(abilities);
    const router = createMemoryRouter(
        [
            { path: '/w/:ws/flujos', element: <FlowsPage /> },
            { path: '/w/:ws/flujos/:flowId', element: <FlowBuilderPage /> },
            { path: '*', element: <p>Otra pantalla</p> },
        ],
        { initialEntries: [`/w/ws_1/${path}`] },
    );
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return router;
}

let phone = false;

beforeAll(() => {
    globalThis.ResizeObserver = class {
        observe() {}
        unobserve() {}
        disconnect() {}
    };
    Element.prototype.scrollIntoView = () => undefined;
    window.matchMedia = ((query: string) => ({ matches: phone && query.includes('max-width'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined })) as never;
});

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    phone = false;
    list = four();
    detail = detailOf();
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const row = (name: string) => screen.getByRole('link', { name }).closest('li') as HTMLElement;

describe('la lista dice cómo está cada una', () => {
    it('con la palabra, lo que pasa y el botón que lo arregla', async () => {
        open('flujos');
        await screen.findByRole('link', { name: 'Bienvenida' });
        expect(within(row('Bienvenida')).getByText('Funcionando')).toBeInTheDocument();
        expect(row('Bienvenida')).toHaveTextContent('12 personas en los últimos 7 días');
        expect(within(row('Cumpleaños')).getByText('Esperando')).toBeInTheDocument();
        expect(row('Cumpleaños')).toHaveTextContent('El próximo cumpleaños es el 3 de enero.');
        expect(within(row('Reponer producto')).getByText('Por revisar')).toBeInTheDocument();
        expect(within(row('Reponer producto')).getByRole('link', { name: 'Pedir permiso' })).toHaveAttribute('href', '/w/ws_1/en-el-sitio');
        const off = row('Carrito abandonado');
        expect(within(off).getByText('No está enviando')).toBeInTheDocument();
        expect(off).toHaveTextContent('Tu web cafe.co no manda datos desde el martes.');
        expect(off).toHaveTextContent('Revisa que la web abra y que el plugin Imagina Growth siga activo.');
        expect(within(off).getByRole('link', { name: 'Revisar tu web' })).toHaveAttribute('href', '/w/ws_1/sitios/st_1');
        expect(within(row('Segunda compra')).getByText('Pausada')).toBeInTheDocument();
        expect(screen.queryByText('Activa')).not.toBeInTheDocument();
    });

    it('primero lo que necesita atención', async () => {
        open('flujos');
        await screen.findByRole('link', { name: 'Bienvenida' });
        const names = within(screen.getByRole('region', { name: 'Tus automatizaciones' })).getAllByRole('listitem').map((li) => within(li).getAllByRole('link')[0]?.textContent);
        expect(names).toEqual(['Carrito abandonado', 'Reponer producto', 'Bienvenida', 'Cumpleaños', 'Segunda compra']);
    });

    it('arriba, cuántas hay de cada una; al tocar una se filtra y queda en la dirección', async () => {
        const user = userEvent.setup();
        const router = open('flujos');
        const chips = await screen.findByRole('group', { name: 'Filtrar por estado' });
        expect(within(chips).getAllByRole('button').map((b) => b.textContent)).toEqual(['Todas5', 'No está enviando1', 'Por revisar1', 'Funcionando1', 'Esperando1', 'Pausadas1']);
        await user.click(within(chips).getByRole('button', { name: /No está enviando/ }));
        expect(screen.getByRole('link', { name: 'Carrito abandonado' })).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Bienvenida' })).not.toBeInTheDocument();
        expect(router.state.location.search).toBe('?estado=stopped');
        await user.click(within(chips).getByRole('button', { name: /Todas/ }));
        expect(router.state.location.search).toBe('');
    });

    it('el enlace de un aviso la abre filtrada; si ya se arregló, lo dice', async () => {
        list = [flow({ id: 'fl_ok', name: 'Bienvenida' }), flow({ id: 'fl_2', name: 'Pago pendiente' })];
        open('flujos?estado=stopped');
        expect(await screen.findByText('Ninguna está sin enviar. Todo lo que está activo sigue funcionando.')).toBeInTheDocument();
        await userEvent.setup().click(screen.getByRole('button', { name: 'Ver todas' }));
        expect(screen.getByRole('link', { name: 'Bienvenida' })).toBeInTheDocument();
    });

    it('si nadie entró este mes porque una dejó de enviar, no dice que todo sigue', async () => {
        list = [flow({ health: site })];
        open('flujos');
        await screen.findByText('No está enviando');
        expect(screen.queryByTestId('flows-quiet')).not.toBeInTheDocument();
    });

    it('dice cuál condición no se cumple, con su valor', async () => {
        list = [flow({ trigger: { type: 'event', event: 'cart.abandoned', filters: cartFilters }, health: silent('flujos/fl_1?paso=trigger') })];
        open('flujos');
        expect(await screen.findByText(/No se cumple: total del carrito desde \$\s?500\.000/i)).toBeInTheDocument();
    });

    it('«Es normal» deja de insistir y no abre la automatización', async () => {
        const user = userEvent.setup();
        list = [flow({ health: silent('flujos/fl_1?paso=trigger') })];
        const router = open('flujos');
        const normal = health({ state: 'waiting', message: 'La última persona entró el 20 de noviembre. Quedó marcado que es normal.' });
        const post = vi.spyOn(api, 'post').mockImplementation(() => {
            list = [flow({ health: normal })];
            return Promise.resolve({ accepted: 1, health: normal } as never);
        });
        await user.click(await screen.findByRole('button', { name: 'Es normal' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/fl_1/health/accept');
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('No te avisaremos de esta pausa'));
        expect(useToasts.getState().toasts[0]?.description).toBe('Cuando vuelva a entrar alguien, la vigilamos otra vez.');
        expect(router.state.location.pathname).toBe('/w/ws_1/flujos');
        expect(screen.getByText('Esperando')).toBeInTheDocument();
    });

    it('quien no administra el marketing ve la causa, sin «Es normal»', async () => {
        list = [flow({ health: silent('flujos/fl_1?paso=trigger') })];
        open('flujos', VIEWER);
        expect(await screen.findByText('No está enviando')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Es normal' })).not.toBeInTheDocument();
    });
});

describe('dentro de la automatización', () => {
    it('la misma franja, con la causa y el botón', async () => {
        detail = detailOf({ health: site });
        open('flujos/fl_1');
        const strip = await screen.findByRole('region', { name: 'Cómo está' });
        expect(strip).toHaveTextContent('Tu web cafe.co no manda datos desde el martes.');
        expect(within(strip).getByRole('link', { name: 'Revisar tu web' })).toHaveAttribute('href', '/w/ws_1/sitios/st_1');
        expect(screen.getByText('No está enviando')).toBeInTheDocument();
    });

    it('con todo bien no quita espacio: la palabra en la barra', async () => {
        open('flujos/fl_1');
        expect(await screen.findByText('Funcionando')).toBeInTheDocument();
        expect(screen.queryByRole('region', { name: 'Cómo está' })).not.toBeInTheDocument();
    });

    it.each([
        ['flujos/fl_1?paso=trigger', () => screen.findByRole('complementary', { name: 'Ajustes de la automatización' })],
        ['flujos/fl_1?personas=1', () => screen.findByRole('dialog', { name: 'Recorridos' })],
        ['flujos/fl_1?probar=1', () => screen.findByRole('dialog', { name: 'Probar la automatización' })],
        ['flujos/fl_1?resultados=1', () => screen.findByRole('button', { name: 'Resultados', pressed: true })],
    ])('su botón abre lo que dice aunque ya esté en esa pantalla: %s', async (path, opened) => {
        detail = detailOf({ health: silent(path) });
        const router = open('flujos/fl_1');
        await userEvent.setup().click(await screen.findByRole('link', { name: 'Ver las condiciones' }));
        expect(await opened()).toBeInTheDocument();
        await waitFor(() => expect(router.state.location.search).toBe(''));
    });

    it.each([
        ['paso=trigger', () => document.querySelector('[data-step="trigger"]')],
        ['resultados=1', () => screen.getByRole('region', { name: 'Resultados' })],
    ])('en el celular lleva a ese lugar de la pantalla: %s', async (search, place) => {
        phone = true;
        const shown: Element[] = [];
        vi.spyOn(Element.prototype, 'scrollIntoView').mockImplementation(function (this: Element) {
            shown.push(this);
        });
        const router = open(`flujos/fl_1?${search}`);
        await waitFor(() => expect(shown).toEqual([place()]));
        await waitFor(() => expect(router.state.location.search).toBe(''));
    });

    it('en el celular también se ve, se dice que es normal y se abre la prueba', async () => {
        const user = userEvent.setup();
        phone = true;
        detail = detailOf({ health: silent('flujos/fl_1?probar=1') });
        const router = open('flujos/fl_1');
        const strip = await screen.findByRole('region', { name: 'Cómo está' });
        expect(strip).toHaveTextContent('Llegaron 34 carritos abandonados');
        await user.click(within(strip).getByRole('link', { name: 'Ver las condiciones' }));
        expect(await screen.findByRole('dialog', { name: 'Probar la automatización' })).toBeInTheDocument();
        await waitFor(() => expect(router.state.location.search).toBe(''));
        await user.keyboard('{Escape}');
        const post = vi.spyOn(api, 'post').mockResolvedValue({ accepted: 3, health: health({ state: 'waiting', message: 'La última persona entró el 20 de noviembre.' }) });
        await user.click(screen.getByRole('button', { name: 'Es normal' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/fl_1/health/accept');
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('No te avisaremos de esta pausa'));
        expect(useToasts.getState().toasts[0]?.description).toBe('Vale para las 3 que esperan lo mismo. Cuando vuelva a entrar alguien, las vigilamos otra vez.');
    });
});

describe('una condición en palabras', () => {
    const t = i18n.getFixedT('es-CO');
    const say = (event: string, f: Parameters<typeof filterText>[2], more: Partial<FlowOptions> = {}) => filterText(t, event, f, { options: { ...options, ...more }, currency: 'COP', locale: 'es-CO' });

    it('con el dato y el valor como los ve en los ajustes', () => {
        expect(say('cart.abandoned', { prop: 'subtotal', operator: 'gte', value: '500000' })).toBe('Total del carrito desde $500.000');
        expect(say('cart.abandoned', { prop: 'items_count', operator: 'lte', value: 3 })).toBe('Cantidad de productos hasta 3');
        expect(say('cart.abandoned', { prop: 'checkout_started', operator: 'eq', value: '1' })).toBe('Llegó a la página de pago: sí');
        expect(say('cart.abandoned', { prop: 'checkout_started', operator: 'neq', value: '1' })).toBe('Llegó a la página de pago: no');
        expect(say('lead.created', { prop: 'origin', operator: 'in', value: ['form', 'whatsapp'] })).toBe('De dónde llegó: Formulario o WhatsApp');
        expect(say('order.paid', { prop: 'order.payment_method.id', operator: 'neq', value: 'cod' }, { payment_methods: [{ id: 'cod', name: 'Contraentrega' }] })).toBe('Forma de pago: que no sea Contraentrega');
        expect(say('order.paid', { prop: 'order.billing.city', operator: 'contains', value: 'Cali' })).toBe('Ciudad del cliente que contenga «Cali»');
        expect(say('order.paid', { prop: 'order.coupons', operator: 'exists' })).toBe('Cupón que usó: con dato');
        expect(say('order.paid', { prop: 'dato.propio', operator: 'eq', value: 'x' })).toBe('dato.propio: x');
    });
});
