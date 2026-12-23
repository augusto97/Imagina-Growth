import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { Composer } from './Composer';
import type { ConversationDetail } from './types';
import { useUnsentStore } from './unsent';

/* Una plantilla que todavía no puede salir (0.84.0, auditoría C22): el diálogo se queda abierto, dice por qué y desde cuándo, y la
 * deja programada para esa hora. Antes salía un aviso con «2026-11-23T12:00:00+00:00» y había que volver al otro día. */

const workspace = {
    id: 'ws_1', name: 'Negocio de prueba', slug: 'prueba', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active',
    role: 'owner', abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace'], capabilities: { store: true, services: true }, requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño' }, workspaces: [], require_two_factor: false } as never;
const WHY = 'Los domingos no salen mensajes comerciales. Puede salir desde el lunes 23 de noviembre a las 7:00 a. m.';
const templates = [
    { id: 'tpl_1', name: 'Promo', category: 'marketing', variables: ['1'], preview: null },
    { id: 'tpl_2', name: 'Tu pedido', category: 'utility', variables: [], preview: null },
];

let posts: { path: string; body: Record<string, unknown> }[] = [];
let count = 0;

function mount(windowOpen: boolean) {
    count += 1;
    const c = {
        id: `cnv_ny${count}`, contact: { id: `ct_${count}`, name: 'Laura Gómez', relationship: null }, channel: 'whatsapp', window_state: windowOpen ? 'open' : 'closed', human_agent_until: null, status: 'open',
        assignee: null, labels: [], intent: null, ai_mode: 'off', ai_hold: null, handoff_reason: null, unread_count: 0, last_message_at: null, awaiting_since: null,
        window_expires_at: windowOpen ? new Date(Date.now() + 72_000_000).toISOString() : null, window_open: windowOpen, first_response_seconds: null, preview: null, has_more: false, notes: [], events: [], messages: [],
        account: { name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, media_types: ['image'], options_as: 'buttons', max_text: 4096, text_bytes: false, max_caption: 1024 },
    } as unknown as ConversationDetail;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <Composer c={c} />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return c;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    posts = [];
    useToasts.setState({ toasts: [] });
    useUnsentStore.setState({ chats: {} });
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path === '/api/me' ? me : path.endsWith('/later') ? { data: { reminders: [], scheduled: [], presets: [] } } : path.includes('/inbox/templates') ? { data: templates } : { data: [] }),
    );
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        posts.push({ path, body: body as Record<string, unknown> });
        if (path.endsWith('/scheduled')) return Promise.resolve({ data: { id: 'ism_1', at: '2026-11-23T12:00:00Z', local: '2026-11-23T07:00', message: 'Sale el lunes 23 de noviembre a las 7:00 a. m.' } });
        return Promise.reject(new ApiError(409, 'conflict', WHY, {}, { status: 'deferred', reason: 'sunday', message: WHY, until: '2026-11-23T12:00:00+00:00', until_local: '2026-11-23T07:00' }));
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('una plantilla que todavía no puede salir', () => {
    it('dice por qué y desde cuándo sin cerrar el diálogo, y queda programada para esa hora con lo que se escribió', async () => {
        const user = userEvent.setup();
        const c = mount(false);
        await user.click(await screen.findByRole('button', { name: 'Promo' }));
        const dialog = await screen.findByRole('dialog');
        await user.type(within(dialog).getByLabelText(/1/), 'Laura');
        await user.click(within(dialog).getByRole('button', { name: 'Enviar' }));

        expect(await within(dialog).findByText(WHY)).toBeTruthy();
        expect(useToasts.getState().toasts).toEqual([]); // se lee ahí mismo, no en un aviso que se va

        await user.click(within(dialog).getByRole('button', { name: 'Programar para esa hora' }));
        await waitFor(() => expect(posts.at(-1)?.path).toBe(`/api/w/ws_1/inbox/conversations/${c.id}/scheduled`));
        expect(posts.at(-1)?.body).toEqual({ at: '2026-11-23T07:00', type: 'template', template_id: 'tpl_1', variables: { 1: 'Laura' } });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(useToasts.getState().toasts.at(-1)).toMatchObject({ title: 'Mensaje programado', description: 'Sale el lunes 23 de noviembre a las 7:00 a. m.' });
    });

    it('al elegir otra plantilla, lo que decía de la anterior se quita', async () => {
        const user = userEvent.setup();
        mount(false);
        await user.click(await screen.findByRole('button', { name: 'Promo' }));
        const dialog = await screen.findByRole('dialog');
        await user.click(within(dialog).getByRole('button', { name: 'Enviar' }));
        expect(await within(dialog).findByText(WHY)).toBeTruthy();

        await user.selectOptions(within(dialog).getByRole('combobox'), 'tpl_2');
        expect(within(dialog).queryByText(WHY)).toBeNull();
        expect(within(dialog).queryByRole('button', { name: 'Programar para esa hora' })).toBeNull();
    });
});
