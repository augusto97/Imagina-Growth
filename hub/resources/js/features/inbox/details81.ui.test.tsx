import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { wsPath } from '@/api/queries';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { type ConversationListQuery, inboxKeys } from './api';
import { AiBar, ChatMoreMenu } from './ChatPane';
import { Composer } from './Composer';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import { LabelsMenu } from './LabelsMenu';
import { eventLine } from './lib';
import { MetricsTab } from './MetricsTab';
import { NO_CLOSED_CHATS } from './outcomes/outcomes.fixtures';
import { lastDays, metricsExportUrl, metricsQuery, rangeProblem } from './metricsPeriod';
import { NewChatButton } from './NewChat';
import { OrderActionsNote } from './OrderActions';
import { ProductDialog } from './SellDialogs';
import type { ChatEvent, ConversationDetail, ConversationSummary } from './types';

/* Detalles de la bandeja (0.81.0): las cerradas a la vista, el chat cerrado, las etiquetas, los errores que se dicen y
 * las métricas con fechas propias. */

const CHAT = `${wsPath('ws_1')}/inbox/conversations/cnv_1`;

const workspace = {
    id: 'ws_1',
    name: 'Estudio Norte',
    slug: 'estudio',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'viewAllContacts'],
    capabilities: { store: true, services: true },
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Ana Ríos', email: 'ana@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const chat = (patch: Partial<ConversationDetail> = {}): ConversationDetail =>
    ({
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
        window_expires_at: null,
        window_open: true,
        first_response_seconds: null,
        preview: null,
        ai_agent: null,
        messages: [],
        has_more: false,
        notes: [],
        ...patch,
    });

let client: QueryClient;
function mount(node: ReactNode) {
    client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    client.setQueryData(['me'], me);
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

/** Lo que responde cada ruta del hub; lo que no está, vacío. */
let replies: Record<string, () => Promise<unknown>>;
beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    replies = {};
    useToasts.setState({ toasts: [] });
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path === '/api/me') return Promise.resolve(me);
        const key = Object.keys(replies).find((k) => path.includes(k));
        return key ? (replies[key] as () => Promise<unknown>)() : Promise.resolve({ data: [] });
    });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la lista dice que las cerradas no están', () => {
    const row = chat({ preview: { direction: 'out', text: 'Ya salió', at: null, author: { kind: 'user', name: 'Sofía Mejía' } } }) as ConversationSummary;
    const list = { isError: false, error: null, refetch: vi.fn(), data: { data: [row], counts: { unassigned: 0, mine: 0 } } } as unknown as ConversationListQuery;

    it('«Solo ves las abiertas» con un toque para ver también las cerradas, y de vuelta', async () => {
        const change = vi.fn();
        const view = mount(<ConversationListPane selected={undefined} onSelect={vi.fn()} list={list} filters={DEFAULT_FILTERS} onFiltersChange={change} />);
        expect(screen.getByText('Solo ves las abiertas.')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Ver también las cerradas' }));
        const next = (change.mock.lastCall?.[0] as (f: typeof DEFAULT_FILTERS) => unknown)(DEFAULT_FILTERS);
        expect(next).toMatchObject({ status: 'all', view: 'all' });
        view.unmount();

        mount(<ConversationListPane selected={undefined} onSelect={vi.fn()} list={list} filters={{ ...DEFAULT_FILTERS, status: 'all' }} onFiltersChange={change} />);
        expect(screen.getByText('También ves las cerradas.')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Ver solo las abiertas' })).toBeInTheDocument();
    });

    it('el último mensaje lleva el nombre de quien lo escribió, no «Tú»', () => {
        mount(<ConversationListPane selected={undefined} onSelect={vi.fn()} list={list} filters={DEFAULT_FILTERS} onFiltersChange={vi.fn()} />);
        expect(screen.getByText(/^Sofía: /)).toBeInTheDocument();
        expect(screen.queryByText(/^Tú: /)).toBeNull();
    });
});

describe('el chat', () => {
    it('cerrado: no dice que la IA lo atiende y deja abrirlo', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(chat());
        mount(<AiBar c={chat({ status: 'closed' })} agentOn />);
        expect(screen.getByRole('status')).toHaveTextContent('Chat cerrado · si el cliente vuelve a escribir, se abre solo');
        expect(screen.queryByText(/La IA atiende/)).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Abrir' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith(CHAT, { status: 'open' }));
    });

    it('en el celular, «Más» de la cabecera trae lo de la IA y la barra no repite el menú', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(chat({ ai_mode: 'off' }));
        const bar = mount(<AiBar c={chat()} agentOn />);
        // Solo desde la tableta: en el celular va en la cabecera.
        expect(screen.getByRole('button', { name: 'Más opciones de la IA en este chat' }).className).toContain('max-md:hidden');
        bar.unmount();
        mount(<ChatMoreMenu c={chat()} onOpenPrefs={vi.fn()} ai />);
        await userEvent.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        expect(screen.getByText('La IA en este chat')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('menuitem', { name: /Apagar la IA en este chat/ }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith(CHAT, { ai_mode: 'off' }));
    });

    it('«Tomar el chat» manda a quién se veía y, si otra persona lo tomó, dice quién', async () => {
        const post = vi.spyOn(api, 'post').mockRejectedValue(new ApiError(409, 'conflict', 'Sofía Mejía acaba de tomar este chat.'));
        mount(<AiBar c={chat()} agentOn />);
        client.setQueryData(inboxKeys.detail('ws_1', 'cnv_1'), chat());
        await userEvent.click(screen.getByRole('button', { name: 'Tomar el chat' }));
        expect(post).toHaveBeenCalledWith(`${CHAT}/take`, { seen: null });
        await waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toContain('Sofía Mejía acaba de tomar este chat.'));
    });

    it('la historia dice por qué se reasignó por demora y que un recordatorio lo volvió a abrir', () => {
        const event = (kind: string, data: Record<string, unknown>) => ({ id: 1, kind, actor: { kind: 'system', name: null }, data, at: '2026-12-22T15:00:00Z' }) as unknown as ChatEvent;
        const text = (e: ChatEvent) => {
            const line = eventLine(e);
            return line ? i18n.t(line.key, line.values) : null;
        };
        expect(text(event('assigned', { user: 'Sofía', via: 'late' }))).toBe('Pasó a Sofía porque el cliente llevaba mucho tiempo esperando');
        expect(text(event('status', { from: 'closed', to: 'open', reason: 'reminder' }))).toBe('Volvió a «Abiertas» por un recordatorio');
    });
});

describe('las etiquetas', () => {
    it('sugiere las que ya usa el equipo y manda solo el cambio', async () => {
        replies['/inbox/labels'] = () => Promise.resolve({ data: ['mayorista', 'vip'] });
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(chat({ labels: ['vip', 'mayorista'] }));
        mount(<LabelsMenu c={chat({ labels: ['vip'] })} />);
        await userEvent.click(screen.getByRole('button', { name: 'Etiquetas: vip' }));
        const box = screen.getByRole('dialog', { name: 'Etiquetas' });
        expect(within(box).getByRole('checkbox', { name: 'vip' })).toHaveAttribute('aria-checked', 'true');
        await userEvent.click(await within(box).findByRole('checkbox', { name: 'mayorista' }));
        expect(patch).toHaveBeenLastCalledWith(CHAT, { labels_add: ['mayorista'] });
        await userEvent.click(within(box).getByRole('checkbox', { name: 'vip' }));
        expect(patch).toHaveBeenLastCalledWith(CHAT, { labels_remove: ['vip'] });
    });

    it('crea una nueva con Enter y no duplica una que ya existe con otra mayúscula', async () => {
        replies['/inbox/labels'] = () => Promise.resolve({ data: ['Mayorista'] });
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(chat());
        mount(<LabelsMenu c={chat()} />);
        await userEvent.click(screen.getByRole('button', { name: 'Agregar etiquetas' }));
        const field = screen.getByRole('textbox', { name: 'Buscar o crear una etiqueta' });
        await screen.findByRole('checkbox', { name: 'Mayorista' });
        await userEvent.type(field, 'mayorista{Enter}');
        expect(patch).toHaveBeenLastCalledWith(expect.any(String), { labels_add: ['Mayorista'] });
        await waitFor(() => expect(field).toHaveValue(''));
        await userEvent.type(field, 'garantía');
        expect(screen.getByRole('button', { name: 'Crear «garantía»' })).toBeInTheDocument();
        await userEvent.type(field, '{Enter}');
        expect(patch).toHaveBeenLastCalledWith(expect.any(String), { labels_add: ['garantía'] });
    });
});

describe('lo que no carga se dice y se puede reintentar', () => {
    it('el buscador de productos', async () => {
        const failing = vi.fn(() => Promise.reject(new ApiError(500, 'server_error', '')));
        replies['/inbox/products'] = failing;
        mount(<ProductDialog open onOpenChange={vi.fn()} onSend={vi.fn()} busy={false} conversationId="cnv_1" />);
        expect(await screen.findByText('No pudimos cargar tus productos.')).toBeInTheDocument();
        expect(screen.queryByText('Buscando productos…')).toBeNull();
        const before = failing.mock.calls.length;
        await userEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        expect(failing.mock.calls.length).toBeGreaterThan(before);
    });

    it('las plantillas con la ventana cerrada: no dice que no hay ni ofrece crear una', async () => {
        replies['/inbox/templates'] = () => Promise.reject(new ApiError(500, 'server_error', ''));
        const past = new Date(Date.now() - 3_600_000).toISOString();
        mount(<Composer c={chat({ window_open: false, window_state: 'closed', window_expires_at: past })} />);
        expect(await screen.findByText('No pudimos cargar tus plantillas.')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Reintentar' })).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Crear/ })).toBeNull();
    });

    it('la búsqueda de «Nuevo chat» no se queda en «Buscando…»', async () => {
        replies['/contacts/search'] = () => Promise.reject(new ApiError(500, 'server_error', ''));
        mount(<NewChatButton accounts={[]} />);
        await userEvent.click(screen.getByRole('button', { name: 'Nuevo chat' }));
        await userEvent.type(screen.getByRole('textbox'), 'laura');
        expect(await screen.findByText('No pudimos buscar.', {}, { timeout: 3000 })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Reintentar' })).toBeInTheDocument();
    });
});

it('por qué no se puede cambiar un pedido se lee a la vista, no solo al pasar el cursor', () => {
    mount(<OrderActionsNote orders={[{ actions: { cancel: 'plugin_old', address: 'plugin_old', prepay: 'plugin_old' } }]} />);
    expect(screen.getByText('Para cancelar un pedido o cambiar su dirección desde aquí, actualiza el plugin de tu sitio a la 0.1.16.')).toBeVisible();
});

describe('métricas con fechas propias', () => {
    it('las fechas que se pueden pedir', () => {
        expect(lastDays('2026-12-22', 30)).toEqual({ from: '2026-11-23', to: '2026-12-22' });
        expect(rangeProblem('2026-12-01', '2026-12-22')).toBeNull();
        expect(rangeProblem('2026-12-22', '2026-12-01')).toBe('order');
        expect(rangeProblem('2025-01-01', '2026-12-01')).toBe('long');
        expect(rangeProblem('', '2026-12-01')).toBe('missing');
        expect(metricsQuery({ days: 7 })).toBe('days=7');
        expect(metricsExportUrl('ws_1', { from: '2026-12-01', to: '2026-12-22' })).toMatch(/inbox\/metrics\/export\?from=2026-12-01&to=2026-12-22$/);
    });

    it('elegir fechas pide ese periodo, descarga lo mismo y marca a quien ya no está', async () => {
        const seconds = { avg: null, median: null };
        replies['/inbox/outcomes/stats'] = () => Promise.resolve(NO_CLOSED_CHATS);
        replies['/inbox/metrics'] = () =>
            Promise.resolve({
                opened: 4,
                resolved: 2,
                first_response: seconds,
                resolution: seconds,
                sales: { orders: 0, revenue: '0', ai: { orders: 0, revenue: '0' } },
                ai: { turns: 0, replied: 0, messages: 0, handoffs: 0, handoff_rate: null, first_response: seconds },
                agents: [{ id: 'usr_9', name: 'Pedro Lara', gone: true, conversations: 3, messages: 8, resolved: 1, first_response: seconds, orders: 0, revenue: '0' }],
            });
        mount(<MetricsTab onShow={() => undefined} />);
        expect(await screen.findByText('Fuera del equipo')).toBeInTheDocument();
        await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Periodo' }), 'custom');
        const from = screen.getByLabelText('Desde');
        await userEvent.clear(from);
        await userEvent.type(from, '2026-01-05');
        await waitFor(() => expect(vi.mocked(api.get).mock.calls.some(([p]) => /inbox\/metrics\?from=2026-01-05&to=\d{4}-\d{2}-\d{2}$/.test(p))).toBe(true));
        expect(screen.getByRole('link', { name: 'Descargar' }).getAttribute('href')).toMatch(/inbox\/metrics\/export\?from=2026-01-05&to=/);
    });
});
