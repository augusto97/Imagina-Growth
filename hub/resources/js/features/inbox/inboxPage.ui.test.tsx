import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { inboxKeys } from './api';
import { InboxPage } from './InboxPage';
import { type StatusHub, statusHub } from './status.fixtures';
import type { ConversationList } from './types';

/* La pantalla de la bandeja (0.84.0): en el celular cada cosa de arriba tiene su nombre, y con el teclado se llega a la caja
 * de escribir sin recorrer toda la lista. */

const workspace = {
    id: 'ws_1', name: 'Pinturas Andinas', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'], capabilities: { store: false, services: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const summary = (id: string, name: string) => ({
    id, contact: { id: `cnt_${id}`, name, relationship: null }, channel: 'whatsapp', window_state: 'open', status: 'open', assignee: null, labels: [], intent: null, ai_mode: 'off', ai_hold: null,
    unread_count: 0, last_message_at: '2026-12-23T15:00:00Z', awaiting_since: null, preview: { direction: 'in', type: 'text', text: 'Hola' },
});
const list = {
    data: [summary('cnv_1', 'Laura Gómez'), summary('cnv_2', 'Pedro Ruiz')], next_before: null, next_waiting: null,
    counts: { mine: 0, unassigned: 0, unread: 0 } as ConversationList['counts'], accounts: [] as never[], ai_agents: [],
};
const detail = (id: string) => ({
    ...summary(id, id === 'cnv_1' ? 'Laura Gómez' : 'Pedro Ruiz'), human_agent_until: null, handoff_reason: null, window_expires_at: new Date(Date.now() + 5 * 3_600_000).toISOString(), window_open: true,
    first_response_seconds: null, account: null, messages: [], events: [], has_more: false, notes: [],
});

let hub: StatusHub;

function phone() {
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('max-width: 767px'), media: q, addEventListener: () => undefined, removeEventListener: () => undefined }));
}

const cache = () => new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });

function mount(at = '/w/ws_1/bandeja', client = cache()) {
    const page = (
        <TooltipProvider>
            <InboxPage />
        </TooltipProvider>
    );
    const router = createMemoryRouter(
        [
            { path: '/w/:workspace/bandeja', element: page },
            { path: '/w/:workspace/bandeja/:conversation', element: page },
        ],
        { initialEntries: [at] },
    );
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return router;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    hub = statusHub();
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'post').mockResolvedValue({});
    vi.spyOn(api, 'put').mockImplementation((_path: string, body?: unknown) => Promise.resolve({ data: hub.save(body as Record<string, unknown>) } as never));
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path === '/api/me') return Promise.resolve(me);
        if (path.endsWith('/inbox/status')) return Promise.resolve({ data: hub.show() });
        const chat = /conversations\/(cnv_\d)(\?|$)/.exec(path);
        if (chat) return Promise.resolve(detail(chat[1] ?? ''));
        if (/inbox\/conversations(\?|$)/.test(path)) return Promise.resolve(list);
        if (path.endsWith('/later')) return Promise.resolve({ reminders: [], scheduled: [], presets: [], window: null });
        return Promise.resolve({ data: [] });
    });
});

afterEach(() => {
    cleanup();
    list.counts = { mine: 0, unassigned: 0, unread: 0 };
    list.accounts = [];
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('arriba de la bandeja en el celular', () => {
    it('mi estado se lee y se cambia ahí mismo, y los avisos y el agente están en «Más» con su nombre', async () => {
        phone();
        const user = userEvent.setup();
        mount();
        const mine = await screen.findByRole('button', { name: 'Tu estado: No disponible' });
        expect(mine).toHaveTextContent('No disponible');
        await user.click(mine);
        await user.click(screen.getByRole('menuitemradio', { name: /^Disponible/ }));
        expect(await screen.findByRole('button', { name: 'Tu estado: Disponible' })).toBeInTheDocument();
        // Ya no hay íconos sueltos sin texto para esto.
        expect(screen.queryByRole('link', { name: /Agente con IA/ })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Más de la bandeja' }));
        const menu = screen.getByRole('menu');
        expect(within(menu).getByRole('menuitem', { name: /Agente con IA/ })).toHaveAttribute('href', '/w/ws_1/bandeja/agente');
        for (const name of ['Sonido y avisos', 'Métricas', 'Ajustes']) {
            expect(within(menu).getByRole('menuitem', { name })).toBeInTheDocument();
        }
    });
});

describe('nadie está disponible', () => {
    it('dice cuántos esperan sin asignar y con un toque quedo disponible', async () => {
        list.counts = { ...list.counts, nobody: 3 };
        const user = userEvent.setup();
        mount();
        expect(await screen.findByText('Nadie está disponible y 3 chats esperan sin asignar.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Ponerme disponible' }));
        await waitFor(() => expect(screen.queryByText(/Nadie está disponible/)).toBeNull());
        expect(screen.getByRole('button', { name: 'Tu estado: Disponible' })).toBeInTheDocument();
        expect(hub.status).toBe('available');
    });

    it('con un canal caído, eso va primero; y sin chats esperando no dice nada', async () => {
        list.counts = { ...list.counts, nobody: 3 };
        list.accounts = [{ id: 'cha_1', channel: 'whatsapp', status: 'error', identity: '+57 300 000 0000' }] as never;
        mount();
        expect(await screen.findByText(/WhatsApp \+57 300 000 0000/)).toBeInTheDocument();
        expect(screen.queryByText(/Nadie está disponible/)).toBeNull();
    });
});

describe('la bandeja con el teclado', () => {
    it('abrir un chat con Intro deja el foco en el chat, y lo primero es ir a la caja de escribir', async () => {
        const user = userEvent.setup();
        mount();
        const row = await screen.findByRole('button', { name: /Laura Gómez/ });
        vi.spyOn(row, 'matches').mockImplementation((selector: string) => selector === ':focus-visible');
        row.focus();
        await user.keyboard('{Enter}');
        const region = await screen.findByRole('region', { name: 'Conversación' });
        await waitFor(() => expect(region).toHaveFocus());
        await user.tab();
        const skip = screen.getByRole('button', { name: 'Ir a la caja de escribir' });
        expect(skip).toHaveFocus();
        const editor = await screen.findByRole('textbox', { name: 'Mensaje' });
        await user.keyboard('{Enter}');
        await waitFor(() => expect(editor).toHaveFocus());
    });

    it('con el mouse no se mueve el foco', async () => {
        const user = userEvent.setup();
        mount();
        const row = await screen.findByRole('button', { name: /Pedro Ruiz/ });
        vi.spyOn(row, 'matches').mockReturnValue(false);
        await user.click(row);
        const region = await screen.findByRole('region', { name: 'Conversación' });
        await screen.findByRole('button', { name: 'Ir a la caja de escribir' });
        expect(region).not.toHaveFocus();
    });
});

describe('el chat pasa a otra persona', () => {
    it('cuando comprueba quién es, el perfil de al lado es el suyo y no el de antes (0.90.0)', async () => {
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('min-width'), media: q, addEventListener: () => undefined, removeEventListener: () => undefined }));
        let who = { id: 'cnt_web', name: 'Visitante de la web', relationship: null };
        const facts = { lifecycle_stage: null, phone: null, city: null, orders_count: 0, revenue_total: '0', rfm_segment: null, points: 0, tier: null, wallet: '0' };
        const answer = vi.mocked(api.get).getMockImplementation();
        vi.mocked(api.get).mockImplementation((path: string, ...rest) => {
            if (/cnv_1\/panel$/.test(path)) {
                return Promise.resolve({ contact: { ...facts, ...who }, orders: [], cart: null, segments: [], last_product_viewed: null, origin: { ad: false, source: null, first_source: null }, lead: null, lead_offer: false, ai_memory: null });
            }
            if (/cnv_1\/highlights$/.test(path)) return Promise.resolve({ kind: 'services', items: [] });
            if (/conversations\/cnv_1$/.test(path)) return Promise.resolve({ ...detail('cnv_1'), channel: 'web', contact: who });
            return answer?.(path, ...rest) ?? Promise.resolve({});
        });
        const client = cache();
        mount('/w/ws_1/bandeja/cnv_1', client);
        const beside = await screen.findByRole('complementary', { name: 'Perfil de la persona' });
        expect(await within(beside).findByText('Visitante de la web')).toBeInTheDocument();
        const asked = (end: string) => vi.mocked(api.get).mock.calls.filter(([path]) => path.endsWith(end)).length;
        const before = asked('cnv_1/highlights');

        who = { id: 'cnt_ana', name: 'Ana Ruiz', relationship: null };
        await client.invalidateQueries({ queryKey: inboxKeys.detail('ws_1', 'cnv_1') });
        expect(await within(beside).findByText('Ana Ruiz')).toBeInTheDocument();
        expect(within(beside).getByRole('link', { name: 'Ver perfil completo' })).toHaveAttribute('href', '/w/ws_1/contactos/cnt_ana');
        // Los destacados también son de la persona; el chat no se vuelve a pedir por eso.
        expect(asked('cnv_1/highlights')).toBeGreaterThan(before);
        expect(asked('conversations/cnv_1')).toBe(2);
    });
});

describe('un chat que ya no existe', () => {
    it('lo dice el chat, una sola vez: la columna del perfil no se abre para repetir el error', async () => {
        // Computador ancho: con un chat, el perfil va al lado.
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('min-width'), media: q, addEventListener: () => undefined, removeEventListener: () => undefined }));
        const answer = vi.mocked(api.get).getMockImplementation();
        vi.mocked(api.get).mockImplementation((path: string, ...rest) =>
            /conversations\/cnv_9(\/|\?|$)/.test(path) ? Promise.reject(new ApiError(404, 'not_found', 'No existe')) : (answer?.(path, ...rest) ?? Promise.resolve({})),
        );
        const router = mount('/w/ws_1/bandeja/cnv_1');
        expect(await screen.findByRole('complementary', { name: 'Perfil de la persona' })).toBeInTheDocument();
        await router.navigate('/w/ws_1/bandeja/cnv_9');
        expect(await screen.findByText('No encontramos este chat')).toBeInTheDocument();
        await waitFor(() => expect(screen.queryByRole('complementary', { name: 'Perfil de la persona' })).toBeNull());
        expect(screen.queryByRole('button', { name: /Reintentar/ })).toBeNull();
    });
});
