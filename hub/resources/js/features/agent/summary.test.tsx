import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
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

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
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
        expect(screen.queryByText('Hoy')).not.toBeInTheDocument();
    });

    it('después, lo de hoy: atendiendo, esperando y vendido, y cada cifra abre la bandeja con su filtro', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(today());
        render(wrap(<TodayOrIntro intro={<AgentIntro store />} />));
        expect(await screen.findByText('Hoy')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Chats que atendió la IA/ })).toHaveAttribute('href', '/w/ws_1/bandeja?vista=ia');
        expect(screen.getByRole('link', { name: /Esperan a una persona/ })).toHaveAttribute('href', '/w/ws_1/bandeja?vista=por-atender');
        const sold = screen.getByRole('link', { name: /Vendido · 2 pedidos/ });
        expect(sold).toHaveAttribute('href', '/w/ws_1/bandeja?tab=metricas');
        expect(sold).toHaveTextContent('185.000');
        expect(screen.queryByText(/Consulta precios y stock en vivo/)).not.toBeInTheDocument();
    });
});

describe('«Resumen»: lo general y el desempeño con un solo periodo', () => {
    it('cada cifra se compara con el periodo anterior y los chats y las ventas abren la bandeja', async () => {
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/agent/performance') ? performance() : {}));
        const onGo = vi.fn();
        render(wrap(<SummarySection params={new URLSearchParams()} onGo={onGo} />));
        expect(await screen.findByText('20 % más que los 30 días anteriores')).toBeInTheDocument();
        expect(screen.getByText('Igual que los 30 días anteriores')).toBeInTheDocument();
        expect(screen.getByText('Nuevo: nada en los 30 días anteriores')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Chats atendidos/ })).toHaveAttribute('href', '/w/ws_1/bandeja?vista=ia&estado=todos');
        // El periodo es uno solo para las dos partes; el desempeño es una parte del resumen.
        await userEvent.setup().click(screen.getByRole('radio', { name: /7 días/ }));
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/agent/performance?days=7', expect.anything());
        await userEvent.setup().click(screen.getByRole('button', { name: /Desempeño/ }));
        expect(onGo).toHaveBeenCalledWith('resumen', 'desempeno');
    });
});
