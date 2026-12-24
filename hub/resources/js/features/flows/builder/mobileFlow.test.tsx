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
import { QUICK_HOLDOUT_PCT } from '../FlowsPage';
import type { FlowAnalytics, FlowDetail, FlowOptions } from '../types';
import { MobileFlowView } from './MobileFlowView';

/*
 * Automatizaciones en el celular (0.34.0, revisión de módulos M12): pausar o activar, ver los resultados y medir con grupo
 * de control en un toque; los pasos siguen en solo lectura.
 */

const OWNER: Ability[] = ['viewWorkspace', 'viewDashboards', 'manageMarketing'];
const VIEWER: Ability[] = ['viewWorkspace', 'viewDashboards'];

const options: FlowOptions = {
    nodes: [],
    events: ['cart.abandoned', 'order.paid'],
    templates: [],
    segments: [],
    flows: [],
    date_attributes: [],
    threshold_metrics: [],
};

function flowOf(over: Partial<FlowDetail> = {}): FlowDetail {
    return {
        id: 'flw_1',
        name: 'Carrito abandonado',
        description: null,
        status: 'active',
        template_key: null,
        trigger: { type: 'event', event: 'cart.abandoned', filters: [] },
        goal: { event: 'order.paid' },
        holdout_pct: 0,
        has_published: true,
        activated_at: '2026-11-01T10:00:00Z',
        waiting: null,
        updated_at: '2026-11-01T10:00:00Z',
        stats: { entered: 0, live: 0, converted: 0 },
        reentry_policy: 'once',
        exclusions: [],
        graph: { nodes: [{ id: 'trigger', type: 'trigger', config: {} }], edges: [] },
        has_draft: false,
        draft_version: null,
        current_version: { id: 'fv_1', version: 2, published_at: '2026-11-01T10:00:00Z' },
        versions: [],
        issues: {},
        webhook: null,
        webhook_secret: null,
        ...over,
    } as FlowDetail;
}

function analyticsOf(over: Partial<FlowAnalytics> = {}): FlowAnalytics {
    const group: FlowAnalytics['holdout'] = {
        entered: 0,
        live: 0,
        converted: 0,
        finished: 0,
        filtered: 0,
        rate: null,
        revenue: '0',
        revenue_per_contact: null,
    };
    return {
        summary: {
            entered: 1240,
            live: 30,
            converted: 96,
            conversion_rate: 0.0774,
            goal_revenue: '4800000',
            attributed_orders: 40,
            attributed_revenue: '3200000',
            replied: 84,
            chat_sales: { orders: 12, revenue: '960000' },
            window_days: 5,
            cost: null,
            cost_usd: 0,
            roi: null,
            cost_per_sale: null,
        },
        cost_meta: { currency: 'COP', estimated: true, fx: { rate: null, date: null, source: null, manual: false, stale: false }, attribution_url: null },
        treatment: group,
        holdout: group,
        uplift: { available: false, reason: 'no_holdout' },
        nodes: {},
        ...over,
    };
}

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
    const me = { user: { id: 'usr_1', name: 'Dueña', email: 'duena@cafe.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false };
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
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

/** Los resultados y lo demás que pide la pantalla: nadie por entrar y ninguna mejora esta semana. */
const server = (results: Partial<FlowAnalytics> = {}) =>
    vi
        .spyOn(api, 'get')
        .mockImplementation((path: string) =>
            Promise.resolve(path.endsWith('/suggestion') ? { suggestion: null, notes: [] } : path.endsWith('/entry') ? { waiting: null, threshold: null } : analyticsOf(results)),
        );

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('automatización en el celular', () => {
    it('una activa se pausa desde el celular y lo dice', async () => {
        const flow = flowOf();
        server();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...flow, status: 'paused' });
        render(wrap(<MobileFlowView flow={flow} options={options} />));

        const status = screen.getByRole('region', { name: 'Estado de la automatización' });
        expect(within(status).getByTestId('mobile-status-help')).toHaveTextContent('no entra nadie nuevo');
        await userEvent.click(within(status).getByRole('button', { name: 'Pausar' }));

        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/flw_1/pause'));
        await waitFor(() =>
            expect(useToasts.getState().toasts.map((x) => x.title)).toContain('Automatización pausada: cada persona queda en el paso donde iba'),
        );
    });

    it('una pausada se activa; un borrador listo se revisa y se activa con la misma hoja (0.84.0, U6)', async () => {
        server();
        const post = vi.spyOn(api, 'post').mockResolvedValue(flowOf());
        const { unmount } = render(wrap(<MobileFlowView flow={flowOf({ status: 'paused' })} options={options} />));
        await userEvent.click(screen.getByRole('button', { name: 'Activar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/flw_1/activate'));
        unmount();

        const draft = flowOf({ status: 'draft', current_version: null, has_published: false, has_draft: true, issues: {}, revision: 'r1' });
        server();
        post.mockResolvedValue({ ...draft, status: 'active', activated: true });
        render(wrap(<MobileFlowView flow={draft} options={options} />));
        await userEvent.click(screen.getByRole('button', { name: 'Revisar y activar' }));
        const sheet = await screen.findByRole('dialog');
        expect(within(sheet).getByRole('heading', { name: 'Qué va a salir' })).toBeInTheDocument();
        const confirm = within(sheet).getByRole('button', { name: 'Publicar y activar' });
        await waitFor(() => expect(confirm).toBeEnabled());
        await userEvent.click(confirm);
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/flows/flw_1/publish', { activate: true, base_revision: 'r1' }));
        await waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toContain('Automatización activa'));
    });

    it('un borrador al que le falta algo dice cuánto, sin botón; y no repite que se edita en otra parte (0.84.0)', () => {
        server();
        const issues = { wa: ['Elige el mensaje de WhatsApp.'], mail: ['Elige una plantilla de correo para este envío.'] };
        render(wrap(<MobileFlowView flow={flowOf({ status: 'draft', current_version: null, has_published: false, has_draft: true, issues })} options={options} />));
        expect(screen.getByTestId('mobile-status-help')).toHaveTextContent('Le faltan 2 cosas para poder activarla');
        expect(screen.queryByRole('button', { name: /activar/i })).not.toBeInTheDocument();
        expect(screen.getAllByText(/en una computadora/)).toHaveLength(1);
    });

    it('la que espera a Meta no se activa a mano: dice que se activa sola', () => {
        server();
        render(wrap(<MobileFlowView flow={flowOf({ status: 'draft', waiting: { since: '2026-11-01T10:00:00Z', reason: null } })} options={options} />));
        expect(screen.queryByRole('button', { name: 'Activar' })).not.toBeInTheDocument();
        expect(screen.getByTestId('mobile-status-help')).toHaveTextContent('Se activa sola cuando los apruebe');
        expect(screen.getByRole('button', { name: 'No activarla todavía' })).toBeInTheDocument();
    });

    it('muestra los resultados del periodo y cambia de periodo', async () => {
        const get = server();
        render(wrap(<MobileFlowView flow={flowOf()} options={options} />));

        expect(await screen.findByTestId('mobile-entered')).toHaveTextContent('1.240');
        expect(screen.getByTestId('mobile-converted')).toHaveTextContent('96');
        expect(screen.getByTestId('mobile-revenue')).toHaveTextContent('3.200.000');
        expect(screen.getByTestId('mobile-replied')).toHaveTextContent('84');
        expect(screen.getByText(/12 ventas en el chat/)).toBeInTheDocument();
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/flows/flw_1/analytics?days=30', expect.anything());

        await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Periodo' }), '90');
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/w/ws_1/flows/flw_1/analytics?days=90', expect.anything()));
    });

    it('la que no le escribe a nadie dice a cuántos les tocó, sin ventas en cero ni grupo de control (0.93.0)', async () => {
        const watch: FlowDetail['trigger'] = { type: 'watch', moment: 'chat_unanswered', for: { value: 30, unit: 'minutes' }, business_hours: true, settings: {} };
        const inside = (type: string, over: Partial<FlowDetail> = {}) =>
            flowOf({ trigger: watch, goal: null, graph: { nodes: [{ id: 'trigger', type: 'trigger', config: {} }, { id: 'a', type, config: {} }], edges: [{ from: 'trigger', to: 'a' }] }, ...over });
        const zero = { ...analyticsOf().summary, entered: 12, not_needed: 0, converted: 0, conversion_rate: 0, replied: 0, chat_sales: { orders: 0, revenue: '0' }, attributed_revenue: '0' };
        server({ summary: zero });
        const { unmount } = render(wrap(<MobileFlowView flow={inside('assign_agent')} options={options} />));
        expect(await screen.findByTestId('mobile-entered')).toHaveTextContent('12');
        const strip = screen.getByLabelText('Resultados', { selector: 'dl' });
        expect(strip).toHaveTextContent('Ya no hacía falta0');
        for (const id of ['mobile-converted', 'mobile-revenue', 'mobile-replied', 'mobile-control']) expect(screen.queryByTestId(id)).not.toBeInTheDocument();
        unmount();

        // Si le escribe a alguien, o si antes logró algo, se ve todo.
        const again = render(wrap(<MobileFlowView flow={inside('send_whatsapp')} options={options} />));
        expect(await screen.findByTestId('mobile-converted')).toBeInTheDocument();
        expect(screen.getByTestId('mobile-control')).toBeInTheDocument();
        again.unmount();
        server({ summary: { ...zero, converted: 2 } });
        render(wrap(<MobileFlowView flow={inside('assign_agent')} options={options} />));
        expect(await screen.findByTestId('mobile-converted')).toHaveTextContent('2');
    });

    it('sin grupo de control, «Medir con grupo de control» lo prende en un toque', async () => {
        server();
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(flowOf({ holdout_pct: QUICK_HOLDOUT_PCT }));
        render(wrap(<MobileFlowView flow={flowOf()} options={options} />));

        const control = await screen.findByTestId('mobile-control');
        expect(control).toHaveTextContent('Sin grupo de control');
        await userEvent.click(within(control).getByRole('button', { name: 'Medir con grupo de control' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/flows/flw_1', { holdout_pct: QUICK_HOLDOUT_PCT }));
    });

    it('con grupo de control dice el incremento frente a quienes no recibieron mensajes', async () => {
        server({ uplift: { available: true, difference: 0.042, ci_low: 0.01, ci_high: 0.074, significant: true, treatment_n: 900, holdout_n: 100 } });
        render(wrap(<MobileFlowView flow={flowOf({ holdout_pct: 10 })} options={options} />));
        const control = await screen.findByTestId('mobile-control');
        expect(control).toHaveTextContent('+4,2 puntos');
        expect(control).toHaveTextContent('Significativo');
        expect(within(control).queryByRole('button')).not.toBeInTheDocument();
    });

    it('quien solo ve no tiene botones para pausar ni para medir', async () => {
        server();
        render(wrap(<MobileFlowView flow={flowOf()} options={options} />, VIEWER));
        expect(await screen.findByTestId('mobile-entered')).toBeInTheDocument();
        expect(screen.queryByRole('region', { name: 'Estado de la automatización' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Pausar' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Medir con grupo de control' })).not.toBeInTheDocument();
    });
});
