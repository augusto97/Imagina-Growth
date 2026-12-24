import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import esCO from '@/locales/es-CO/agency.json';
import { type AgencyClient, type AgencyOverview, type ClientSignal, overviewPoll } from './api';
import { ClientsTab } from './ClientsTab';
import { agencyClient, clientMoney } from './fixtures';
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
const fine = agencyClient({ name: 'Dulces Ana', money: { ...clientMoney, total: '900000' } });

/** Un cliente cuyas cifras todavía se calculan (0.84.0, P17): el hub lo manda sin ellas, nunca en ceros. */
const calculating = agencyClient({
    name: 'Aún Nuevo',
    pending: true,
    money: null,
    usage: { plan: null, metric: 'contacts', used: null, limit: null, pct: null },
    conversations: { ...agencyClient({ name: 'x' }).conversations, setup: null, sales: null },
});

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

    it('los hallazgos críticos, el plan y la facturación van con el estado, sin decir «Todo en orden» (0.84.0)', () => {
        const busy = agencyClient({
            name: 'Moda',
            critical_insights: 2,
            usage: { plan: 'starter', metric: 'orders', used: 520, limit: 500, pct: 104 },
            billing: { status: 'suspended', trial_ends_at: null, grace_ends_at: null },
        });
        expect(healthChips(busy).map((c) => [c.signal, c.tone])).toEqual([
            ['billing', 'destructive'],
            ['over_limit', 'warning'],
            ['critical', 'warning'],
        ]);
        const texts = esCO.agency.signals as Record<string, string>;
        for (const chip of healthChips(busy)) {
            const key = chip.key.replace('agency.signals.', '');
            expect(texts[key] ?? texts[`${key}_one`], chip.signal).toBeTruthy();
        }
    });

    it('lo que se le cayó sale con las palabras del aviso, sin repetirlo con la señal general (0.87.0)', () => {
        const broken = agencyClient({
            name: 'Moda',
            fallen: [
                { text: 'WhatsApp +57 300 222 0001 dejó de enviar', covers: 'whatsapp_problem' },
                { text: 'Hay que volver a conectar Google (Moda SAS)', covers: null },
            ],
            state: { level: 'critical', reason: 'fallen', signals: ['fallen', 'whatsapp_problem', 'agent_off'], urgency: 2 },
        });
        expect(healthChips(broken).map((c) => [c.signal, c.tone, c.text ?? null])).toEqual([
            ['fallen', 'destructive', 'WhatsApp +57 300 222 0001 dejó de enviar'],
            ['fallen', 'destructive', 'Hay que volver a conectar Google (Moda SAS)'],
            ['agent_off', 'warning', null],
        ]);
        // «Con fallas en WhatsApp» también lo encuentra cuando es la única señal.
        const billing = agencyClient({ ...broken, name: 'Solo pago', state: { ...broken.state, signals: ['fallen'] } });
        const google = agencyClient({ ...billing, name: 'Solo Google', fallen: broken.fallen.slice(1) });
        expect(filterClients([fine, billing, google], 'whatsapp', '').map((c) => c.name)).toEqual(['Solo pago']);
        expect(filterClients([fine, billing, google], 'attention', '')).toHaveLength(2);
    });

    it('vuelve a preguntar mientras se calcula y baja el ritmo si demora (0.84.0)', () => {
        expect(overviewPoll(undefined, 0)).toBe(false);
        expect(overviewPoll({ refreshing: false }, 1)).toBe(false);
        expect(overviewPoll({ refreshing: true }, 1)).toBe(3000);
        expect(overviewPoll({ refreshing: true }, 30)).toBe(30_000);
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
        // Los que aún se calculan van al final, en cualquier sentido.
        expect(sortClients([calculating, fine, longWait], 'money', 'desc').map((c) => c.name)).toEqual(['Dulces Ana', 'Pinturas La 14', 'Aún Nuevo']);
        expect(sortClients([calculating, fine, longWait], 'conversations', 'asc').map((c) => c.name)).toEqual(['Dulces Ana', 'Pinturas La 14', 'Aún Nuevo']);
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
        refreshing: clients.some((c) => c.pending),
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
            pending: clients.filter((c) => c.pending).length,
        },
    };
}

function Where() {
    return <output data-testid="where">{useLocation().search}</output>;
}

function renderTab(at = '/agencia') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace: ws(), me }}>
                <TooltipProvider>
                    <MemoryRouter initialEntries={[at]}>
                        <ClientsTab />
                        <Where />
                    </MemoryRouter>
                </TooltipProvider>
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
        expect(screen.getByText('4 ventas')).toBeTruthy();

        const filter = screen.getByRole('combobox', { name: 'Mostrar' });
        expect(within(filter).getByRole('option', { name: 'Necesitan atención (3)' })).toBeTruthy();
        await userEvent.selectOptions(filter, 'attention');
        expect(within(table).getAllByRole('row')).toHaveLength(4);
        expect(screen.queryByText('Todo en orden')).toBeNull();
    });

    it('la cifra de chats esperando lleva a esos clientes, y el filtro queda en la dirección', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(overview([longWait, fine]));
        renderTab();
        await userEvent.click(await screen.findByRole('link', { name: 'Chats por contestar: 3' }));
        expect(screen.getByRole<HTMLSelectElement>('combobox', { name: 'Mostrar' }).value).toBe('waiting');
        expect(screen.getByTestId('where').textContent).toBe('?ver=waiting');
        expect(screen.queryByText('Dulces Ana')).toBeNull();
        expect(screen.getByText('Pinturas La 14')).toBeTruthy();
    });

    it('abre con el filtro de la dirección y «Quitar filtros» muestra a todos', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(overview([fine]));
        renderTab('/agencia?ver=critical');
        expect(await screen.findByText('Ningún cliente coincide con lo que buscas.')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Quitar filtros' }));
        expect(screen.getByText('Dulces Ana')).toBeTruthy();
        expect(screen.getByTestId('where').textContent).toBe('');
    });

    it('«Necesitan atención» dice lo mismo arriba que en el filtro', async () => {
        const overLimit = agencyClient({ name: 'Moda', usage: { plan: 'starter', metric: 'orders', used: 520, limit: 500, pct: 104 } });
        vi.spyOn(api, 'get').mockResolvedValue(overview([down, overLimit, fine]));
        renderTab();
        expect(await screen.findByRole('link', { name: 'Necesitan atención: 2' })).toBeTruthy();
        expect(screen.getByRole('option', { name: 'Necesitan atención (2)' })).toBeTruthy();
    });

    it('un cliente por calcular lo dice y nunca sale en cero (0.84.0)', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(overview([fine, calculating]));
        renderTab();
        const row = (await screen.findByText('Aún Nuevo')).closest('tr') as HTMLElement;
        expect(within(row).getAllByText('Calculando…').length).toBeGreaterThan(0);
        expect(row.textContent).not.toContain('0');
        expect(screen.getByText('Falta 1 cliente por calcular')).toBeTruthy();
        expect(String(get.mock.calls[0]?.[0])).toContain('/agency/overview?partial=1');
    });

    it('si no se pudieron calcular sus cifras, lo dice', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ ...overview([{ ...calculating, failed: true }]), refreshing: false });
        renderTab();
        const row = (await screen.findByText('Aún Nuevo')).closest('tr') as HTMLElement;
        expect(within(row).queryByText('Calculando…')).toBeNull();
        expect(within(row).getByText('No pudimos calcular sus cifras. Lo intentamos otra vez en unos minutos.')).toBeTruthy();
    });
});
