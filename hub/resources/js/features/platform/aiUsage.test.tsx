import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AiUsageTab } from './AiUsageTab';
import {
    type PlatformAiClient,
    type PlatformAiUsage,
    accessNotice,
    budgetState,
    changeVsPrevious,
    clientCounts,
    filterClients,
    historyBars,
    marginState,
    pricesStale,
    withShare,
} from './ai-usage-api';

/* Plataforma → IA (0.71.0): lo que se le paga al proveedor de IA, lo de cada cliente y lo de las claves propias. */

const part = { requests: 0, tokens_in: 0, tokens_out: 0, cache_read: 0, cache_write: 0, cost_usd: 0 };

function client(patch: Partial<PlatformAiClient> = {}): PlatformAiClient {
    return {
        id: 'ws_a',
        name: 'Tienda Café',
        account: { id: 'acc_a', name: 'Imagina La Web' },
        plan: { name: 'Crecer', price_usd: 49 },
        platform_usd: 4,
        platform_requests: 120,
        projected_usd: 12.4,
        budget_usd: 20,
        pct: 20,
        plan_pct: 8,
        own_usd: 0,
        own_requests: 0,
        own_providers: [],
        ...patch,
    };
}

function usage(patch: Partial<PlatformAiUsage> = {}): PlatformAiUsage {
    return {
        month: '2026-12',
        months: ['2026-12', '2026-11'],
        current: true,
        days: { elapsed: 10, total: 31 },
        access: { enabled: true, billing: 'mixed', platform_pays: true, key_configured: true },
        bill: { ...part, provider: 'Anthropic (Claude)', spent_usd: 10, projected_usd: 31, previous_usd: 5, cop: 40000, projected_cop: 124000, requests: 80, tokens_in: 900000, tokens_out: 120000, cost_usd: 10 },
        models: [{ ...part, model: 'claude-haiku-5-5', requests: 80, cost_usd: 10 }],
        features: [
            { ...part, feature: 'sales_agent', requests: 60, cost_usd: 7 },
            { ...part, feature: 'copilot', requests: 20, cost_usd: 3 },
        ],
        by_day: [
            { date: '2026-12-02', cost_usd: 4 },
            { date: '2026-12-09', cost_usd: 6 },
        ],
        clients: {
            list: [
                client({ id: 'ws_b', name: 'Óptica Norte', account: { id: 'acc_b', name: 'Óptica Norte' }, platform_usd: 6, pct: 95, plan_pct: 60, own_usd: 2.5, own_requests: 30, own_providers: ['openai'] }),
                client(),
            ],
            total: 2,
        },
        own: {
            usd: 2.5,
            workspaces: 2,
            providers: [
                { provider: 'anthropic', label: 'Anthropic (Claude)', keys: 0, errors: 0, usd: 0, requests: 0 },
                { provider: 'openai', label: 'OpenAI', keys: 2, errors: 1, usd: 2.5, requests: 30 },
            ],
        },
        history: [
            { month: '2026-11', platform_usd: 5, own_usd: 0 },
            { month: '2026-12', platform_usd: 10, own_usd: 2.5 },
        ],
        prices: {
            claude: [{ model: 'claude-haiku-5-5', input: 1, output: 5, cache_read: 0.1, cache_write: 1.25, cache_write_1h: 2 }],
            list: { count: 320, synced_at: '2026-12-10T05:17:00Z', ok: true, error: null },
        },
        ...patch,
    };
}

function wrap(node: ReactNode) {
    const workspace = { id: 'ws_1', name: 'Plataforma', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: [] } as unknown as Workspace;
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={qc}>
            <MemoryRouter initialEntries={['/plataforma?pestana=ia']}>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1', is_platform_admin: true }, workspaces: [workspace] } } as never}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica de Plataforma → IA', () => {
    it('avisa si la IA de la plataforma está apagada, sin clave o si no paga nada', () => {
        expect(accessNotice({ enabled: true, billing: 'mixed', platform_pays: true, key_configured: true })).toBeNull();
        expect(accessNotice({ enabled: false, billing: 'mixed', platform_pays: false, key_configured: true })).toBe('off');
        expect(accessNotice({ enabled: true, billing: 'own', platform_pays: false, key_configured: false })).toBe('own_only');
        expect(accessNotice({ enabled: true, billing: 'platform', platform_pays: false, key_configured: false })).toBe('no_key');
    });

    it('compara con el mes pasado solo si hubo algo', () => {
        expect(changeVsPrevious(31, 5)).toBe(520);
        expect(changeVsPrevious(4, 8)).toBe(-50);
        expect(changeVsPrevious(4, 0)).toBeNull();
    });

    it('dice el tono del tope y del costo frente al plan', () => {
        expect(budgetState(null)).toBe('ok');
        expect(budgetState(79)).toBe('ok');
        expect(budgetState(80)).toBe('warning');
        expect(budgetState(100)).toBe('critical');
        expect(marginState(null)).toBe('ok');
        expect(marginState(24)).toBe('ok');
        expect(marginState(25)).toBe('warning');
        expect(marginState(50)).toBe('critical');
    });

    it('busca sin tildes por el negocio o la cuenta y filtra', () => {
        const list = usage().clients.list;
        expect(filterClients(list, 'optica', 'all').map((c) => c.id)).toEqual(['ws_b']);
        expect(filterClients(list, 'IMAGINA', 'all').map((c) => c.id)).toEqual(['ws_a']);
        expect(filterClients(list, '', 'budget').map((c) => c.id)).toEqual(['ws_b']);
        expect(filterClients(list, '', 'margin').map((c) => c.id)).toEqual(['ws_b']);
        expect(filterClients(list, '', 'own').map((c) => c.id)).toEqual(['ws_b']);
        expect(clientCounts(list)).toEqual({ all: 2, budget: 1, margin: 1, own: 1 });
    });

    it('calcula las partes y la historia del más nuevo al más viejo', () => {
        expect(withShare(usage().features).map((f) => f.share)).toEqual([0.7, 0.3]);
        expect(withShare([{ cost_usd: 0 }])[0]?.share).toBe(0);
        const rows = historyBars(usage().history);
        expect(rows.map((r) => r.month)).toEqual(['2026-12', '2026-11']);
        expect(rows[0]?.share).toBe(1);
        expect(rows[0]?.platformShare).toBe(0.8);
        expect(rows[1]?.share).toBe(0.4);
    });

    it('la lista de precios está vieja a los 3 días o si nunca se trajo', () => {
        const now = new Date('2026-12-10T12:00:00Z');
        expect(pricesStale(null, now)).toBe(true);
        expect(pricesStale('2026-12-09T05:00:00Z', now)).toBe(false);
        expect(pricesStale('2026-12-06T05:00:00Z', now)).toBe(true);
    });
});

describe('pestaña Plataforma → IA', () => {
    it('muestra la factura del mes, cada cliente y las claves propias', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(usage());
        render(wrap(<AiUsageTab />));
        expect(await screen.findByText('Lo que le pagas a Anthropic (Claude) este mes')).toBeTruthy();
        expect(get.mock.calls[0]?.[0]).toBe('/api/platform/ai-usage');
        expect(screen.getByText('520 % más este mes')).toBeTruthy();
        expect(screen.getByText('Agente de ventas')).toBeTruthy();
        expect(screen.getByText('Óptica Norte')).toBeTruthy();
        expect(screen.getByText('Tienda Café')).toBeTruthy();
        expect(screen.getByText(/^95 % de US\$\s?20,00$/)).toBeTruthy();
        expect(screen.getByText('60 % del plan')).toBeTruthy();
        expect(screen.getByText('2 negocios tienen su propia clave conectada.')).toBeTruthy();
        expect(screen.getByText('1 con error')).toBeTruthy();
        expect(screen.getByText(/^320 precios, actualizada el /)).toBeTruthy();
    });

    it('filtra los clientes y cambia de mes', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(usage());
        render(wrap(<AiUsageTab />));
        await screen.findByText('Óptica Norte');
        fireEvent.change(screen.getByLabelText('Buscar un cliente'), { target: { value: 'cafe' } });
        expect(screen.queryByText('Óptica Norte')).toBeNull();
        expect(screen.getByText('Tienda Café')).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Buscar un cliente'), { target: { value: '' } });
        fireEvent.click(screen.getByRole('radio', { name: 'Con su clave (1)' }));
        expect(screen.queryByText('Tienda Café')).toBeNull();
        fireEvent.change(screen.getByRole('combobox', { name: 'Mes' }), { target: { value: '2026-11' } });
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/platform/ai-usage?month=2026-11', expect.anything()));
    });

    it('avisa que falta la clave de la plataforma y actualiza la lista de precios', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(usage({ access: { enabled: true, billing: 'mixed', platform_pays: false, key_configured: false } }));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true, count: 330, error: null, at: '2026-12-10T12:00:00Z' });
        render(wrap(<AiUsageTab />));
        expect(await screen.findByText('Falta la clave de la plataforma')).toBeTruthy();
        const card = screen.getByText('Lista pública de precios de modelos').closest('div')?.parentElement;
        if (!card) throw new Error('falta la tarjeta de la lista');
        fireEvent.click(within(card).getByRole('button', { name: 'Actualizar precios' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/ai-prices/sync'));
    });
});
