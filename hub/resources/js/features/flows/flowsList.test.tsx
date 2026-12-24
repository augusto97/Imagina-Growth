import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { SectionSlot, SectionStrategy, StrategyKey } from '@/features/strategies/types';
import { FlowsPage, QUICK_HOLDOUT_PCT } from './FlowsPage';
import type { FlowSummary } from './types';

/*
 * Mensajes → Automatizaciones (0.34.0, revisión de módulos M8): el recorrido del mes en personas en cada fila, «Medir con
 * grupo de control» en un clic y tres automatizaciones sugeridas debajo de la lista.
 */

const OWNER: Ability[] = ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'manageSites'];

function wrap(node: ReactNode, abilities: Ability[] = OWNER) {
    const workspace = {
        id: 'ws_1',
        name: 'Tienda Café',
        slug: 'cafe',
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
        onboarding: { business: 'store' },
    } as unknown as Workspace;
    const me = {
        user: {
            id: 'usr_1',
            name: 'Dueña',
            email: 'duena@cafe.co',
            locale: 'es-CO',
        },
        workspaces: [workspace],
        require_two_factor: false,
    };
    const client = new QueryClient({
        defaultOptions: {
            queries: { retry: false },
            mutations: { retry: false },
        },
    });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me } as never}>{node}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function flow(patch: Partial<FlowSummary> = {}): FlowSummary {
    return {
        id: 'flw_1',
        name: 'Carrito abandonado',
        description: 'Le escribe a quien deja el carrito.',
        status: 'active',
        template_key: 'abandoned_cart',
        trigger: { type: 'event', event: 'cart.abandoned' },
        goal: { event: 'order.paid', within_hours: 72 },
        holdout_pct: 0,
        has_published: true,
        activated_at: '2026-11-01T10:00:00Z',
        updated_at: '2026-11-01T10:00:00Z',
        stats: {} as FlowSummary['stats'],
        strategy: 'abandoned_cart',
        month: {
            revenue: '0.00',
            orders: 0,
            conversions: 1,
            messages: 4,
            entered: 3,
            received: 2,
            converted: 1,
            replied: 0,
            chat_sales: { revenue: '0.00', orders: 0 },
            control: {
                treatment_n: 3,
                treatment_converted: 1,
                holdout_n: 0,
                holdout_converted: 0,
                enough: false,
                difference: null,
            },
        },
        ...patch,
    } as FlowSummary;
}

function suggestion(key: StrategyKey, slot: SectionSlot, name: string): SectionStrategy {
    return {
        key,
        slot,
        goal: 'recover_sales',
        audience: 'store',
        business_types: ['store'],
        verticals: 'all',
        relevant: true,
        recommended: false,
        recommended_rank: null,
        available: true,
        unavailable_reason: null,
        name,
        promise: 'Lo que promete.',
        status: 'available',
        problems: [],
        modules: [],
        tools: ['flows'],
        plans: [],
        requirements: [],
        abilities: ['manageMarketing'],
        potential: null,
        result: null,
        manage_to: null,
        activated_at: null,
        paused_at: null,
    };
}

/** El hub de mentira: la lista de automatizaciones, las sugeridas de la sección; lo demás se queda cargando. */
function mockHub(flows: FlowSummary[], totals: Record<string, unknown> = {}, archived: FlowSummary[] = []) {
    const suggested = [
        suggestion('payment_pending', 'recover', 'Cobra los pagos pendientes'),
        suggestion('second_purchase', 'buy_again', 'La segunda compra'),
        suggestion('birthday', 'keep', 'Feliz cumpleaños'),
    ];
    return vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path === '/api/w/ws_1/flows') {
            return Promise.resolve({
                data: flows,
                archived_count: archived.length,
                meta: {
                    month: { from: '2026-11-01', to: '2026-11-30' },
                    currency: 'COP',
                    control_days: 90,
                    min_group: 30,
                    totals: {
                        revenue: '0.00',
                        orders: 0,
                        replied: 0,
                        chat_sales: { revenue: '0.00', orders: 0 },
                        ...totals,
                    },
                    window_days: 5,
                },
            });
        }
        if (path === '/api/w/ws_1/flows/archived') return Promise.resolve({ data: archived });
        if (path === '/api/w/ws_1/sections/automations/strategies') {
            return Promise.resolve({
                section: 'automations',
                currency: 'COP',
                data: suggested,
            });
        }
        return new Promise(() => undefined);
    });
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Automatizaciones (M8)', () => {
    it('cada fila dice el recorrido del mes en personas: entraron → recibieron → compraron', async () => {
        mockHub([flow()]);
        render(wrap(<FlowsPage />));
        const funnel = await screen.findByLabelText('3 entraron, 2 recibieron, 1 compró');
        expect(funnel).toHaveTextContent('3 entraron');
        expect(funnel).toHaveTextContent('2 recibieron');
        expect(funnel).toHaveTextContent('1 compró');
    });

    it('una que espera a que algo no pase dice cuántas veces actuó y cuántas ya no hacía falta (0.93.0)', async () => {
        const base = flow().month;
        if (!base) throw new Error('sin mes');
        const watch = { type: 'watch', moment: 'chat_unanswered', for: { value: 30, unit: 'minutes' }, business_hours: true, settings: {} } as FlowSummary['trigger'];
        const none = { ...base, conversions: 0, messages: 0, received: 0, converted: 0 };
        mockHub([
            flow({ id: 'flw_a', name: 'Al equipo de Ventas', trigger: watch, stats: { entered: 41, live: 0, converted: 0, not_needed: 12 }, month: { ...none, entered: 29 } }),
            flow({ id: 'flw_b', name: 'Se recuerda el pago', trigger: watch, stats: { entered: 1, live: 0, converted: 0, not_needed: 1 }, month: base }),
            flow({ id: 'flw_c', name: 'Todavía nadie', trigger: watch, stats: { entered: 0, live: 0, converted: 0, not_needed: 0 }, month: { ...none, entered: 0 } }),
        ]);
        render(wrap(<FlowsPage />));
        const row = async (name: string) => (await screen.findByText(name)).closest('li') as HTMLElement;
        // Pasa chats y no le escribe a nadie: sus cifras son las personas a las que les tocó, no mensajes en cero.
        expect(await row('Al equipo de Ventas')).toHaveTextContent('41 veces en los últimos 30 días · en 12 ya no hacía falta');
        expect(await row('Al equipo de Ventas')).toHaveTextContent('29 personas este mes');
        expect(await row('Al equipo de Ventas')).not.toHaveTextContent(/recibi|Sin movimiento/);
        expect(await row('Se recuerda el pago')).toHaveTextContent('Una vez en los últimos 30 días · en una ya no hacía falta');
        expect(await row('Se recuerda el pago')).toHaveTextContent('2 recibieron');
        expect(await row('Todavía nadie')).toHaveTextContent('Sin movimiento este mes');
    });

    it('una que contesta en el chat lo dice con su ícono, y la que no le escribe a nadie no ofrece medir con grupo de control (0.93.0)', async () => {
        const user = userEvent.setup();
        const watch = { type: 'watch', moment: 'chat_unanswered', for: { value: 30, unit: 'minutes' }, business_hours: true, settings: {} } as FlowSummary['trigger'];
        mockHub([
            flow({ id: 'flw_a', name: 'Contesta en el chat', channels: ['chat', 'email'] }),
            flow({ id: 'flw_b', name: 'Al equipo de Ventas', trigger: watch, goal: null, channels: [] }),
            flow({ id: 'flw_c', name: 'Se recuerda el pago', trigger: watch, goal: null, channels: ['whatsapp'] }),
        ]);
        render(wrap(<FlowsPage />));
        const row = (await screen.findByText('Contesta en el chat')).closest('li') as HTMLElement;
        expect(within(row).getByRole('img', { name: 'Respuesta en el chat' })).toBeInTheDocument();
        const offers = async (name: string) => {
            await user.click(screen.getByRole('button', { name: `Más acciones de «${name}»` }));
            await screen.findByRole('menuitem', { name: 'Pausar' });
            const there = screen.queryByRole('menuitem', { name: 'Medir con grupo de control' }) !== null;
            await user.keyboard('{Escape}');
            return there;
        };
        expect(await offers('Contesta en el chat')).toBe(true);
        expect(await offers('Se recuerda el pago')).toBe(true);
        expect(await offers('Al equipo de Ventas')).toBe(false);
    });

    it('sin nadie que entrara este mes no pinta el recorrido', async () => {
        const base = flow().month;
        if (!base) throw new Error('sin mes');
        mockHub([
            flow({
                month: {
                    ...base,
                    entered: 0,
                    received: 0,
                    converted: 0,
                    conversions: 0,
                },
            }),
        ]);
        render(wrap(<FlowsPage />));
        await screen.findByText('Carrito abandonado');
        expect(screen.queryByText(/entraron/)).not.toBeInTheDocument();
    });

    it('«Medir con grupo de control» lo prende en un clic con el 10 %, sin abrir la automatización', async () => {
        const user = userEvent.setup();
        mockHub([flow()]);
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({
            ...flow({ holdout_pct: QUICK_HOLDOUT_PCT }),
            graph: { nodes: [], edges: [] },
        });
        render(wrap(<FlowsPage />));

        await user.click(await screen.findByRole('button', { name: 'Más acciones de «Carrito abandonado»' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Medir con grupo de control' }));
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/flows/flw_1', {
            holdout_pct: 10,
        });
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toContain('el 10 %'));
        // Sigue en la lista: el clic no abre el constructor.
        expect(screen.getByRole('heading', { name: 'Automatizaciones' })).toBeInTheDocument();
    });

    it('con grupo de control, o sin permiso para cambiarlo, no lo ofrece; sin él, la fila no repite que no hay', async () => {
        const user = userEvent.setup();
        mockHub([flow({ holdout_pct: 10 })]);
        const withControl = render(wrap(<FlowsPage />));
        await user.click(await screen.findByRole('button', { name: 'Más acciones de «Carrito abandonado»' }));
        await screen.findByRole('menuitem', { name: 'Pausar' });
        expect(screen.queryByRole('menuitem', { name: 'Medir con grupo de control' })).not.toBeInTheDocument();
        withControl.unmount();

        mockHub([flow()]);
        render(wrap(<FlowsPage />, ['viewWorkspace', 'viewDashboards']));
        await user.click(await screen.findByRole('button', { name: 'Más acciones de «Carrito abandonado»' }));
        await screen.findByRole('menuitem', { name: 'Ver en Estrategias' });
        expect(screen.queryByRole('menuitem', { name: 'Medir con grupo de control' })).not.toBeInTheDocument();
        expect(screen.queryByText('Sin grupo de control')).not.toBeInTheDocument();
    });

    it('un borrador solo dice que lo es y ofrece revisarlo y activarlo (0.84.0)', async () => {
        mockHub([flow({ status: 'draft', has_published: false, month: null })]);
        render(wrap(<FlowsPage />));
        const row = (await screen.findByText('Carrito abandonado')).closest('li') as HTMLElement;
        expect(within(row).getByRole('link', { name: 'Revisar y activar «Carrito abandonado»' })).toHaveAttribute('href', '/w/ws_1/flujos/flw_1?activar=1');
        expect(within(row).getByText('Borrador')).toBeInTheDocument();
        expect(row).not.toHaveTextContent(/Nadie entró|actívala para que empiece|grupo de control/);
    });

    it('con todo en cero no muestra cifras: dice qué falta para que empiece (0.84.0)', async () => {
        mockHub([flow({ status: 'paused', month: null })]);
        const paused = render(wrap(<FlowsPage />));
        expect(await screen.findByTestId('flows-quiet')).toHaveTextContent('Ninguna está activa todavía');
        expect(screen.queryByText('Mensajes enviados')).not.toBeInTheDocument();
        paused.unmount();

        mockHub([flow({ month: null })]);
        render(wrap(<FlowsPage />));
        expect(await screen.findByTestId('flows-quiet')).toHaveTextContent('Nadie ha entrado este mes');
    });

    it('en el celular la biblioteca no ofrece empezar en blanco: los pasos se arman en una computadora (0.84.0)', async () => {
        const library = { data: [], meta: { vertical: null, whatsapp_connected: false, goals: [], business_type: 'store' } };
        const show = async (phone: boolean) => {
            mockHub([flow()]);
            const get = vi.mocked(api.get);
            const rest = get.getMockImplementation();
            get.mockImplementation((path: string, signal?: AbortSignal) => (path === '/api/w/ws_1/flows/library' ? Promise.resolve(library) : (rest as typeof api.get)(path, signal)));
            vi.stubGlobal('matchMedia', (query: string) => ({ matches: phone, media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
            const view = render(wrap(<FlowsPage />));
            await userEvent.setup().click(await screen.findByRole('tab', { name: 'Biblioteca' }));
            await screen.findByRole('searchbox', { name: 'Buscar en la biblioteca' });
            const offered = screen.queryByRole('button', { name: /Empezar en blanco/ }) !== null;
            view.unmount();
            return offered;
        };
        expect(await show(false)).toBe(true);
        expect(await show(true)).toBe(false);
        vi.unstubAllGlobals();
    });

    it('debajo de la lista, tres sugeridas con «Prender», en columnas', async () => {
        const get = mockHub([flow()]);
        render(wrap(<FlowsPage />));
        const strip = await screen.findByRole('region', {
            name: 'Estrategias sugeridas para Automatizaciones',
        });
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/sections/automations/strategies', expect.anything());
        expect(
            within(strip).getByRole('heading', {
                name: 'Automatizaciones que te ayudan',
            }),
        ).toBeInTheDocument();
        expect(within(strip).getAllByRole('listitem')).toHaveLength(3);
        expect(within(strip).getByText('Recuperar ventas')).toBeInTheDocument();
        expect(within(strip).getByText('Cuidar al cliente')).toBeInTheDocument();
        expect(within(strip).getAllByRole('button', { name: 'Prender' })).toHaveLength(3);
        expect(within(strip).getByRole('list').className).toContain('igr:md:grid-cols-3');
    });
    it('las cifras del mes se comparan con el mismo tramo del mes anterior (0.61.0)', async () => {
        mockHub([flow()], {
            revenue: '300000.00',
            orders: 3,
            conversions: 6,
            entered: 30,
            messages: 40,
            daily: Array.from({ length: 30 }, (_, i) => (i % 3 === 0 ? 2 : 0)),
            previous: { revenue: '200000.00', orders: 2, conversions: 0, entered: 20, messages: 10 },
        });
        render(wrap(<FlowsPage />));
        await screen.findByText('Carrito abandonado');
        // Ingresos +50 % y entraron +50 %; los logros no tienen con qué compararse (0 el mes pasado).
        expect(screen.getAllByText(/\+50\s?% vs\. mes pasado/)).toHaveLength(2);
        expect(screen.getByText('Entraron')).toBeInTheDocument();
    });

    it('filtra por estado, busca y dice cuando nada coincide (0.61.0)', async () => {
        const user = userEvent.setup();
        mockHub([
            flow({ id: 'f1', name: 'Carrito abandonado' }),
            flow({ id: 'f2', name: 'Segunda compra', status: 'paused' }),
            flow({ id: 'f3', name: 'Cumpleaños', status: 'draft' }),
            flow({ id: 'f4', name: 'Pago pendiente', status: 'active' }),
            flow({ id: 'f5', name: 'Reponer producto', status: 'active' }),
        ]);
        render(wrap(<FlowsPage />));
        await screen.findByText('Segunda compra');
        const filters = screen.getByRole('group', { name: 'Filtrar por estado' });
        await user.click(within(filters).getByRole('button', { name: /Pausadas/ }));
        expect(screen.getByText('Segunda compra')).toBeInTheDocument();
        expect(screen.queryByText('Carrito abandonado')).not.toBeInTheDocument();
        await user.click(within(filters).getByRole('button', { name: /Todas/ }));
        await user.type(screen.getByRole('searchbox', { name: 'Buscar automatización' }), 'cumpleanos');
        expect(screen.getByText('Cumpleaños')).toBeInTheDocument();
        expect(screen.queryByText('Pago pendiente')).not.toBeInTheDocument();
        await user.type(screen.getByRole('searchbox', { name: 'Buscar automatización' }), 'xyz');
        expect(screen.getByText('Ninguna automatización coincide con el filtro')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Quitar filtros' }));
        expect(screen.getByText('Pago pendiente')).toBeInTheDocument();
    });

    it('cada fila dice sus canales, sus pasos y ofrece pausar desde «Más» (0.61.0)', async () => {
        const user = userEvent.setup();
        mockHub([flow({ channels: ['whatsapp', 'email'], steps: 5 })]);
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        render(wrap(<FlowsPage />));
        await screen.findByText('Carrito abandonado');
        expect(screen.getByText('5 pasos')).toBeInTheDocument();
        expect(screen.getByRole('img', { name: 'WhatsApp' })).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Más acciones de «Carrito abandonado»' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Pausar' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/flw_1/pause');
    });
});

describe('duplicar y recuperar (0.81.0)', () => {
    it('«Duplicar» desde «Más» crea la copia', async () => {
        const user = userEvent.setup();
        mockHub([flow()]);
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'flw_9' });
        render(wrap(<FlowsPage />));
        await user.click(await screen.findByRole('button', { name: 'Más acciones de «Carrito abandonado»' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Duplicar' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/flw_1/duplicate');
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toContain('Copia creada, apagada'));
    });

    it('las archivadas se ven y se recuperan, también si no queda ninguna en la lista', async () => {
        const user = userEvent.setup();
        mockHub([], {}, [flow({ id: 'flw_5', name: 'Cumpleaños', status: 'archived' })]);
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'flw_5' });
        render(wrap(<FlowsPage />));
        await user.click(await screen.findByRole('button', { name: 'Verlas' }));
        const dialog = await screen.findByRole('dialog', { name: 'Automatizaciones archivadas' });
        expect(await within(dialog).findByText('Cumpleaños')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Recuperar' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/flw_5/unarchive');
    });

    it('quien solo ve no puede duplicar ni recuperar', async () => {
        const user = userEvent.setup();
        mockHub([flow()], {}, [flow({ id: 'flw_5', name: 'Cumpleaños', status: 'archived' })]);
        render(wrap(<FlowsPage />, ['viewWorkspace', 'viewDashboards']));
        await user.click(await screen.findByRole('button', { name: 'Más acciones de «Carrito abandonado»' }));
        expect(screen.queryByRole('menuitem', { name: 'Duplicar' })).toBeNull();
        await user.keyboard('{Escape}');
        await user.click(screen.getByRole('button', { name: 'Verlas' }));
        const dialog = await screen.findByRole('dialog', { name: 'Automatizaciones archivadas' });
        await within(dialog).findByText('Cumpleaños');
        expect(within(dialog).queryByRole('button', { name: 'Recuperar' })).toBeNull();
    });
});
