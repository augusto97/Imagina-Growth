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
import { ChatMessages } from './ChatMessages';
import type { ChatAttachment, ChatMessage, ConversationDetail } from './types';

/* Un archivo de Imagina Whats que no se pudo guardar (0.23.4): la burbuja dice por qué y deja volver a intentar,
 * en lugar de quedarse en «La IA está mirando el archivo…». */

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

function message(attachment: ChatAttachment, at = new Date().toISOString(), vision: ChatMessage['vision'] = { status: 'failed', reason: 'download' }): ChatMessage {
    return {
        id: 'msg_1',
        direction: 'in',
        kind: 'service',
        source: 'inbound',
        type: 'image',
        text: null,
        edited: false,
        template: null,
        status: 'received',
        author: null,
        attachments: [attachment],
        failed_reason: null,
        media_url: null,
        vision,
        at,
        delivered_at: null,
        read_at: null,
    };
}

function chat(attachment: ChatAttachment, at?: string, vision?: ChatMessage['vision']): ConversationDetail {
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
        window_expires_at: null,
        window_open: true,
        first_response_seconds: null,
        preview: null,
        messages: [message(attachment, at, vision)],
        has_more: false,
        notes: [],
    } as unknown as ConversationDetail;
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

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : {}));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('un archivo que no se pudo guardar', () => {
    it('dice el motivo con el servidor y vuelve a intentar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true, key: 'download' });
        const user = userEvent.setup();
        render(wrap(<ChatMessages c={chat({ id: 'att_1', kind: 'image', mime: 'image/jpeg', caption: null, ready: false, problem: { code: 'http', status: 403, host: 'whats.imagina.cloud' } })} />));

        expect(screen.getByText(/no se pudo guardar aquí/)).toBeTruthy();
        expect(screen.getByText('whats.imagina.cloud respondió 403.')).toBeTruthy();
        expect(screen.queryByText(/está mirando/)).toBeNull();

        await user.click(screen.getByRole('button', { name: 'Volver a intentar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/attachments/att_1/understand'));
    });

    it('al permiso que falta en la clave lo nombra', () => {
        render(wrap(<ChatMessages c={chat({ id: 'att_1', kind: 'audio', mime: 'audio/ogg', caption: null, ready: false, problem: { code: 'key_permission', status: 403, host: 'whats.imagina.cloud' } })} />));
        expect(screen.getByText(/le falta el permiso de leer mensajes \(wa\.read\)/)).toBeTruthy();
    });

    it('lo que pesa demasiado no ofrece volver a intentar', () => {
        render(wrap(<ChatMessages c={chat({ id: 'att_1', kind: 'video', mime: 'video/mp4', caption: null, ready: false, problem: { code: 'too_large' } })} />));
        expect(screen.getByText('Pesa más de 16 MB: míralo en la app.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Volver a intentar' })).toBeNull();
    });
});

describe('un archivo que quedó trabado antes de la 0.23.4', () => {
    it('deja de decir que la IA lo está mirando y ofrece volver a intentar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true, key: 'vision' });
        const user = userEvent.setup();
        const hourAgo = new Date(Date.now() - 3_600_000).toISOString();
        render(wrap(<ChatMessages c={chat({ id: 'att_9', kind: 'image', mime: 'image/jpeg', caption: null, ready: false, problem: null }, hourAgo, { status: 'pending' })} />));

        expect(screen.queryByText(/está mirando/)).toBeNull();
        expect(screen.getByText('No se pudo bajar el archivo.')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Volver a intentar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/attachments/att_9/understand'));
        await waitFor(() => expect(screen.getByText(/guardándose…/)).toBeTruthy());
    });

    it('recién llegado sigue «guardándose…» y la IA mirando', () => {
        render(wrap(<ChatMessages c={chat({ id: 'att_9', kind: 'image', mime: 'image/jpeg', caption: null, ready: false, problem: null }, undefined, { status: 'pending' })} />));
        expect(screen.getByText(/guardándose…/)).toBeTruthy();
        expect(screen.getByText(/está mirando/)).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Volver a intentar' })).toBeNull();
    });
});
