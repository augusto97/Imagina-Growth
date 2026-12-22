import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { Composer } from './Composer';
import type { ConversationDetail } from './types';

/* Una nota interna a medias no se abre como respuesta al cliente (0.75.0): al volver al chat sigue siendo una nota. */

const workspace = {
    id: 'ws_1', name: 'Envíos La 14', slug: 'envios', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active',
    role: 'owner', abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'manageMarketing'], capabilities: { store: true, services: false }, business_type: 'store', requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co' }, workspaces: [workspace], require_two_factor: false } as unknown as Me;

const chat = (id: string) =>
    ({
        id, contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null }, channel: 'whatsapp', window_state: 'open', human_agent_until: null, status: 'open', assignee: null, labels: [],
        intent: null, ai_mode: 'auto', handoff_reason: null, unread_count: 0, last_message_at: new Date().toISOString(), awaiting_since: null, window_open: true,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(), first_response_seconds: null, preview: null, messages: [], has_more: false, notes: [],
        account: { name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, media_types: ['image'], options_as: 'buttons' },
    }) as unknown as ConversationDetail;

function open(id: string) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <Composer c={chat(id)} agentOn />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path === '/api/me' ? me : path.endsWith('/inbox/quick-replies') ? { data: [] } : path.endsWith('/later') ? { reminders: [], scheduled: [], presets: [] } : {}),
    );
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('borrador con su modo', () => {
    it('una nota a medias vuelve como nota y no se le puede mandar al cliente', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        const first = open('cnv_nota');
        await userEvent.click(screen.getByRole('tab', { name: 'Nota interna' }));
        await userEvent.type(screen.getByRole('textbox'), 'No le den más descuento');
        first.unmount();

        open('cnv_nota');
        expect(screen.getByRole('textbox')).toHaveValue('No le den más descuento');
        expect(screen.queryByRole('button', { name: 'Enviar' })).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Agregar nota' }));
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(post.mock.calls.map(([path]) => path)).toEqual([expect.stringMatching(/\/notes$/)]);
    });

    it('una instrucción para la IA vuelve como instrucción, y una respuesta, como respuesta', async () => {
        const first = open('cnv_ia');
        await userEvent.click(screen.getByRole('tab', { name: 'Nota interna' }));
        await userEvent.click(screen.getByRole('button', { name: /Para la IA/ }));
        await userEvent.type(screen.getByRole('textbox'), 'Ofrécele el envío gratis');
        first.unmount();
        const again = open('cnv_ia');
        expect(screen.getByRole('button', { name: 'Dar a la IA' })).toBeInTheDocument();
        again.unmount();

        const reply = open('cnv_cliente');
        await userEvent.type(screen.getByRole('textbox'), 'Hola, ya te confirmo');
        reply.unmount();
        open('cnv_cliente');
        expect(screen.getByRole('textbox')).toHaveValue('Hola, ya te confirmo');
        expect(screen.getByRole('button', { name: 'Enviar' })).toBeInTheDocument();
    });
});
