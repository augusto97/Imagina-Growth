import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { NewChatButton, useContactParamChat } from './NewChat';
import { chatWithContactPath, looksLikePhone, phoneDigits, startableAccounts, startChatBody } from './newChat';
import type { InboxAccount } from './types';

/* «Nuevo chat» y `bandeja?contacto=` (C1, 0.27.0). */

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
    abilities: ['viewWorkspace', 'useInbox'],
    capabilities: { store: true, services: false },
    requires_two_factor: false,
} as unknown as Workspace;

const me = { user: { id: 'usr_1', name: 'Dueño' }, workspaces: [workspace], require_two_factor: false };

const account = (patch: Partial<InboxAccount>): InboxAccount => ({ id: 'cha_1', channel: 'whatsapp', name: 'Ventas', identity: '+57 300', status: 'active', ...patch });

describe('lógica de «Nuevo chat»', () => {
    it('la URL del contrato', () => {
        expect(chatWithContactPath('ws_1', 'ct_01ABC')).toBe('/w/ws_1/bandeja?contacto=ct_01ABC');
    });

    it('reconoce un número y lo limpia', () => {
        expect(looksLikePhone('+57 310 555 1234')).toBe(true);
        expect(looksLikePhone('(310) 555-1234')).toBe(true);
        expect(looksLikePhone('3105551')).toBe(true);
        expect(looksLikePhone('310 55')).toBe(false);
        expect(looksLikePhone('Ana 310 555 1234')).toBe(false);
        expect(looksLikePhone('+1 234 567 890 123 456')).toBe(false);
        expect(phoneDigits(' +57 (310) 555-1234 ')).toBe('+573105551234');
        expect(phoneDigits('310 555 1234')).toBe('3105551234');
    });

    it('arma el cuerpo: la persona o el número con su nombre, y la cuenta si se eligió', () => {
        expect(startChatBody({ contactId: 'ct_1', name: 'No va' })).toEqual({ contact_id: 'ct_1' });
        expect(startChatBody({ phone: '+57 310 555 1234', name: '  Carlos   Pérez ' })).toEqual({ phone: '+573105551234', name: 'Carlos Pérez' });
        expect(startChatBody({ phone: '3105551234', name: ' ', accountId: 'cha_2' })).toEqual({ phone: '3105551234', channel_account_id: 'cha_2' });
    });

    it('solo los WhatsApp conectados empiezan chats', () => {
        const list = [account({}), account({ id: 'cha_2', status: 'disconnected' }), account({ id: 'cha_3', channel: 'messenger' }), account({ id: 'cha_4', status: 'paused' }), account({ id: 'cha_5', status: 'reconnecting' })];
        expect(startableAccounts(list).map((a) => a.id)).toEqual(['cha_1', 'cha_5']);
        expect(startableAccounts(undefined)).toEqual([]);
    });
});

function Where() {
    const location = useLocation();
    return <p data-testid="where">{`${location.pathname}${location.search}`}</p>;
}

function ParamHost() {
    const opening = useContactParamChat();
    return (
        <>
            <Where />
            {opening ? <p>abriendo</p> : null}
        </>
    );
}

function renderAt(path: string, node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me } as never}>
                    <Routes>
                        <Route path="/w/:ws/bandeja" element={node} />
                        <Route path="/w/:ws/bandeja/:conversation" element={<Where />} />
                    </Routes>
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

describe('bandeja?contacto=', () => {
    it('pide el chat de la persona y lo abre', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ conversation_id: 'cnv_9', created: true, contact_created: false });
        renderAt('/w/ws_1/bandeja?contacto=ct_7', <ParamHost />);
        await waitFor(() => expect(screen.getByTestId('where').textContent).toBe('/w/ws_1/bandeja/cnv_9'));
        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations', { contact_id: 'ct_7' });
    });

    it('si no se puede, quita el parámetro y se queda en la bandeja', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new Error('no'));
        renderAt('/w/ws_1/bandeja?contacto=ct_7', <ParamHost />);
        await waitFor(() => expect(screen.getByTestId('where').textContent).toBe('/w/ws_1/bandeja'));
    });
});

describe('diálogo «Nuevo chat»', () => {
    it('con un número pide el nombre y empieza el chat', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ conversation_id: 'cnv_3', created: true, contact_created: true });
        renderAt('/w/ws_1/bandeja', <NewChatButton accounts={[account({})]} />);
        await user.click(screen.getByRole('button', { name: 'Nuevo chat' }));
        await user.type(screen.getByLabelText('Persona o número'), '+57 310 555 1234');
        await user.type(screen.getByLabelText('Nombre (opcional)'), 'Carlos');
        // Con un solo WhatsApp no se pregunta desde cuál.
        expect(screen.queryByLabelText('Desde qué WhatsApp')).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Empezar chat con este número' }));
        await waitFor(() => expect(screen.getByTestId('where').textContent).toBe('/w/ws_1/bandeja/cnv_3'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations', { phone: '+573105551234', name: 'Carlos' });
    });

    it('busca a la persona y abre su chat', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ data: [{ id: 'ct_5', name: 'Ana Ruiz', email: null, phone: '+57300****567' }] });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ conversation_id: 'cnv_5', created: false, contact_created: false });
        renderAt('/w/ws_1/bandeja', <NewChatButton accounts={[account({}), account({ id: 'cha_2' })]} />);
        await user.click(screen.getByRole('button', { name: 'Nuevo chat' }));
        await user.type(screen.getByLabelText('Persona o número'), 'Ana');
        await user.click(await screen.findByRole('button', { name: /Ana Ruiz/ }));
        await waitFor(() => expect(screen.getByTestId('where').textContent).toBe('/w/ws_1/bandeja/cnv_5'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations', { contact_id: 'ct_5' });
    });
});
