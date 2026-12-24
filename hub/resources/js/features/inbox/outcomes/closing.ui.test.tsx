import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ChatHeader } from '../ChatPane';
import type { ConversationDetail } from '../types';
import { CloseButton } from './CloseButton';
import { CloseSheet } from './CloseSheet';
import { useClosing } from './closing';
import type { CloseSettings, OutcomeProposal } from './types';

/* Cerrar un chat con un resultado (0.88.0, docs/diseno/equipo-en-orden.md §4): `E` y `Enter`, dos toques con el dedo, y la lista nunca
 * espera a la IA. */

const workspace = (role: 'owner' | 'agent' = 'owner') =>
    ({
        id: 'ws_1',
        name: 'Clínica Sonrisa',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role,
        abilities: role === 'owner' ? ['viewWorkspace', 'useInbox', 'manageInbox', 'viewAllContacts'] : ['viewWorkspace', 'useInbox'],
        capabilities: { store: false, services: true },
        requires_two_factor: false,
    }) as unknown as Workspace;

const me = (ws: Workspace) => ({ user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@growth.test', locale: 'es-CO' }, workspaces: [ws], require_two_factor: false });

const chat = {
    id: 'cnv_1',
    contact: { id: 'cnt_1', name: 'Carlos Ruiz', relationship: null },
    channel: 'whatsapp',
    window_state: 'open',
    human_agent_until: null,
    status: 'open',
    assignee: { id: 'usr_1', name: 'Laura Gómez' },
    labels: [],
    intent: null,
    ai_mode: 'off',
    ai_hold: null,
    handoff_reason: null,
    unread_count: 0,
    last_message_at: new Date().toISOString(),
    awaiting_since: null,
    window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
    window_open: true,
    first_response_seconds: null,
    preview: null,
    ai_agent: null,
    messages: [],
    has_more: false,
    notes: [],
    outcome: null,
} as unknown as ConversationDetail;

const LIST: CloseSettings = {
    mode: 'ask',
    outcomes: [
        { key: 'sold', name: 'Vendido', color: 'green' },
        { key: 'quoted', name: 'Cotizado', color: 'blue' },
        { key: 'expensive', name: 'Muy caro', color: 'orange' },
        { key: 'no_reply', name: 'No respondió', color: 'gray' },
    ],
    archived: [{ key: 'resolved', name: 'Resuelto', color: 'purple' }],
};

type Later<T> = T | Promise<T>;

function hub({ close = LIST, facts = { proposed: null, why: null, ai: false }, ai = { proposed: null, why: null } }: { close?: CloseSettings | null; facts?: Later<OutcomeProposal>; ai?: Later<OutcomeProposal> } = {}) {
    const get = vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path === '/api/me') return Promise.resolve(me(workspace()));
        if (path.endsWith('/inbox/settings')) return close ? Promise.resolve({ auto_assign: false, rules: [], close }) : new Promise(() => undefined);
        if (path.endsWith('/outcome')) return Promise.resolve(facts);
        return Promise.resolve({ data: [] });
    });
    const post = vi.spyOn(api, 'post').mockImplementation((path: string) => Promise.resolve(path.endsWith('/outcome/ai') ? ai : {}));
    const patch = vi.spyOn(api, 'patch').mockImplementation((_path: string, body: unknown) => {
        const { status, outcome } = body as { status?: string; outcome?: string | null };
        const found = [...LIST.outcomes, ...LIST.archived].find((o) => o.key === outcome) ?? null;
        return Promise.resolve({ ...chat, status: status ?? 'closed', outcome: found });
    });
    const put = vi.spyOn(api, 'put').mockImplementation((_path: string, body: unknown) =>
        Promise.resolve({ mode: (body as CloseSettings).mode, outcomes: LIST.outcomes.map((o) => ({ ...o, archived: false, factory: true, factory_name: o.name, used: true })), colors: [], limits: { active: 8, name: 24 } }),
    );
    return { get, post, patch, put };
}

async function show({ over = {}, role = 'owner', node }: { over?: Partial<ConversationDetail>; role?: 'owner' | 'agent'; node?: (c: ConversationDetail) => ReactNode } = {}) {
    const ws = workspace(role);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    client.setQueryData(['me'], me(ws));
    const c = { ...chat, ...over };
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me: me(ws) } as never}>
                    <TooltipProvider>
                        {node ? node(c) : <ChatHeader c={c} onBack={vi.fn()} onTogglePanel={vi.fn()} panelOpen={false} onOpenPrefs={vi.fn()} />}
                        <CloseSheet me="usr_1" />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    await waitFor(() => expect(client.isFetching()).toBe(0)).catch(() => undefined);
    return c;
}

const press = (c: ConversationDetail) => act(() => useClosing.getState().ask(c, 'menu'));
const toasts = () => useToasts.getState().toasts;
const PATCH = '/api/w/ws_1/inbox/conversations/cnv_1';

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    act(() => useClosing.getState().done());
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('cerrar con el teclado', () => {
    it('`E` pregunta, lo que dicen los datos queda marcado y `Enter` lo cierra así, con «Deshacer»', async () => {
        const { patch, post } = hub({ facts: { proposed: 'sold', why: 'paid', ai: false } });
        press(await show());
        const sold = await screen.findByRole('menuitem', { name: /Vendido/ });
        await waitFor(() => expect(sold).toHaveFocus());
        expect(sold).toHaveTextContent('Propuesto');
        expect(screen.getByText('Propuesto: ya pagó desde este chat.')).toBeInTheDocument();
        await userEvent.keyboard('{Enter}');
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed', outcome: 'sold' }));
        await waitFor(() => expect(toasts()[0]).toMatchObject({ title: 'Chat cerrado: Vendido', action: { label: 'Deshacer' } }));
        expect(patch).toHaveBeenCalledTimes(1);
        // Los datos ya lo decían: no se gasta el cupo de la IA.
        expect(post).not.toHaveBeenCalled();
    });

    it('un `Enter` antes de saber qué proponer se cumple cuando llega, y nunca marca el primero', async () => {
        let answer: (p: OutcomeProposal) => void = () => undefined;
        const { patch } = hub({ facts: new Promise<OutcomeProposal>((resolve) => (answer = resolve)) });
        press(await show());
        const sold = await screen.findByRole('menuitem', { name: 'Vendido' });
        expect(sold).not.toHaveFocus();
        await userEvent.keyboard('{Enter}');
        expect(patch).not.toHaveBeenCalled();
        act(() => answer({ proposed: 'quoted', why: 'quoted', ai: false }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed', outcome: 'quoted' }));
        expect(patch).toHaveBeenCalledTimes(1);
    });

    it('si nada lo dice, `Enter` cierra sin resultado', async () => {
        const { patch } = hub();
        press(await show());
        await waitFor(() => expect(screen.getByRole('menuitem', { name: 'Cerrar sin resultado' })).toHaveFocus());
        await userEvent.keyboard('{Enter}');
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed', outcome: null }));
        await waitFor(() => expect(toasts()[0]?.title).toBe('Chat cerrado'));
    });

    it('la lista sirve mientras la IA lee; si nadie se ha movido, lo suyo queda marcado', async () => {
        let answer: (p: OutcomeProposal) => void = () => undefined;
        const { patch, post } = hub({ facts: { proposed: null, why: null, ai: true }, ai: new Promise<OutcomeProposal>((resolve) => (answer = resolve)) });
        press(await show());
        await waitFor(() => expect(screen.getByRole('menuitem', { name: 'Cerrar sin resultado' })).toHaveFocus());
        await waitFor(() => expect(post).toHaveBeenCalledWith(`${PATCH}/outcome/ai`));
        expect(screen.getByText('La IA está leyendo el chat…')).toBeInTheDocument();
        act(() => answer({ proposed: 'expensive', why: 'ai' }));
        const expensive = screen.getByRole('menuitem', { name: /Muy caro/ });
        await waitFor(() => expect(expensive).toHaveFocus());
        // Justo cuando cambió, ese `Enter` era para lo que se estaba leyendo.
        fireEvent.keyDown(expensive, { key: 'Enter' });
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed', outcome: null }));
        expect(patch).toHaveBeenCalledTimes(1);
    });

    it('si la persona ya se movió por la lista, lo que diga la IA no le quita el lugar', async () => {
        let answer: (p: OutcomeProposal) => void = () => undefined;
        const { patch, post } = hub({ facts: { proposed: null, why: null, ai: true }, ai: new Promise<OutcomeProposal>((resolve) => (answer = resolve)) });
        press(await show());
        await waitFor(() => expect(screen.getByRole('menuitem', { name: 'Cerrar sin resultado' })).toHaveFocus());
        await userEvent.keyboard('{ArrowUp}');
        expect(screen.getByRole('menuitem', { name: 'No respondió' })).toHaveFocus();
        await waitFor(() => expect(post).toHaveBeenCalled());
        act(() => answer({ proposed: 'sold', why: 'ai' }));
        expect(await screen.findByText('Lo propone la IA, que leyó el chat.')).toBeInTheDocument();
        expect(screen.getByRole('menuitem', { name: 'No respondió' })).toHaveFocus();
        await userEvent.keyboard('{Enter}');
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed', outcome: 'no_reply' }));
    });

    it('quien cierra de una vez no gasta el cupo de la IA', async () => {
        const { patch, post } = hub({ facts: { proposed: null, why: null, ai: true } });
        press(await show());
        await waitFor(() => expect(screen.getByRole('menuitem', { name: 'Cerrar sin resultado' })).toHaveFocus());
        await userEvent.keyboard('{Enter}');
        await waitFor(() => expect(patch).toHaveBeenCalled());
        await new Promise((resolve) => setTimeout(resolve, 400));
        expect(post).not.toHaveBeenCalled();
    });

    it('obligatorio: no ofrece cerrar sin resultado y, sin propuesta, `Enter` no elige por la persona', async () => {
        const { patch } = hub({ close: { ...LIST, mode: 'required' } });
        press(await show());
        expect(await screen.findByText('Elige uno para cerrar el chat.')).toBeInTheDocument();
        expect(screen.queryByRole('menuitem', { name: 'Cerrar sin resultado' })).toBeNull();
        expect(screen.queryByRole('menuitem', { name: 'No preguntar más' })).toBeNull();
        await userEvent.keyboard('{Enter}');
        expect(screen.getByRole('menu')).toBeInTheDocument();
        await userEvent.keyboard('{ArrowDown}{ArrowDown}{Enter}');
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed', outcome: 'quoted' }));
        expect(patch).toHaveBeenCalledTimes(1);
    });

    it('Escape no cierra el chat y el teclado vuelve a donde estaba', async () => {
        const { patch } = hub({ facts: { proposed: 'sold', why: 'paid', ai: false } });
        const c = await show();
        const back = screen.getByRole('button', { name: 'Volver a la lista' });
        back.focus();
        press(c);
        await waitFor(() => expect(screen.getByRole('menuitem', { name: /Vendido/ })).toHaveFocus());
        await userEvent.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
        expect(useClosing.getState().asked).toBeNull();
        expect(patch).not.toHaveBeenCalled();
        await waitFor(() => expect(back).toHaveFocus());
    });
});

describe('cerrar con el mouse', () => {
    it('son dos clics: el estado y el resultado, juntos en el mismo menú', async () => {
        const { patch } = hub();
        await show();
        await userEvent.click(screen.getByRole('button', { name: 'Estado de la conversación: Abierta' }));
        expect(screen.getByRole('menuitem', { name: /En espera/ })).toBeInTheDocument();
        expect(screen.getByText('Cerrar: ¿cómo terminó?')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('menuitem', { name: 'Cotizado' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed', outcome: 'quoted' }));
    });

    it('sin preguntar, «Cerrada» lo cierra de una vez', async () => {
        const { patch } = hub({ close: { ...LIST, mode: 'skip' } });
        await show();
        await userEvent.click(screen.getByRole('button', { name: 'Estado de la conversación: Abierta' }));
        expect(screen.queryByText(/cómo terminó/i)).toBeNull();
        await userEvent.click(screen.getByRole('menuitem', { name: /Cerrada/ }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed' }));
    });

    it('con la familia o un proveedor no hay nada que contar: se cierra y ya', async () => {
        const { patch } = hub();
        await show({ over: { contact: { id: 'cnt_1', name: 'Mamá', relationship: 'personal' } } });
        await userEvent.click(screen.getByRole('button', { name: 'Estado de la conversación: Abierta' }));
        expect(screen.queryByText(/cómo terminó/i)).toBeNull();
        await userEvent.click(screen.getByRole('menuitem', { name: /Cerrada/ }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed' }));
    });

    it('uno cerrado dice cómo terminó y se corrige ahí mismo, con «Deshacer»', async () => {
        const { patch } = hub();
        await show({ over: { status: 'closed', outcome: { key: 'quoted', name: 'Cotizado', color: 'blue' } } });
        await userEvent.click(screen.getByRole('button', { name: 'Estado de la conversación: Cerrada, Cotizado' }));
        expect(within(screen.getByRole('menuitem', { name: /Cotizado/ })).getByLabelText('Así terminó')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('menuitem', { name: 'Vendido' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { outcome: 'sold' }));
        await waitFor(() => expect(toasts()[0]?.title).toBe('Ahora dice que terminó así: Vendido'));
        act(() => toasts()[0]?.action?.onClick());
        await waitFor(() => expect(patch).toHaveBeenLastCalledWith(PATCH, { outcome: 'quoted' }));
    });
});

describe('«No preguntar más»', () => {
    it('quien administra lo apaga ahí mismo, el chat se cierra y se puede volver a prender', async () => {
        const { patch, put } = hub();
        press(await show());
        await userEvent.click(await screen.findByRole('menuitem', { name: 'No preguntar más' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/inbox/outcomes', { mode: 'skip' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed', outcome: null }));
        // Un solo aviso para las dos cosas.
        await waitFor(() => expect(toasts()).toHaveLength(1));
        expect(toasts()[0]).toMatchObject({ title: 'Chat cerrado. Ya no se pregunta cómo terminan', action: { label: 'Volver a preguntar' } });
        act(() => toasts()[0]?.action?.onClick());
        await waitFor(() => expect(put).toHaveBeenLastCalledWith('/api/w/ws_1/inbox/outcomes', { mode: 'ask' }));
    });

    it('un asesor no lo ve: es de todo el equipo', async () => {
        hub();
        press(await show({ role: 'agent' }));
        expect(await screen.findByRole('menuitem', { name: 'Vendido' })).toBeInTheDocument();
        expect(screen.queryByRole('menuitem', { name: 'No preguntar más' })).toBeNull();
        expect(screen.queryByRole('menuitem', { name: 'Cambiar esta lista' })).toBeNull();
    });
});

describe('cerrar con el dedo', () => {
    const phone = () => vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('max-width: 767px'), addEventListener: vi.fn(), removeEventListener: vi.fn() }));

    it('dos toques: «Cerrar» al lado del editor y el resultado en la hoja de abajo', async () => {
        phone();
        const { patch } = hub({ facts: { proposed: 'sold', why: 'paid', ai: false } });
        await show({ node: (c) => <CloseButton c={c} /> });
        await userEvent.click(screen.getByRole('button', { name: 'Cerrar el chat' }));
        const sheet = await screen.findByRole('dialog', { name: '¿Cómo terminó el chat de Carlos Ruiz?' });
        expect(await within(sheet).findByText('Propuesto: ya pagó desde este chat.')).toBeInTheDocument();
        // Nada queda enfocado como si ya estuviera elegido.
        expect(within(sheet).getByRole('button', { name: /Vendido/ })).not.toHaveFocus();
        await userEvent.click(within(sheet).getByRole('button', { name: 'Muy caro' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed', outcome: 'expensive' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('sin preguntar, un toque', async () => {
        phone();
        const { patch } = hub({ close: { ...LIST, mode: 'skip' } });
        await show({ node: (c) => <CloseButton c={c} /> });
        await userEvent.click(screen.getByRole('button', { name: 'Cerrar el chat' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith(PATCH, { status: 'closed' }));
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('si los ajustes no han llegado y el negocio lo pide, el hub lo dice y ahí se pregunta', async () => {
        phone();
        const { patch } = hub({ close: null });
        patch.mockRejectedValueOnce(new ApiError(422, 'validation', 'Elige cómo terminó el chat para cerrarlo.', { outcome: 'Elige cómo terminó el chat para cerrarlo.' }));
        await show({ node: (c) => <CloseButton c={c} /> });
        await userEvent.click(screen.getByRole('button', { name: 'Cerrar el chat' }));
        expect(await screen.findByRole('dialog', { name: '¿Cómo terminó el chat de Carlos Ruiz?' })).toBeInTheDocument();
        expect(toasts()).toHaveLength(0);
    });
});
