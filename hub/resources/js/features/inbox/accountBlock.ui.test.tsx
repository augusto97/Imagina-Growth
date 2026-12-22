import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { Composer } from './Composer';
import { accountBlock } from './lib';
import type { ConversationDetail, InboxAccountStatus } from './types';
import { noReplyFix } from './understanding';

/* Un número en pausa, desconectado o reconectándose: el editor dice por qué no deja enviar (0.75.0). */

const space = (abilities: string[]) =>
    ({
        id: 'ws_1', name: 'Envíos La 14', slug: 'envios', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active',
        role: 'owner', abilities, capabilities: { store: true, services: false }, business_type: 'store', requires_two_factor: false,
    }) as unknown as Workspace;

const chat = (status: InboxAccountStatus | undefined, over: Partial<ConversationDetail> = {}) =>
    ({
        id: `cnv_${status ?? 'viejo'}`, contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null }, channel: 'whatsapp', window_state: 'open', human_agent_until: null, status: 'open', assignee: null,
        labels: [], intent: null, ai_mode: 'auto', handoff_reason: null, unread_count: 0, last_message_at: new Date().toISOString(), awaiting_since: null, window_open: true,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(), first_response_seconds: null, preview: null, messages: [], has_more: false, notes: [],
        account: { status, name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, media_types: ['image'], options_as: 'buttons' },
        ...over,
    }) as unknown as ConversationDetail;

function show(c: ConversationDetail, abilities = ['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace']) {
    const workspace = space(abilities);
    const me = { user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co' }, workspaces: [workspace], require_two_factor: false } as unknown as Me;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <Composer c={c} agentOn />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path === '/api/me' ? { user: { id: 'usr_1' }, workspaces: [] } : path.endsWith('/inbox/quick-replies') ? { data: [] } : path.endsWith('/later') ? { reminders: [], scheduled: [], presets: [] } : {}),
    );
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('El editor con el número en pausa o reconectándose', () => {
    it('en pausa no deja escribir y dice por qué; la nota interna sí', async () => {
        show(chat('paused'));
        expect(screen.getByText(/Este canal está en pausa: recibes los mensajes, pero no se envía nada ni contesta la IA/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Actívalo de nuevo' }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=whatsapp');
        expect(screen.getByRole<HTMLTextAreaElement>('textbox').disabled).toBe(true);
        await userEvent.click(screen.getByRole('tab', { name: 'Nota interna' }));
        expect(screen.getByRole<HTMLTextAreaElement>('textbox').disabled).toBe(false);
    });

    it('en pausa con la ventana cerrada tampoco ofrece plantillas, y quien no administra sabe a quién pedirle', () => {
        show(chat('paused', { window_state: 'closed', window_expires_at: null }), ['viewWorkspace', 'useInbox']);
        expect(screen.queryByText('Pasaron 24 h: solo puedes escribirle con una plantilla aprobada')).toBeNull();
        expect(screen.getByText(/Pídele a quien administra la cuenta/)).toBeTruthy();
    });

    it('el chat de la web en pausa lleva a los widgets del sitio', () => {
        show(chat('paused', { channel: 'web' }));
        expect(screen.getByRole('link', { name: 'Actívalo de nuevo' }).getAttribute('href')).toBe('/w/ws_1/en-el-sitio');
    });

    it('reconectándose con Meta se puede escribir y dice que sale solo al volver', () => {
        show(chat('reconnecting'));
        expect(screen.getByText(/lo que escribas sale solo cuando vuelva/)).toBeTruthy();
        expect(screen.getByRole<HTMLTextAreaElement>('textbox').disabled).toBe(false);
    });

    it('activo pero sin enviar (0.77.0): dice el motivo y deja escribir; si Meta solo no deja iniciar chats, lo dice con la plantilla', () => {
        const problem = { message: 'Meta no puede cobrarte los mensajes.', templates_only: false };
        show(chat('active', { account: { ...chat('active').account, problem } as ConversationDetail['account'] }));
        expect(screen.getByText(/Meta no puede cobrarte los mensajes/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Revísalo' }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=whatsapp');
        expect(screen.getByRole<HTMLTextAreaElement>('textbox').disabled).toBe(false);
        const only = { status: 'active' as const, problem: { ...problem, templates_only: true } };
        expect([accountBlock({ status: 'active', problem }), accountBlock(only), accountBlock(only, true)]).toEqual(['problem', null, 'problem']);
    });

    it('activo, o con un hub que todavía no manda el estado, todo sigue igual', () => {
        expect([accountBlock({ status: 'active' }), accountBlock({}), accountBlock(null), accountBlock({ status: 'error' }), accountBlock({ status: 'disconnected' })]).toEqual([null, null, null, 'off', 'off']);
        show(chat(undefined));
        expect(screen.getByRole<HTMLTextAreaElement>('textbox').disabled).toBe(false);
        expect(noReplyFix('channel_off')).toBe('connections');
    });
});
