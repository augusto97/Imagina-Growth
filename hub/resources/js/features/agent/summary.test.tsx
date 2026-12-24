import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { ReviewCounts } from './logic';
import { AgentIntro, SummarySection, TodayOrIntro } from './Summary';
import type { AgentPerformance, AgentToday } from './types';

/* El resumen del estudio (0.32.0, C5): lo de hoy, el texto de venta solo la primera vez y cifras que abren sus chats y se comparan. */

const workspace = {
    id: 'ws_1',
    name: 'Pinturas La 14',
    slug: 'pinturas',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: true, services: false },
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: ReactNode, abilities: readonly string[] = workspace.abilities) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: { ...workspace, abilities: [...abilities] } as Workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function today(patch: Partial<AgentToday> = {}): AgentToday {
    return { since: '2026-12-11T00:00:00-05:00', attending: 7, waiting: 2, sold: { revenue: '185000.00', orders: 2, currency: 'COP' }, first_time: false, ...patch };
}

function performance(patch: Partial<AgentPerformance> = {}): AgentPerformance {
    return {
        days: 30,
        conversations: 12,
        resolved_alone: 9,
        resolved_rate: 0.75,
        handoffs: 3,
        handoff_reasons: [],
        replies: 40,
        suggestions: 0,
        failed: 0,
        follow_ups: 0,
        sales: { orders: 3, revenue: '300000.00', currency: 'COP' },
        avg_latency_ms: 1800,
        cost_usd: 0.5,
        flagged: 0,
        reviews: { ok: 0, wrong: 0, needs_fix: 0 },
        gaps_open: 0,
        daily: [],
        previous: { conversations: 10, resolved_alone: 9, resolved_rate: 0.9, handoffs: 1, sales: { orders: 1, revenue: '0.00' } },
        ...patch,
    };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Lo de hoy» y el texto de venta', () => {
    it('la primera vez (nunca se ha prendido o no sabe nada) muestra qué hace el agente, no las cifras', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(today({ first_time: true }));
        render(wrap(<TodayOrIntro intro={<AgentIntro store />} />));
        expect(await screen.findByText(/Consulta precios y stock en vivo/)).toBeInTheDocument();
        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });

    it('después, lo de hoy: atendiendo, esperando y vendido, y cada cifra abre la bandeja con su filtro', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(today());
        render(wrap(<TodayOrIntro intro={<AgentIntro store />} />));
        expect(await screen.findByRole('link', { name: 'Chats que atendió hoy: 7' })).toHaveAttribute('href', '/w/ws_1/bandeja?vista=ia');
        expect(screen.getByRole('link', { name: 'Esperan a una persona: 2' })).toHaveAttribute('href', '/w/ws_1/bandeja?vista=por-atender');
        const sold = screen.getByRole('link', { name: /Vendido hoy · 2 pedidos/ });
        expect(sold).toHaveAttribute('href', '/w/ws_1/bandeja?tab=metricas');
        expect(sold).toHaveTextContent('185.000');
        expect(screen.queryByText(/Consulta precios y stock en vivo/)).not.toBeInTheDocument();
    });
});

describe('«Resumen»: lo general y el desempeño con un solo periodo', () => {
    const only = (perf: Partial<AgentPerformance>) =>
        vi
            .spyOn(api, 'get')
            .mockImplementation((path: string) => Promise.resolve(path.includes('/agent/performance') ? performance(perf) : path.endsWith('/agent/frictions') ? { days: 30, data: [], results: [] } : {}));
    const none: ReviewCounts = { preguntas: 0, orden: 0, reglas: 0, vacios: 0 };

    it('cada cifra se compara con el periodo anterior (un porcentaje, en puntos) y los chats y las ventas abren la bandeja', async () => {
        const get = only({});
        const onGo = vi.fn();
        render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} />));
        const chats = await screen.findByRole('link', { name: /Chats atendidos/ });
        expect(chats).toHaveAttribute('href', '/w/ws_1/bandeja?vista=ia&estado=todos');
        expect(chats).toHaveTextContent(/\+20\s?%vs\. anterior/);
        // De 90 % a 75 %: baja 15 puntos. Antes comparaba los 9 chats de ahora con los 9 de antes y decía «Igual».
        expect(screen.getByText('−15 puntos')).toBeInTheDocument();
        // Sin ventas en el periodo anterior no hay con qué comparar: lo que cuenta es de cuántos pedidos salió.
        const sales = screen.getByRole('link', { name: /Ventas que cerró la IA/ });
        expect(sales).toHaveTextContent('3 pedidos');
        expect(screen.queryByText(/Nuevo: nada en/)).not.toBeInTheDocument();
        // Lo que cuesta la IA está en «Consumo», no debajo del tiempo de respuesta.
        expect(screen.queryByText(/Costo de la IA/)).not.toBeInTheDocument();
        // El periodo es uno solo para las dos partes; el desempeño es una parte del resumen.
        await userEvent.setup().click(screen.getByRole('radio', { name: /7 días/ }));
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/agent/performance?days=7', expect.anything());
        await userEvent.setup().click(screen.getByRole('button', { name: /Desempeño/ }));
        expect(onGo).toHaveBeenCalledWith('resumen', 'desempeno');
    });

    it('una acción con fallas va primero y lleva a las acciones (0.87.0)', async () => {
        const onGo = vi.fn();
        only({ actions_failing: 1, flagged: 2 });
        render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} review={none} />));
        const row = await screen.findByRole('button', { name: /1 acción con fallas en tu sistema/ });
        expect(row.closest('li')?.previousElementSibling).toBeNull();
        await userEvent.setup().click(row);
        expect(onGo).toHaveBeenCalledWith('atiende', 'acciones');
    });

    it('«Para que responda mejor» lista solo lo que tiene algo; sin nada, dice que todo está al día', async () => {
        only({ gaps_open: 0, flagged: 0, follow_ups: 0, learning: { active: 4, pending: 0, learned: 0, questions: 0 } });
        const { unmount } = render(wrap(<SummarySection params={new URLSearchParams()} onGo={vi.fn()} review={none} />));
        expect(await screen.findByText('Todo está al día.')).toBeInTheDocument();
        expect(screen.queryByText(/^0 |Aprendió 0/)).not.toBeInTheDocument();
        unmount();

        const onGo = vi.fn();
        only({ flagged: 2 });
        render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} review={{ ...none, preguntas: 1 }} />));
        await userEvent.setup().click(await screen.findByRole('button', { name: /Tu agente tiene 1 pregunta para ti/ }));
        expect(onGo).toHaveBeenCalledWith('revisar', 'preguntas');
        expect(screen.getByRole('button', { name: /2 respuestas marcadas para revisar/ })).toBeInTheDocument();
        expect(screen.queryByText(/pregunta(s)? que no supo responder/)).not.toBeInTheDocument();
        expect(screen.queryByText(/con fallas/)).not.toBeInTheDocument();
        expect(screen.queryByText('Todo está al día.')).not.toBeInTheDocument();
    });

    it('los chats que terminaron en un caso van aparte y se abren; sin permiso para ver los de todos, queda la cifra (0.94.0)', async () => {
        const rows = [{ id: 'cnv_9', name: 'Luz Marina', channel: 'whatsapp', status: 'open', handoff: false, at: '2026-12-10T15:00:00Z', waiting_since: null }];
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(
                path.includes('/home/detail')
                    ? { metric: 'ended_in_case', period: 'last30', from: '2026-11-11T00:00:00Z', currency: 'COP', total: 1, kind: 'conversations', rows }
                    : path.includes('/agent/performance')
                      ? performance({ ended_in_case: 1, resolved_rate: 0.8182, previous: undefined })
                      : { days: 30, data: [], results: [] },
            ),
        );
        const text = '1 chat terminó en un caso: no cuenta como resuelto ni en contra de tu agente';
        const first = render(wrap(<SummarySection params={new URLSearchParams()} onGo={vi.fn()} review={none} />, [...workspace.abilities, 'viewDashboards']));
        // 9 de los 11 que no terminaron en un caso.
        expect(await screen.findByText('9 de 11 chats')).toBeInTheDocument();
        await userEvent.setup().click(screen.getByRole('button', { name: new RegExp(text) }));
        const sheet = await screen.findByRole('dialog', { name: 'Chats que terminaron en un caso' });
        expect(within(sheet).getByText(/Últimos 30 días/)).toBeInTheDocument();
        expect(await within(sheet).findByRole('link', { name: /Luz Marina/ })).toHaveAttribute('href', expect.stringContaining('/w/ws_1/bandeja/cnv_9'));
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/home/detail?metric=ended_in_case&period=last30', expect.anything());
        first.unmount();

        render(wrap(<SummarySection params={new URLSearchParams()} onGo={vi.fn()} review={none} />));
        expect(await screen.findByText(text)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: new RegExp(text) })).not.toBeInTheDocument();
    });

    it('por qué pasó chats: con un solo motivo basta una frase, con varios salen contados y sin traspasos no sale', async () => {
        only({ handoffs: 3, handoff_reasons: [{ reason: 'asked_for_person', count: 3 }] });
        const first = render(wrap(<SummarySection params={new URLSearchParams()} onGo={vi.fn()} review={none} />));
        expect(await screen.findByText('Los 3 chats que pasó fueron por lo mismo: pidió una persona.')).toBeInTheDocument();
        first.unmount();

        only({
            handoffs: 4,
            handoff_reasons: [
                { reason: 'review_timeout', count: 2 },
                { reason: 'agent_loop', count: 1 },
                { reason: 'motivo_nuevo', count: 1 },
            ],
        });
        const second = render(wrap(<SummarySection params={new URLSearchParams()} onGo={vi.fn()} review={none} />));
        const list = within(await screen.findByRole('list', { name: 'Por qué pasó chats a tu equipo' }));
        expect(list.getAllByRole('listitem').map((li) => li.textContent)).toEqual(['Nadie aprobó a tiempo una respuesta2', 'Dos agentes se lo pasaban entre ellos1', 'Otro motivo1']);
        second.unmount();

        // Sin un motivo que se pueda nombrar, la tarjeta no dice nada que no diga «Resueltos sin tu equipo».
        only({ handoffs: 1, handoff_reasons: [{ reason: 'motivo_nuevo', count: 1 }] });
        render(wrap(<SummarySection params={new URLSearchParams()} onGo={vi.fn()} review={none} />));
        expect(await screen.findByText('Para que responda mejor')).toBeInTheDocument();
        expect(screen.queryByText('Por qué pasó chats a tu equipo')).not.toBeInTheDocument();
    });

    it('lo que le preguntó al equipo (0.87.0): cuántas, cuántas contestaron, en cuánto y qué chats no tuvo que pasar', async () => {
        only({ team_questions: { asked: 12, answered: 10, median_minutes: 4.5, kept: 8 } });
        const onGo = vi.fn();
        const some = render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} review={none} />));
        const card = within(await screen.findByRole('region', { name: 'Lo que le preguntó a tu equipo' }));
        expect(card.getAllByRole('term').map((dt) => dt.textContent)).toEqual(['Preguntas', 'Contestadas', 'Tiempo en contestar', 'Chats que no tuvo que pasarte']);
        expect(card.getAllByRole('definition').map((dd) => dd.textContent)).toEqual(['12', '10', '5 min', '8']);
        await userEvent.setup().click(card.getByRole('button', { name: 'Configurar' }));
        expect(onGo).toHaveBeenCalledWith('atiende', 'avisos');
        some.unmount();

        // Sin contestar ninguna no hay tiempo que decir; sin preguntas, la tarjeta no sale.
        only({ team_questions: { asked: 2, answered: 0, median_minutes: null, kept: 0 } });
        const open = render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} review={none} />));
        expect((await screen.findAllByRole('definition')).map((dd) => dd.textContent)).toEqual(expect.arrayContaining(['2', '0', '—', '0']));
        open.unmount();
        only({ team_questions: { asked: 0, answered: 0, median_minutes: null, kept: 0 } });
        render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} review={none} />));
        expect(await screen.findByText('Para que responda mejor')).toBeInTheDocument();
        expect(screen.queryByText('Lo que le preguntó a tu equipo')).not.toBeInTheDocument();
    });

    it('sin chats en el periodo no pinta cifras en cero: dice qué verás aquí y cómo empezar', async () => {
        only({ conversations: 0, resolved_alone: 0, resolved_rate: null, handoffs: 0, replies: 0, sales: { orders: 0, revenue: '0.00', currency: 'COP' } });
        const onGo = vi.fn();
        render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} review={none} />));
        await userEvent.setup().click(await screen.findByRole('button', { name: 'Probar el agente' }));
        expect(onGo).toHaveBeenCalledWith('probar');
        expect(screen.queryByText('Chats atendidos')).not.toBeInTheDocument();
        expect(screen.queryByText('Todo está al día.')).not.toBeInTheDocument();
    });

    it('el seguimiento se ofrece solo a quien administra y con la IA lista', async () => {
        const waiting = { follow_ups: 5, follow_up: { enabled: false, waiting: 2, results: null } } as Partial<AgentPerformance>;
        const onGo = vi.fn();
        only(waiting);
        const owner = render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} review={none} aiReady />));
        await userEvent.setup().click(await screen.findByRole('button', { name: 'Prender el seguimiento' }));
        expect(onGo).toHaveBeenCalledWith('atiende', 'seguimiento');
        expect(screen.getByRole('button', { name: /5 seguimientos enviados/ })).toBeInTheDocument();
        owner.unmount();

        // Sin IA no hay quien escriba esos mensajes: arriba ya dice qué falta.
        const noAi = render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} review={none} aiReady={false} />));
        expect(await screen.findByText('Para que responda mejor')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Prender el seguimiento' })).not.toBeInTheDocument();
        noAi.unmount();

        // Quien solo atiende no puede abrir esos ajustes: antes veía el botón y no hacía nada.
        render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} aiReady />, ['viewWorkspace', 'useInbox']));
        expect(await screen.findByText(/5 seguimientos enviados/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /seguimiento/ })).not.toBeInTheDocument();
    });
});
