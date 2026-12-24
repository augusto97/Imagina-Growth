import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { AgencyKit, CopyableStrategy } from './api';
import CopyStrategyDialog from './CopyStrategyDialog';
import { copyCounts, copyTargets, kitParts, kitProblem, kitsForAccount, MAX_KIT_STRATEGIES, piecesLine, suggestBusiness, toggle } from './kits';
import { NewClientDialog } from './NewClientDialog';
import SaveKitDialog from './SaveKitDialog';

const workspace = {
    id: 'ws_agency',
    name: 'Imagina La Web',
    slug: 'imagina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewAgency'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Agencia', email: 'equipo@agencia.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const client = (id: string, name: string, account = 'acc_1') => ({ id, name, account: { id: account, name: 'Agencia' } });
const clients = [client('ws_a', 'Moda Andina'), client('ws_b', 'Café Sierra'), client('ws_c', 'Ferretería Norte'), client('ws_x', 'De otra agencia', 'acc_2')];

const welcome: CopyableStrategy = {
    key: 'welcome_popup',
    name: 'Bienvenida con cupón',
    goal: 'capture',
    audience: 'store',
    pieces: [
        { kind: 'widget', id: 'wdg_1', name: 'Popup de bienvenida' },
        { kind: 'flow', id: 'flw_1', name: 'Bienvenida' },
    ],
    partial: false,
};
const cart: CopyableStrategy = { ...welcome, key: 'abandoned_cart', name: 'Carrito abandonado', pieces: [{ kind: 'flow', id: 'flw_2', name: 'Recordatorio' }] };
const booking: CopyableStrategy = { ...welcome, key: 'booking', name: 'Citas', audience: 'services', partial: true, pieces: [{ kind: 'flow', id: 'flw_3', name: 'Recordatorio de cita' }] };

const kit = (over: Partial<AgencyKit>): AgencyKit => ({
    id: 'atp_1',
    account_id: 'acc_1',
    name: 'Tienda de ropa',
    description: null,
    business: 'store',
    agent: true,
    strategies: ['Carrito abandonado'],
    warnings: [],
    source_workspace: 'Moda Andina',
    created_at: null,
    version: 1,
    clients: 0,
    behind: 0,
    ...over,
});

function wrap(node: ReactNode) {
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={qc}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** Respuestas del hub por ruta. */
function mockGet(routes: Record<string, unknown>) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const hit = Object.entries(routes).find(([suffix]) => path.endsWith(suffix));
        return hit ? Promise.resolve(hit[1]) : Promise.reject(new Error(`sin respuesta para ${path}`));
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

describe('lógica de los kits', () => {
    it('copia solo a clientes de la misma agencia y nunca al de origen', () => {
        expect(copyTargets(clients, 'ws_a').map((c) => c.id)).toEqual(['ws_b', 'ws_c']);
        expect(copyTargets(clients, 'ws_x')).toEqual([]);
        expect(copyTargets(clients, '')).toEqual([]);
        expect(copyTargets(clients, 'ws_desconocido')).toEqual([]);
    });

    it('sugiere el tipo de negocio por las estrategias elegidas', () => {
        expect(suggestBusiness([])).toBe('both');
        expect(suggestBusiness([welcome, cart])).toBe('store');
        expect(suggestBusiness([booking])).toBe('services');
        expect(suggestBusiness([welcome, booking])).toBe('both');
        expect(suggestBusiness([{ audience: 'both' }, booking])).toBe('services');
    });

    it('dice por qué aún no se guarda el kit, con las reglas del hub', () => {
        const ok = { source: 'ws_a', name: 'Tienda', agent: true, strategies: [] };
        expect(kitProblem(ok)).toBeNull();
        expect(kitProblem({ ...ok, source: '' })).toBe('source');
        expect(kitProblem({ ...ok, name: ' T ' })).toBe('name');
        expect(kitProblem({ ...ok, agent: false })).toBe('empty');
        expect(kitProblem({ ...ok, agent: false, strategies: ['abandoned_cart'] })).toBeNull();
        expect(kitProblem({ ...ok, strategies: Array.from({ length: MAX_KIT_STRATEGIES + 1 }, (_, i) => `s${i}`) })).toBe('too_many');
    });

    it('filtra los kits por agencia, cuenta resultados y arma las líneas', () => {
        expect(kitsForAccount([kit({}), kit({ id: 'atp_2', account_id: 'acc_2' })], 'acc_1').map((k) => k.id)).toEqual(['atp_1']);
        expect(copyCounts([{ ok: true }, { ok: false }, { ok: true }])).toEqual({ ok: 2, failed: 1 });
        expect(kitParts(kit({ agent: false, strategies: ['A', 'B'] }))).toEqual({ agent: false, strategies: 2 });
        expect(piecesLine(welcome)).toBe('Popup de bienvenida · Bienvenida');
        expect(toggle(['a'], 'b')).toEqual(['a', 'b']);
        expect(toggle(['a', 'b'], 'a')).toEqual(['b']);
    });
});

describe('Copiar esta estrategia a…', () => {
    it('elige la estrategia y los clientes, y muestra lo que pasó en cada uno', async () => {
        const user = userEvent.setup();
        mockGet({
            '/agency/overview?partial=1': { accounts: [], clients, totals: {} },
            '/agency/clients/ws_a/strategies': { strategies: [welcome, booking] },
        });
        const post = vi.spyOn(api, 'post').mockResolvedValue({
            results: [
                { workspace_id: 'ws_b', workspace: 'Café Sierra', ok: true, items: [{ kind: 'widget', id: 'wdg_9', name: 'Popup de bienvenida' }], warnings: ['Revisa el cupón.'] },
                { workspace_id: 'ws_c', workspace: 'Ferretería Norte', ok: false, error: 'Este cliente ya tiene «Bienvenida con cupón» prendida.' },
            ],
        });
        render(wrap(<CopyStrategyDialog onClose={() => undefined} />));

        await screen.findByRole('option', { name: 'Moda Andina' });
        await user.selectOptions(screen.getByLabelText('Cliente de origen'), 'ws_a');
        await user.click(await screen.findByRole('radio', { name: /Citas/ }));
        expect(screen.getByText(/se configura al prenderla/)).toBeInTheDocument();
        await user.click(screen.getByRole('radio', { name: /Bienvenida con cupón/ }));
        expect(screen.queryByText(/se configura al prenderla/)).toBeNull();
        expect(screen.queryByRole('checkbox', { name: 'De otra agencia' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Elige a qué clientes' })).toBeDisabled();

        await user.click(screen.getByRole('checkbox', { name: 'Café Sierra' }));
        await user.click(screen.getByRole('checkbox', { name: 'Ferretería Norte' }));
        await user.click(screen.getByRole('button', { name: 'Copiar a 2 clientes' }));

        expect(post).toHaveBeenCalledWith('/api/w/ws_agency/agency/strategies/copy', { source_workspace: 'ws_a', strategy: 'welcome_popup', workspaces: ['ws_b', 'ws_c'] });
        expect(await screen.findByText('1 listos · 1 sin copiar')).toBeInTheDocument();
        expect(screen.getByText('En borrador: Popup de bienvenida')).toBeInTheDocument();
        expect(screen.getByText('Revisa el cupón.')).toBeInTheDocument();
        expect(screen.getByText(/No se copió: Este cliente ya tiene/)).toBeInTheDocument();
        await waitFor(() => expect(useToasts.getState().toasts[0]).toMatchObject({ title: 'Copiada a 1 cliente' }));
    });
});

describe('Guardar como kit', () => {
    it('lleva el agente y las estrategias marcadas, con el negocio sugerido', async () => {
        const user = userEvent.setup();
        mockGet({
            '/agency/overview?partial=1': { accounts: [], clients, totals: {} },
            '/agency/clients/ws_a/strategies': { strategies: [welcome, cart, booking] },
        });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ kit: kit({}) });
        const onClose = vi.fn();
        render(wrap(<SaveKitDialog onClose={onClose} />));

        const save = screen.getByRole('button', { name: 'Guardar como kit' });
        expect(save).toBeDisabled();
        await screen.findByRole('option', { name: 'Moda Andina' });
        await user.selectOptions(screen.getByLabelText('Cliente de origen'), 'ws_a');
        await user.type(screen.getByLabelText('Nombre del kit'), 'Tienda de ropa');
        await user.click(await screen.findByRole('checkbox', { name: /Carrito abandonado/ }));
        await user.click(screen.getByRole('checkbox', { name: /Bienvenida con cupón/ }));
        expect(screen.getByLabelText('Para qué negocio')).toHaveValue('store');
        expect(screen.getByText('2 de 12')).toBeInTheDocument();

        await user.click(screen.getByRole('switch', { name: /Llevar el agente con IA/ }));
        await user.click(screen.getByRole('checkbox', { name: /Carrito abandonado/ }));
        await user.click(screen.getByRole('checkbox', { name: /Bienvenida con cupón/ }));
        expect(screen.getByText('Elige el agente o al menos una estrategia.')).toBeInTheDocument();
        expect(save).toBeDisabled();

        await user.click(screen.getByRole('switch', { name: /Llevar el agente con IA/ }));
        await user.click(screen.getByRole('checkbox', { name: /Citas/ }));
        expect(screen.getByLabelText('Para qué negocio')).toHaveValue('services');
        await user.click(save);

        expect(post).toHaveBeenCalledWith('/api/w/ws_agency/agency/kits', {
            source_workspace: 'ws_a',
            name: 'Tienda de ropa',
            description: undefined,
            business: 'services',
            agent: true,
            strategies: ['booking'],
        });
        await waitFor(() => expect(onClose).toHaveBeenCalled());
    });
});

describe('Cliente nuevo con un kit', () => {
    it('ofrece los kits de la agencia y muestra lo que llegó en borrador', async () => {
        const user = userEvent.setup();
        mockGet({ '/agency/kits': { kits: [kit({}), kit({ id: 'atp_2', account_id: 'acc_2', name: 'De otra agencia' })] } });
        const post = vi.spyOn(api, 'post').mockResolvedValue({
            workspace_id: 'ws_new',
            name: 'Boutique Luna',
            invite_url: null,
            kit: { name: 'Tienda de ropa', items: [{ kind: 'agent', name: 'Lucía' }, { kind: 'strategy', name: 'Carrito abandonado' }], warnings: ['Revisa el número de WhatsApp.'] },
        });
        render(wrap(<NewClientDialog ws="ws_agency" accounts={[{ id: 'acc_1', name: 'Agencia', can_manage: true }]} onClose={() => undefined} />));

        await user.type(screen.getByLabelText('Nombre del negocio'), 'Boutique Luna');
        const select = await screen.findByLabelText('Empezar con un kit (opcional)');
        expect(screen.queryByRole('option', { name: /De otra agencia/ })).toBeNull();
        await user.selectOptions(select, 'atp_1');
        expect(screen.getByRole('option', { name: 'Tienda de ropa · Tienda' })).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Crear cliente' }));

        expect(post).toHaveBeenCalledWith('/api/w/ws_agency/agency/clients', expect.objectContaining({ name: 'Boutique Luna', kit_id: 'atp_1' }));
        expect(await screen.findByText('Llegó con el kit «Tienda de ropa»')).toBeInTheDocument();
        expect(screen.getByText('Agente con IA, en borrador y apagado')).toBeInTheDocument();
        expect(screen.getByText('Carrito abandonado, en borrador')).toBeInTheDocument();
        expect(screen.getByText('Revisa el número de WhatsApp.')).toBeInTheDocument();
    });

    it('sin kit no manda kit_id', async () => {
        const user = userEvent.setup();
        mockGet({ '/agency/kits': { kits: [] } });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ workspace_id: 'ws_new', name: 'Boutique Luna', invite_url: null, kit: null });
        render(wrap(<NewClientDialog ws="ws_agency" accounts={[{ id: 'acc_1', name: 'Agencia', can_manage: true }]} onClose={() => undefined} />));

        await user.type(screen.getByLabelText('Nombre del negocio'), 'Boutique Luna');
        await user.click(screen.getByRole('button', { name: 'Crear cliente' }));
        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[1]).not.toHaveProperty('kit_id');
        expect(screen.queryByLabelText('Empezar con un kit (opcional)')).toBeNull();
    });
});
