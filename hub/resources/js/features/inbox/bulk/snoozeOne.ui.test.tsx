import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ChatHeader } from '../ChatPane';
import { chat } from '../mentions/mentions.fixtures';
import type { ConversationDetail } from '../types';

/* «Posponer» el chat que está abierto (0.88.0): dejarlo en espera con una hora, desde el menú del estado o desde «Más» en el celular. */

const workspace = {
    id: 'ws_1', name: 'Envíos La 14', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'agent', abilities: ['viewWorkspace', 'useInbox'],
    capabilities: { store: true, services: false },
} as unknown as Workspace;
const me = { user: { id: 'usr_ana', name: 'Ana Ruiz', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const answers = () =>
    vi.spyOn(api, 'post').mockImplementation((path: string) =>
        Promise.resolve(path.endsWith('/undo') ? { undone: 1, kept: 0 } : { done: 1, skipped: [], missing: [], undo: 'tok_1', queued: 0, until: '2026-11-18T14:00:00+00:00' }),
    );
let post: ReturnType<typeof answers>;
const toasts = () => useToasts.getState().toasts.map((x) => [x.title, x.description].filter(Boolean).join(' | '));

function mount(over: Partial<ConversationDetail> = {}) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <ChatHeader c={chat({ id: 'cnv_1', status: 'open', mention: null, ...over })} onBack={vi.fn()} onTogglePanel={vi.fn()} panelOpen={false} onOpenPrefs={vi.fn()} />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    vi.useFakeTimers({ now: new Date('2026-11-17T20:00:00Z'), shouldAdvanceTime: true });
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path === '/api/me') return Promise.resolve(me);
        if (path.endsWith('/inbox/settings')) return Promise.resolve({ close: { mode: 'skip', outcomes: [], archived: [] } });
        if (path.endsWith('/later')) return Promise.resolve({ data: { reminders: [], scheduled: [], max_days: 30, timezone: 'America/Bogota', presets: [{ key: 'in_1h', at: '2026-11-17T21:00:00Z' }, { key: 'tomorrow_9', at: '2026-11-18T14:00:00Z' }] } });
        return Promise.resolve({ data: [] });
    });
    post = answers();
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.useRealTimers();
});

const user = () => userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
const status = () => screen.getByRole('button', { name: /^Estado/ });

describe('posponer el chat abierto', () => {
    it('desde el estado: tocar una hora ya lo pospone, dice cuándo vuelve y se deshace', async () => {
        mount();
        const u = user();
        await u.click(status());
        await screen.findByRole('menuitem', { name: /Posponer/ });
        expect(screen.getAllByRole('menuitem').map((m) => /^(Abierta|En espera|Posponer|Cerrada)/.exec(m.textContent)?.[0])).toEqual(['Abierta', 'En espera', 'Posponer', 'Cerrada']);
        await u.click(screen.getByRole('menuitem', { name: /Posponer.*Vuelve solo a la hora que elijas/ }));
        const dialog = await screen.findByRole('dialog', { name: 'Posponer el chat' });
        expect(dialog).toHaveTextContent('Vuelve solo a esa hora, o antes si el cliente escribe.');
        const tomorrow = await within(dialog).findByRole('button', { name: /Mañana a las 9/ });
        await waitFor(() => expect(tomorrow).toHaveTextContent(/9:00/));
        await u.click(tomorrow);
        await waitFor(() => expect(post.mock.calls[0]).toEqual(['/api/w/ws_1/inbox/bulk', expect.objectContaining({ action: 'snooze', preset: 'tomorrow_9', conversations: ['cnv_1'] })]));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(toasts()[0]).toMatch(/^Pospuesto: vuelve mañana a las 9:00/);
        act(() => useToasts.getState().toasts[0]?.action?.onClick());
        await waitFor(() => expect(post.mock.calls[1]).toEqual(['/api/w/ws_1/inbox/bulk/undo', { token: 'tok_1' }]));
        await waitFor(() => expect(toasts()).toContain('1 chat volvió a como estaba'));
    });

    it('con otra fecha y hora, hace falta escribirla completa', async () => {
        mount();
        const u = user();
        await u.click(status());
        await u.click(await screen.findByRole('menuitem', { name: /Posponer/ }));
        const dialog = await screen.findByRole('dialog', { name: 'Posponer el chat' });
        await u.click(within(dialog).getByRole('button', { name: /Otra fecha/ }));
        const go = within(dialog).getByRole('button', { name: 'Posponer' });
        expect(go).toBeDisabled();
        fireEvent.change(within(dialog).getByLabelText('Fecha y hora, en la hora de tu negocio'), { target: { value: '2026-11-20T15:30' } });
        await u.click(go);
        await waitFor(() => expect(post.mock.calls[0]?.[1]).toMatchObject({ action: 'snooze', at: '2026-11-20T15:30' }));
    });

    it('si no se pudo, dice por qué y no ofrece deshacer', async () => {
        post.mockResolvedValueOnce({ done: 0, skipped: [{ reason: 'taken', count: 1 }], missing: [], undo: null, queued: 0 });
        mount();
        const u = user();
        await u.click(status());
        await u.click(await screen.findByRole('menuitem', { name: /Posponer/ }));
        await u.click(await screen.findByRole('button', { name: /En una hora/ }));
        await waitFor(() => expect(toasts()).toEqual(['No cambió ningún chat | Lo tomó otra persona.']));
        expect(useToasts.getState().toasts[0]?.action).toBeUndefined();

        // Un fallo se dice y deja el diálogo para volver a intentar.
        useToasts.setState({ toasts: [] });
        post.mockRejectedValueOnce(new ApiError(422, 'validation', 'Esa hora ya pasó. Elige otra.', {}));
        await u.click(status());
        await u.click(await screen.findByRole('menuitem', { name: /Posponer/ }));
        await u.click(await screen.findByRole('button', { name: /En una hora/ }));
        await waitFor(() => expect(toasts()).toEqual(['Esa hora ya pasó. Elige otra.']));
        expect(screen.getByRole('dialog', { name: 'Posponer el chat' })).toBeInTheDocument();
    });

    it('uno cerrado no se pospone', async () => {
        mount({ status: 'closed' });
        const u = user();
        await u.click(status());
        expect(await screen.findByRole('menuitem', { name: /Abierta/ })).toBeInTheDocument();
        expect(screen.queryByRole('menuitem', { name: /Posponer/ })).toBeNull();
    });

    it('en «Más», para el celular, también está', async () => {
        mount();
        const u = user();
        await u.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        await u.click(await screen.findByRole('menuitem', { name: 'Posponer' }));
        expect(await screen.findByRole('dialog', { name: 'Posponer el chat' })).toBeInTheDocument();
    });
});
