import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { sectionSuggestions } from './api';
import { StrategyPendingSteps } from './PendingSteps';
import { SectionStrategies } from './SectionStrategies';
import type { PendingStep, SectionSlot, SectionStrategiesResponse, SectionStrategy, StrategyKey } from './types';

/*
 * Las estrategias dentro de las pantallas (0.20.0, docs/diseno/enfoque-v3.md §2.2 y §2.3): la franja de sugeridas de
 * Conversaciones y Clientes, y el paso pendiente arriba de cada herramienta.
 */

function workspaceWith(abilities: Ability[]): Workspace {
    return {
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
    } as unknown as Workspace;
}

const OWNER: Ability[] = ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'manageSites'];

function suggestion(key: StrategyKey, slot: SectionSlot, patch: Partial<SectionStrategy> = {}): SectionStrategy {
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
        name: key === 'payment_pending' ? 'Cobra los pagos pendientes' : 'Recompra a tiempo',
        promise: 'Recuerda a tiempo lo que se quedó a medias.',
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
        ...patch,
    };
}

function step(patch: Partial<PendingStep> = {}): PendingStep {
    return {
        strategy: 'abandoned_cart',
        name: 'Recupera carritos abandonados',
        kind: 'requirement',
        code: 'wa_templates',
        title: 'Mientras Meta aprueba las plantillas, los mensajes salen por correo.',
        action: 'Ver plantillas',
        to: 'canales/plantillas-whatsapp',
        tone: 'info',
        ...patch,
    };
}

function wrap(node: ReactNode, abilities: Ability[] = OWNER) {
    const workspace = workspaceWith(abilities);
    const me = { user: { id: 'usr_1', name: 'Dueña', email: 'duena@cafe.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false };
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me } as never}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** El hub de mentira: la lista de la sección responde lo que haya en `hub.data`; el detalle de una estrategia se queda cargando. */
function mockSection(data: SectionStrategy[]) {
    const hub = { data };
    const get = vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const body: SectionStrategiesResponse = { section: 'conversations', currency: 'COP', data: hub.data };
        return path.endsWith('/sections/conversations/strategies') ? Promise.resolve(body) : new Promise(() => undefined);
    });
    return Object.assign(get, { hub });
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('estrategias sugeridas por sección (§2.2)', () => {
    it('muestra hasta 2, solo las que la persona puede activar y nunca la que ya propone «Empieza por aquí»', () => {
        const items = [
            suggestion('service_lead', 'follow_up'),
            suggestion('payment_pending', 'collect', { abilities: ['manageMarketing', 'manageServices'] }),
            suggestion('replenishment', 'buy_again'),
            suggestion('winback', 'win_back'),
        ];
        expect(sectionSuggestions(items, OWNER, null).map((s) => s.key)).toEqual(['service_lead', 'replenishment']);
        expect(sectionSuggestions(items, [...OWNER, 'manageServices'], 'estrategias/service_lead').map((s) => s.key)).toEqual(['payment_pending', 'replenishment']);
        expect(sectionSuggestions([], OWNER, null)).toEqual([]);
    });

    it('una franja discreta con lo que hay en juego; «Activar» abre la hoja de la estrategia', async () => {
        const user = userEvent.setup();
        const get = mockSection([
            suggestion('payment_pending', 'collect', {
                potential: { kind: 'pending_payments', count: 12, value: '1800000', estimated: '540000', rate: 0.3, rate_key: null, window_days: 30, summary: 'Hay 12 pedidos sin pagar por $1.800.000.' },
            }),
        ]);
        render(wrap(<SectionStrategies section="conversations" sectionName="Conversaciones" nextTo={null} />));

        const strip = await screen.findByRole('region', { name: 'Estrategias sugeridas para Conversaciones' });
        expect(within(strip).getByRole('heading', { name: 'Cobra los pagos pendientes' })).toBeInTheDocument();
        expect(within(strip).getByText('Cobrar lo pendiente')).toBeInTheDocument();
        expect(within(strip).getByText('Hay 12 pedidos sin pagar por $1.800.000.')).toBeInTheDocument();
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/sections/conversations/strategies', expect.anything());

        await user.click(within(strip).getByRole('button', { name: 'Activar' }));
        expect(await screen.findByRole('dialog')).toHaveTextContent('Cobra los pagos pendientes');
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/strategies/payment_pending', expect.anything());
    });

    it('«Ahora no» la quita, lo guarda en el hub y «Deshacer» la devuelve', async () => {
        const user = userEvent.setup();
        const { hub } = mockSection([suggestion('payment_pending', 'collect')]);
        // Como el hub: lo descartado deja de llegar y «Deshacer» lo devuelve.
        const post = vi.spyOn(api, 'post').mockImplementation(() => {
            hub.data = [];
            return Promise.resolve({ until: '2026-12-20T15:00:00Z' });
        });
        const del = vi.spyOn(api, 'delete').mockImplementation(() => {
            hub.data = [suggestion('payment_pending', 'collect')];
            return Promise.resolve({});
        });
        render(wrap(<SectionStrategies section="conversations" sectionName="Conversaciones" nextTo={null} />));

        await user.click(await screen.findByRole('button', { name: 'Ahora no: Cobra los pagos pendientes' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/sections/conversations/strategies/payment_pending/dismiss');
        await waitFor(() => expect(screen.queryByRole('heading', { name: 'Cobra los pagos pendientes' })).not.toBeInTheDocument());

        const notice = useToasts.getState().toasts.at(-1);
        expect(notice?.title).toBe('Listo, no te la mostramos en 30 días');
        expect(notice?.action?.label).toBe('Deshacer');
        notice?.action?.onClick();
        await waitFor(() => expect(del).toHaveBeenCalledWith('/api/w/ws_1/sections/conversations/strategies/payment_pending/dismiss'));
        expect(await screen.findByRole('heading', { name: 'Cobra los pagos pendientes' })).toBeInTheDocument();
    });

    it('no pinta nada sin sugeridas, si solo queda la de «Empieza por aquí» o sin permiso de estrategias', async () => {
        const get = mockSection([]);
        const empty = render(wrap(<SectionStrategies section="conversations" sectionName="Conversaciones" nextTo={null} />));
        await waitFor(() => expect(get).toHaveBeenCalled());
        expect(empty.container).toBeEmptyDOMElement();
        empty.unmount();

        get.mockClear();
        mockSection([suggestion('payment_pending', 'collect')]);
        const same = render(wrap(<SectionStrategies section="conversations" sectionName="Conversaciones" nextTo="estrategias/payment_pending" />));
        await waitFor(() => expect(api.get).toHaveBeenCalled());
        expect(same.container).toBeEmptyDOMElement();
        same.unmount();

        const fetchSpy = mockSection([suggestion('payment_pending', 'collect')]);
        fetchSpy.mockClear();
        const agent = render(wrap(<SectionStrategies section="conversations" sectionName="Conversaciones" nextTo={null} />, ['viewWorkspace', 'useInbox']));
        expect(agent.container).toBeEmptyDOMElement();
        expect(fetchSpy).not.toHaveBeenCalled();
    });
});

describe('el paso pendiente dentro de la herramienta (§2.3)', () => {
    it('una línea por estrategia con el botón que lo resuelve', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ screen: 'flows', data: [step({ tone: 'warning', kind: 'problem', code: 'channel_down', title: 'El correo está desconectado.', action: 'Revisar la conexión', to: 'canales' })] });
        render(wrap(<StrategyPendingSteps screen="flows" />));

        const box = await screen.findByRole('region', { name: 'Lo que falta en tus estrategias' });
        expect(box).toHaveTextContent('Recupera carritos abandonados: El correo está desconectado.');
        expect(within(box).getByRole('link', { name: 'Revisar la conexión' })).toHaveAttribute('href', '/w/ws_1/canales');
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/strategies/pending-steps?screen=flows', expect.anything());
    });

    it('muestra dos y deja ver el resto; sin arreglo directo, lleva a la estrategia', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({
            screen: 'flows',
            data: [step(), step({ strategy: 'winback', name: 'Recupera a quien se va', code: 'email' }), step({ strategy: 'birthday', name: 'Saluda en su cumpleaños', code: 'x', action: null, to: null })],
        });
        render(wrap(<StrategyPendingSteps screen="flows" />));

        const box = await screen.findByRole('region', { name: 'Lo que falta en tus estrategias' });
        expect(within(box).getAllByRole('listitem')).toHaveLength(2);
        expect(within(box).getAllByRole('link', { name: 'Ver plantillas' })[0]).toHaveAttribute('href', '/w/ws_1/canales/plantillas-whatsapp');
        await user.click(within(box).getByRole('button', { name: 'Ver 1 más' }));
        expect(within(box).getAllByRole('listitem')).toHaveLength(3);
        expect(within(box).getByRole('link', { name: 'Ver la estrategia' })).toHaveAttribute('href', '/w/ws_1/estrategias/birthday');
        expect(within(box).getByRole('button', { name: 'Ver menos' })).toBeInTheDocument();
    });

    it('no pinta nada si no falta nada ni pide datos sin permiso de ver estrategias', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ screen: 'loyalty', data: [] });
        const done = render(wrap(<StrategyPendingSteps screen="loyalty" />));
        await waitFor(() => expect(get).toHaveBeenCalled());
        expect(done.container).toBeEmptyDOMElement();
        done.unmount();

        get.mockClear();
        const agent = render(wrap(<StrategyPendingSteps screen="agent" />, ['viewWorkspace', 'useInbox', 'manageInbox']));
        expect(agent.container).toBeEmptyDOMElement();
        expect(get).not.toHaveBeenCalled();
    });
});
