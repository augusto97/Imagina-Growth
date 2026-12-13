import { QueryClient, QueryClientProvider, type UseQueryResult } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { ListFilters } from './api';
import { AgentSwitch } from './ChatPane';
import { ChatMessages } from './ChatMessages';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import type { ConversationDetail, ConversationList, ConversationSummary, InboxAiAgent } from './types';

/* Varios agentes en la bandeja (0.23.0, docs/diseno/varios-agentes.md §2): el emoji en la fila, el filtro «Agente»,
 * «Atiende …» con «Cambiar de agente» y la historia del chat, con la API simulada. */

const workspace = {
    id: 'ws_1',
    name: 'Envíos La 14',
    slug: 'envios',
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

const agents: InboxAiAgent[] = [
    { key: 'main', name: 'Sofía', avatar: '🤖' },
    { key: 'soporte', name: 'Soporte', avatar: '🧰' },
    { key: 'cobranza', name: 'Cobranza', avatar: '💳' },
];

function summary(patch: Partial<ConversationSummary> = {}): ConversationSummary {
    return {
        id: 'cnv_1',
        contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        human_agent_until: null,
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'auto',
        ai_hold: null,
        handoff_reason: null,
        unread_count: 0,
        last_message_at: new Date().toISOString(),
        awaiting_since: null,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
        window_open: true,
        first_response_seconds: null,
        preview: { direction: 'in', text: '¿Mi pedido ya salió?', at: new Date().toISOString() },
        ai_agent: { key: 'soporte', name: 'Soporte', avatar: '🧰' },
        ...patch,
    };
}

function detail(patch: Partial<ConversationDetail> = {}): ConversationDetail {
    return { ...summary(), messages: [], has_more: false, notes: [], ...patch };
}

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function answerGets() {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : path.endsWith('/contacts/relationship-types') ? { data: [] } : {}));
}

function toastTitles() {
    return useToasts.getState().toasts.map((t) => t.title);
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Atiende …» y «Cambiar de agente»', () => {
    it('cambia el agente del chat y lo deja deshacer', async () => {
        answerGets();
        const put = vi.spyOn(api, 'put').mockResolvedValue({ ok: true });
        const user = userEvent.setup();
        render(wrap(<AgentSwitch c={detail()} aiAgents={agents} />));

        const trigger = screen.getByRole('button', { name: 'Atiende 🧰 Soporte. Cambiar de agente' });
        expect(trigger.textContent).toContain('Atiende 🧰 Soporte');
        await user.click(trigger);
        expect(screen.getByText('Cambiar de agente')).toBeTruthy();
        expect(screen.queryByRole('menuitem', { name: '🧰 Soporte' })).toBeNull();
        expect(screen.getByRole('menuitem', { name: '🤖 Sofía' })).toBeTruthy();
        await user.click(screen.getByRole('menuitem', { name: '💳 Cobranza' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/ai-agent', { agent: 'cobranza' }));
        await waitFor(() => expect(toastTitles()).toContain('Ahora atiende 💳 Cobranza'));

        useToasts.getState().toasts.find((x) => x.title === 'Ahora atiende 💳 Cobranza')?.action?.onClick();
        await waitFor(() => expect(put).toHaveBeenLastCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/ai-agent', { agent: 'soporte' }));
    });

    it('sin otros agentes a la vista, solo dice quién atiende', () => {
        answerGets();
        render(wrap(<AgentSwitch c={detail({ ai_agent: { key: 'main', name: 'Sofía', avatar: null } })} aiAgents={[]} />));
        expect(screen.getByText('Atiende 🤖 Sofía')).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('sin varios agentes (`ai_agent` null) no se ve nada', () => {
        answerGets();
        const { container } = render(wrap(<AgentSwitch c={detail({ ai_agent: null })} aiAgents={agents} />));
        expect(container.textContent).toBe('');
    });
});

describe('la lista de chats', () => {
    function Pane({ data }: { data: ConversationList }) {
        const [filters, setFilters] = useState<ListFilters>(DEFAULT_FILTERS);
        const list = { data, isPending: false, isError: false, error: null, refetch: vi.fn() } as unknown as UseQueryResult<ConversationList>;
        return (
            <>
                <ConversationListPane selected={undefined} onSelect={() => undefined} list={list} filters={filters} onFiltersChange={setFilters} />
                <output data-testid="filters">{JSON.stringify(filters)}</output>
            </>
        );
    }

    it('cada fila dice qué agente atiende y el filtro «Agente» va a los filtros', async () => {
        answerGets();
        const user = userEvent.setup();
        const data: ConversationList = {
            data: [summary(), summary({ id: 'cnv_2', contact: { id: 'cnt_2', name: 'Pedro Ruiz', relationship: null }, ai_agent: { key: 'cobranza', name: 'Cobranza', avatar: '💳' } })],
            next_before: null,
            counts: { mine: 0, unassigned: 2, unread: 0 },
            ai_agents: agents,
        };
        render(wrap(<Pane data={data} />));

        expect(screen.getByRole('img', { name: 'Lo atiende Soporte' }).textContent).toBe('🧰');
        expect(screen.getByRole('img', { name: 'Lo atiende Cobranza' }).textContent).toBe('💳');
        // El emoji del agente reemplaza al robot: no se ven los dos en la fila.
        expect(screen.queryByRole('img', { name: 'El agente con IA responde esta conversación' })).toBeNull();
        await user.click(screen.getByRole('button', { name: /^Filtros/ }));
        const select = screen.getByRole('combobox', { name: 'Agente' });
        expect([...(select as HTMLSelectElement).options].map((o) => o.textContent)).toEqual(['Todos los agentes', '🤖 Sofía', '🧰 Soporte', '💳 Cobranza']);
        await user.selectOptions(select, 'cobranza');
        expect(JSON.parse(screen.getByTestId('filters').textContent)).toMatchObject({ ai_agent: 'cobranza' });
        expect(screen.getByRole('button', { name: 'Filtros (1 activo)' })).toBeTruthy();
    });

    it('sin agentes además del principal, ni emoji ni filtro: la bandeja se ve como siempre', () => {
        answerGets();
        const data: ConversationList = { data: [summary({ ai_agent: null })], next_before: null, counts: { mine: 0, unassigned: 1, unread: 0 }, ai_agents: [] };
        render(wrap(<Pane data={data} />));
        expect(screen.queryByRole('img', { name: /Lo atiende/ })).toBeNull();
        expect(screen.getByRole('img', { name: 'El agente con IA responde esta conversación' })).toBeTruthy();
        expect(screen.queryByRole('combobox', { name: 'Agente' })).toBeNull();
    });
});

describe('la historia del chat', () => {
    it('muestra a quién le tocó, el traspaso con su motivo y el cambio a mano, con los nombres', async () => {
        answerGets();
        const user = userEvent.setup();
        Element.prototype.scrollIntoView = vi.fn();
        // Hora fija al mediodía: con «ahora», pasada la medianoche los tres eventos caían en dos días y no se plegaban.
        const at = (m: number) => new Date(Date.parse('2026-12-10T17:00:00Z') - m * 60_000).toISOString();
        const c = detail({
            events: [
                { id: 1, kind: 'agent_routed', at: at(30), actor: { kind: 'ai', name: null }, data: { to: 'soporte', rule: 0, topic: 'order' } },
                { id: 2, kind: 'agent_transferred', at: at(20), actor: { kind: 'ai', name: null }, data: { from: 'soporte', to: 'cobranza', reason: 'Pregunta cómo pagar.' } },
                { id: 3, kind: 'agent_changed', at: at(10), actor: { kind: 'user', name: 'Laura' }, data: { from: 'cobranza', to: 'borrado' } },
            ],
        });
        render(wrap(<ChatMessages c={c} aiAgents={agents} />));
        // Tres eventos seguidos van plegados en una línea (0.19.0): se abren para leerlos.
        await user.click(screen.getByRole('button', { name: /3 eventos del sistema/ }));
        expect(screen.getByText('Lo atiende 🧰 Soporte por la regla 1')).toBeTruthy();
        expect(screen.getByText('🧰 Soporte le pasó el chat a 💳 Cobranza: Pregunta cómo pagar.')).toBeTruthy();
        expect(screen.getByText('Laura cambió el agente: de 💳 Cobranza a un agente que ya no está')).toBeTruthy();
    });
});
