import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import esCO from '@/locales/es-CO/agency.json';
import type { AgencyClient, AgencyOverview, ClientSignal } from './api';
import { ClientsTab } from './ClientsTab';
import { agencyClient } from './fixtures';
import { SIGNAL_LEVEL, filterClients, filterCounts, healthChips, needsAttention, signalChip, sortClients, waitSince } from './model';

/*
 * Salud por conversaciones en el panel de agencia (0.31.0, A4): cada señal en palabras y con su tono, el filtro
 * «Necesitan atención», el orden por urgencia (el mismo del hub) y la pantalla que abre con lo más urgente arriba.
 */

const waiting = (count: number, minutes: number | null) => ({ count, oldest_since: minutes === null ? null : '2026-12-10T10:00:00-05:00', minutes });

const down = agencyClient({
    name: 'Café Sierra',
    conversations: { ...agencyClient({ name: 'x' }).conversations, whatsapp: { state: 'down', accounts: 1, active: 0 }, agent: { state: 'off', mode: 'off', ai_reason: null } },
    state: { level: 'critical', reason: 'whatsapp_down', signals: ['whatsapp_down', 'agent_off', 'setup'], urgency: 0 },
});
const longWait = agencyClient({
    name: 'Pinturas La 14',
    conversations: { ...agencyClient({ name: 'x' }).conversations, waiting: waiting(3, 190), sales: { currency: 'COP', total: '450000.00', orders: 4 } },
    state: { level: 'critical', reason: 'waiting_long', signals: ['waiting_long'], urgency: 2 },
});
const shortWait = agencyClient({
    name: 'Estudio Luz',
    conversations: { ...agencyClient({ name: 'x' }).conversations, waiting: waiting(1, 12) },
    state: { level: 'attention', reason: 'waiting', signals: ['waiting'], urgency: 4 },
});
const fine = agencyClient({ name: 'Dulces Ana', money: { ...agencyClient({ name: 'x' }).money, total: '900000' } });

describe('lógica de la salud', () => {
    it('cada señal tiene su texto en es-CO y el nivel del hub', () => {
        const signals = Object.keys(SIGNAL_LEVEL) as ClientSignal[];
        const texts = esCO.agency.signals as Record<string, string>;
        for (const signal of signals) {
            const key = signalChip(longWait, signal).key.replace('agency.signals.', '');
            expect(texts[key] ?? texts[`${key}_one`], signal).toBeTruthy();
        }
        for (const reason of ['disabled', 'plan', 'budget'] as const) {
            const c = agencyClient({ name: 'IA', conversations: { ...fine.conversations, agent: { state: 'no_ai', mode: 'auto', ai_reason: reason } } });
            expect(texts[signalChip(c, 'ai_unavailable').key.replace('agency.signals.', '')]).toBeTruthy();
        }
        expect(texts.ok).toBe('Todo en orden');
        expect(signals.slice(0, 3).every((s) => SIGNAL_LEVEL[s] === 'critical')).toBe(true);
    });

    it('dice cuánto lleva esperando en la unidad que se lee mejor', () => {
        expect(waitSince(0)).toEqual({ key: 'agency.wait.minutes', count: 1 });
        expect(waitSince(45)).toEqual({ key: 'agency.wait.minutes', count: 45 });
        expect(waitSince(190)).toEqual({ key: 'agency.wait.hours', count: 3 });
        expect(waitSince(47 * 60)).toEqual({ key: 'agency.wait.hours', count: 47 });
        expect(waitSince(3 * 24 * 60 + 5)).toEqual({ key: 'agency.wait.days', count: 3 });
    });

    it('arma las señales en orden con su tono y «Todo en orden» si no hay nada', () => {
        expect(healthChips(down).map((c) => [c.signal, c.tone])).toEqual([
            ['whatsapp_down', 'destructive'],
            ['agent_off', 'warning'],
            ['setup', 'warning'],
        ]);
        expect(healthChips(down)[2]?.params).toEqual({ done: 6, total: 6 });
        expect(healthChips(longWait)[0]).toEqual({ signal: 'waiting_long', tone: 'destructive', key: 'agency.signals.waiting', params: { count: 3 }, since: { key: 'agency.wait.hours', count: 3 } });
        expect(healthChips(fine)).toEqual([{ signal: 'ok', tone: 'success', key: 'agency.signals.ok', params: {} }]);
    });

    it('«Necesitan atención» junta conversaciones, web, hallazgos, plan y facturación', () => {
        const overLimit = agencyClient({ name: 'Moda', usage: { plan: 'starter', metric: 'orders', used: 520, limit: 500, pct: 104 } });
        expect(needsAttention(fine)).toBe(false);
        expect(filterClients([fine, down, shortWait, overLimit], 'attention', '').map((c) => c.name)).toEqual(['Café Sierra', 'Estudio Luz', 'Moda']);
        expect(filterClients([fine, down, longWait, shortWait], 'waiting', '').map((c) => c.name)).toEqual(['Pinturas La 14', 'Estudio Luz']);
        expect(filterClients([fine, down, longWait], 'whatsapp', '').map((c) => c.name)).toEqual(['Café Sierra']);
        const counts = filterCounts([fine, down, longWait, shortWait, overLimit]);
        expect(counts.all).toBe(5);
        expect(counts.attention).toBe(4);
        expect(counts.waiting).toBe(2);
    });

    it('ordena por urgencia como el hub y por ventas desde conversaciones', () => {
        const older = agencyClient({ ...shortWait, name: 'Bici Sur', conversations: { ...shortWait.conversations, waiting: waiting(1, 40) } });
        expect(sortClients([fine, shortWait, longWait, older, down], 'urgency', 'asc').map((c) => c.name)).toEqual([
            'Café Sierra',
            'Pinturas La 14',
            'Bici Sur',
            'Estudio Luz',
            'Dulces Ana',
        ]);
        expect(sortClients([fine, longWait], 'conversations', 'desc').map((c) => c.name)).toEqual(['Pinturas La 14', 'Dulces Ana']);
    });
});

function ws(): Workspace {
    return {
        id: 'ws_1',
        name: 'Imagina La Web',
        slug: 'imagina',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        role: 'owner',
        abilities: ['viewAgency'],
        status: 'active',
        settings: {},
    } as unknown as Workspace;
}

const me = { user: { id: 'usr_1', name: 'Ana Agencia' }, workspaces: [], require_two_factor: false } as unknown as Me;

function overview(clients: AgencyClient[]): AgencyOverview {
    return {
        accounts: [{ id: 'acc_1', name: 'Imagina La Web', billing_status: 'active', can_manage: true }],
        clients,
        totals: {
            clients: clients.length,
            money_by_currency: { COP: 0 },
            critical_insights: 0,
            disconnected: 0,
            over_limit: 0,
            needs_attention: clients.filter((c) => c.state.level !== 'ok').length,
            waiting: clients.reduce((n, c) => n + c.conversations.waiting.count, 0),
        },
    };
}

function renderTab() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace: ws(), me }}>
                <MemoryRouter>
                    <ClientsTab />
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('pantalla de clientes', () => {
    it('abre por urgencia con el estado en palabras y filtra los que necesitan atención', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(overview([fine, shortWait, down, longWait]));
        renderTab();

        const table = await screen.findByRole('table');
        const names = within(table)
            .getAllByRole('row')
            .slice(1)
            .map((row) => within(row).getAllByRole('cell')[0]?.textContent);
        expect(names).toEqual(['Café Sierra', 'Pinturas La 14', 'Estudio Luz', 'Dulces Ana']);

        expect(screen.getByText('WhatsApp desconectado: no recibe ni envía mensajes')).toBeTruthy();
        expect(screen.getByText('Agente con IA apagado')).toBeTruthy();
        expect(screen.getByText('No terminó la configuración inicial (6 de 6)')).toBeTruthy();
        expect(screen.getByText('3 chats esperan a una persona; el primero hace 3 horas')).toBeTruthy();
        expect(screen.getByText('1 chat espera a una persona hace 12 minutos')).toBeTruthy();
        expect(screen.getByText('Todo en orden')).toBeTruthy();
        expect(screen.getByText('4 ventas este mes')).toBeTruthy();

        const filter = screen.getByRole('combobox', { name: 'Mostrar' });
        expect(within(filter).getByRole('option', { name: 'Necesitan atención (3)' })).toBeTruthy();
        await userEvent.selectOptions(filter, 'attention');
        expect(within(table).getAllByRole('row')).toHaveLength(4);
        expect(screen.queryByText('Todo en orden')).toBeNull();
    });

    it('la casilla de chats esperando lleva al filtro', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(overview([fine, shortWait, longWait]));
        renderTab();
        await userEvent.click(await screen.findByRole('button', { name: /Chats esperando a una persona/ }));
        expect(screen.getByRole<HTMLSelectElement>('combobox', { name: 'Mostrar' }).value).toBe('waiting');
        expect(screen.queryByText('Dulces Ana')).toBeNull();
        expect(screen.getByText('Pinturas La 14')).toBeTruthy();
    });
});
