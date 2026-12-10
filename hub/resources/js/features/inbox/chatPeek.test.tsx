import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { LeadCard } from '@/features/leads/LeadCard';
import type { LeadRow } from '@/features/leads/types';
import { ChatPeek, ContactChatPeek } from './ChatPeek';
import { canOpenChat, lastLine, lineText, peekState, type ChatLine, type ContactChat } from './chatPeek';

/* Del lead y la cita al chat (K2, 0.27.0): los últimos mensajes y «Abrir chat» con la URL de C1. */

const workspace = {
    id: 'ws_1',
    name: 'Asesorías Ruiz',
    slug: 'asesorias',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'useLeads'],
    capabilities: { store: false, services: true },
    requires_two_factor: false,
} as unknown as Workspace;

const ASK: ChatLine = { direction: 'in', text: '¿Tienen cita el\nsábado?', type: 'text', at: '2026-12-10T14:00:00Z' };
const REPLY: ChatLine = { direction: 'out', text: 'Sí, a las 10.', type: 'text', at: '2026-12-10T14:05:00Z' };
const PHOTO: ChatLine = { direction: 'in', text: null, type: 'image', at: '2026-12-10T14:06:00Z' };

const chat = (patch: Partial<ContactChat> = {}): ContactChat => ({
    conversation_id: 'cnv_1',
    channel: 'whatsapp',
    status: 'open',
    taken: false,
    can_start: false,
    last_message_at: '2026-12-10T15:00:00Z',
    messages: [ASK, REPLY, PHOTO],
    ...patch,
});

function wrap(node: ReactNode, abilities = workspace.abilities) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const ws = { ...workspace, abilities };
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { user: { id: 'usr_1', name: 'Dueña' }, workspaces: [ws], require_two_factor: false } } as never}>{node}</WorkspaceContext.Provider>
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

describe('lógica del chat de una persona', () => {
    it('dice en qué estado está y si «Abrir chat» lleva a algo', () => {
        expect(peekState(null)).toBeNull();
        expect(peekState(chat())).toBe('chat');
        expect(peekState(chat({ conversation_id: null, taken: true }))).toBe('taken');
        expect(peekState(chat({ conversation_id: null, can_start: true }))).toBe('start');
        expect(peekState(chat({ conversation_id: null }))).toBe('none');
        expect(canOpenChat(chat())).toBe(true);
        expect(canOpenChat(chat({ conversation_id: null, can_start: true }))).toBe(true);
        expect(canOpenChat(chat({ conversation_id: null, taken: true }))).toBe(false);
        expect(canOpenChat(undefined)).toBe(false);
    });

    it('el último mensaje y su texto en una línea', () => {
        expect(lastLine(chat())?.type).toBe('image');
        expect(lastLine(chat({ messages: [] }))).toBeNull();
        expect(lineText(ASK)).toBe('¿Tienen cita el sábado?');
        expect(lineText(PHOTO)).toBeNull();
    });
});

describe('ChatPeek', () => {
    it('muestra los últimos mensajes y «Abrir chat» con la URL del contrato', () => {
        wrap(<ChatPeek chat={chat()} contactId="ct_9" ns="leads.chat" />);
        expect(screen.getByText('¿Tienen cita el sábado?')).toBeTruthy();
        expect(screen.getByText('Archivo adjunto')).toBeTruthy();
        expect(screen.getAllByText('Cliente')).toHaveLength(2);
        expect(screen.getByRole('link', { name: 'Abrir chat' }).getAttribute('href')).toBe('/w/ws_1/bandeja?contacto=ct_9');
    });

    it('si lo atiende otra persona no muestra nada del chat ni el botón', () => {
        wrap(<ChatPeek chat={chat({ conversation_id: null, taken: true, messages: [] })} contactId="ct_9" ns="leads.chat" />);
        expect(screen.getByText(/Lo atiende otra persona del equipo/)).toBeTruthy();
        expect(screen.queryByRole('link')).toBeNull();
    });

    it('sin chat ofrece escribirle; sin la bandeja no pinta nada', () => {
        wrap(<ChatPeek chat={chat({ conversation_id: null, can_start: true, messages: [] })} contactId="ct_9" ns="agenda.chat" />);
        expect(screen.getByRole('link', { name: 'Escribirle' }).getAttribute('href')).toBe('/w/ws_1/bandeja?contacto=ct_9');
        cleanup();
        const { container } = wrap(<ChatPeek chat={null} contactId="ct_9" ns="leads.chat" />);
        expect(container.textContent).toBe('');
    });

    it('la cita pide el chat aparte solo si la persona usa la bandeja', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(chat());
        wrap(<ContactChatPeek contactId="ct_9" ns="agenda.chat" />);
        expect(await screen.findByText('Sí, a las 10.')).toBeTruthy();
        expect(get.mock.calls[0]?.[0]).toBe('/api/w/ws_1/inbox/contacts/ct_9/chat');
        cleanup();
        get.mockClear();
        const { container } = wrap(<ContactChatPeek contactId="ct_9" ns="agenda.chat" />, ['viewWorkspace']);
        expect(container.textContent).toBe('');
        expect(get).not.toHaveBeenCalled();
    });
});

describe('tarjeta del lead', () => {
    const lead = {
        id: 'ld_1', stage: 'new', pipeline_id: null, contact: { id: 'ct_9', name: 'Ana Ruiz', city: 'Bogotá' }, service: 'Asesoría', value: null, currency: 'COP',
        owner: null, score: 40, temperature: 'warm', origin: 'whatsapp', channel: 'whatsapp', channel_label: 'WhatsApp', next_step: null, next_step_at: null,
        stage_changed_at: null, first_response_at: null, last_activity_at: null, won_at: null, lost_at: null, lost_reason: null, created_at: '2026-12-10T10:00:00Z',
    } as unknown as LeadRow;

    it('dice el último mensaje y lleva «Abrir chat»', () => {
        wrap(<LeadCard lead={{ ...lead, chat: chat({ messages: [REPLY] }) }} onOpen={() => undefined} now={Date.parse('2026-12-10T15:00:00Z')} />);
        expect(screen.getByText('Sí, a las 10.')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Abrir el chat de Ana Ruiz' }).getAttribute('href')).toBe('/w/ws_1/bandeja?contacto=ct_9');
    });

    it('sin chat que abrir no lleva el botón', () => {
        wrap(<LeadCard lead={{ ...lead, chat: chat({ conversation_id: null, taken: true, messages: [] }) }} onOpen={() => undefined} now={Date.now()} />);
        expect(screen.queryByRole('link')).toBeNull();
    });
});
