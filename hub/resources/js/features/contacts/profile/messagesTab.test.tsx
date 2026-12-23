import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import type { ContactMessage, MessageChannel } from '@/features/channels/api';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { MessagesTab } from './MessagesTab';

/* La pestaña «Mensajes» del perfil con cualquier canal (0.84.0, K26): con uno del chat de la web se caía todo el perfil. */

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', settings: {}, abilities: [] } as unknown as Workspace;

const message = (channel: string): ContactMessage => ({
    id: `msg_${channel}`,
    direction: 'in',
    channel: channel as MessageChannel,
    kind: 'service',
    source_type: 'inbox',
    source_name: null,
    status: 'received',
    preview: `Escrito por ${channel}`,
    button_payload: null,
    failed_reason: null,
    cost_estimated: null,
    created_at: '2026-12-01T15:00:00Z',
    sent_at: null,
    delivered_at: null,
    read_at: null,
    opened_at: null,
    clicked_at: null,
    replied_at: null,
});

function mount(channels: string[]) {
    vi.spyOn(api, 'get').mockResolvedValue({ data: channels.map(message), meta: { total: channels.length, page: 1, last_page: 1 } });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <MessagesTab contactId="ct_1" />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('mensajes del perfil', () => {
    it.each([
        ['whatsapp', 'WhatsApp'],
        ['web', 'Chat de la web'],
        ['messenger', 'Messenger'],
        ['instagram', 'Instagram'],
        ['linkedin', 'LinkedIn'],
        ['email', 'Correo'],
        ['sms', 'SMS'],
        ['push', 'Aviso del navegador'],
    ])('muestra uno de %s con su canal', async (channel, name) => {
        mount([channel]);
        expect(await screen.findByText(`Escrito por ${channel}`)).toBeTruthy();
        expect(screen.getByRole('img', { name })).toBeTruthy();
    });

    it('un canal que la pantalla todavía no conoce no la tumba', async () => {
        mount(['canal_nuevo', 'whatsapp']);
        expect(await screen.findByText('Escrito por canal_nuevo')).toBeTruthy();
        expect(screen.getByText('Escrito por whatsapp')).toBeTruthy();
    });
});
