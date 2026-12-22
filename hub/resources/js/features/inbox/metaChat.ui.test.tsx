import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ChatPrivacyCard } from './Blocking';
import { ChatAdCard } from './ChatAd';
import { ChatMoreMenu, ChatPane } from './ChatPane';
import { emptyBubbleLabel, eventLine, previewKind } from './lib';
import type { BlockScope, ChatEvent, ConversationDetail } from './types';

/* El chat de Meta completo (0.80.0): el pedido del catálogo, el anuncio del que llegó, bloquear a quien molesta y «Visto». */

const workspace = {
    id: 'ws_1', name: 'Mi negocio', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'], capabilities: { store: false, services: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const chat = (over: object = {}) =>
    ({
        id: 'cnv_1', contact: { id: 'cnt_1', name: 'Laura', relationship: null }, channel: 'whatsapp', window_state: 'open', human_agent_until: null, status: 'open', assignee: null, labels: [],
        intent: null, ai_mode: 'off', handoff_reason: null, unread_count: 0, last_message_at: '2026-12-15T15:00:00Z', awaiting_since: null, window_expires_at: null, window_open: true,
        first_response_seconds: null, preview: null, account: null, messages: [], has_more: false, notes: [], blocked: null, ad: null, ...over,
    }) as unknown as ConversationDetail;

const message = (over: object) => ({ id: 'msg_1', direction: 'in', kind: 'service', source: 'inbox', type: 'text', text: null, edited: false, template: null, status: 'received', author: null, attachments: [], failed_reason: null, media_url: null, at: '2026-12-15T15:00:00Z', delivered_at: null, read_at: null, ...over });

let current: ConversationDetail;
const mount = (node: ReactNode) =>
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
const pane = async (c: ConversationDetail) => {
    current = c;
    mount(<ChatPane id="cnv_1" onBack={vi.fn()} onTogglePanel={vi.fn()} />);
    await screen.findByRole('log');
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path === '/api/me' ? me
                : path.endsWith('/conversations/cnv_1') ? current
                : path.endsWith('/later') ? { data: { reminders: [], scheduled: [], presets: [] } }
                : path.endsWith('/inbox/settings') ? { read_receipts: true }
                : path.endsWith('/inbox/blocked') ? { data: [{ id: 'cnv_9', name: 'Pedro', channel: 'whatsapp', account: 'Ventas', scope: 'provider', at: '2026-12-15T15:00:00Z', by: 'Ana' }] }
                : { data: [] },
        ),
    );
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el pedido del catálogo de WhatsApp', () => {
    const order = {
        items: [
            { id: 'SKU-1', qty: 2, price: '45000.00', currency: 'COP', name: 'Producto azul', image: 'https://tienda.test/a.jpg' },
            { id: 'SKU-9', qty: 1, price: '10000.00', currency: 'COP' },
        ],
        total: '100000.00',
        currency: 'COP',
    };

    it('se ve qué pidió, cuánto y el total; un producto que no está en el catálogo sale con su código', async () => {
        await pane(chat({ messages: [message({ type: 'order', text: 'Para mañana, por favor', order })] }));
        const card = screen.getByRole('group', { name: 'Pedido del catálogo' });
        expect(within(card).getAllByRole('listitem').map((i) => i.textContent.replace(/\s/g, ' '))).toEqual(['2 × Producto azul$45.000 cada uno', '1 × Código SKU-9$10.000']);
        expect(card.textContent).toContain('3 productos');
        expect(card.textContent.replace(/\s/g, ' ')).toContain('Total$100.000');
        expect(screen.getByText('Para mañana, por favor')).toBeInTheDocument();
        // La foto caduca o no carga: el resto del pedido sigue.
        const photo = card.querySelector('img') as HTMLImageElement;
        expect(photo).toHaveAttribute('referrerpolicy', 'no-referrer');
        fireEvent.error(photo);
        expect(card.querySelector('img')).toBeNull();
    });

    it('sin texto no dice «no se puede ver aquí», y la lista de chats dice qué es', () => {
        const base = { type: 'order', text: null, attachments: [], template: null, media_url: null };
        expect(emptyBubbleLabel({ ...base, order })).toBeNull();
        expect(emptyBubbleLabel({ ...base, order: null })).toBe('unsupported');
        expect(previewKind({ text: null, type: 'order' })).toBe('order');
        expect(i18n.t('inbox.attachment.order')).toBe('Pedido del catálogo');
    });
});

describe('el anuncio del que llegó', () => {
    it('sale arriba del chat con su título, su texto y el enlace', async () => {
        await pane(chat({ ad: { title: 'Conoce la nueva línea', body: 'Escríbenos', url: 'https://fb.me/abc', image: 'https://scontent.test/f.jpg', at: '2026-12-15T15:00:00Z' } }));
        const card = screen.getByRole('group', { name: 'Anuncio desde el que escribió' });
        expect(card.textContent).toContain('Conoce la nueva línea');
        expect(within(card).getByRole('link', { name: 'Ver' })).toHaveAttribute('href', 'https://fb.me/abc');
        fireEvent.error(card.querySelector('img') as HTMLImageElement);
        expect(card.querySelector('img')).toBeNull();
    });

    it('sin un enlace seguro no pone enlace', () => {
        mount(<ChatAdCard ad={{ title: 'Un video', video: true, url: 'javascript:alert(1)', at: '2026-12-15T15:00:00Z' }} />);
        expect(screen.queryByRole('link')).toBeNull();
        expect(screen.getByText(/Escribió desde este anuncio en video/)).toBeInTheDocument();
    });
});

describe('bloquear a quien molesta', () => {
    const open = async () => {
        await userEvent.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Bloquear' }));
        return screen.findByRole('alertdialog', { name: '¿Bloquear a Laura?' });
    };

    it('pregunta antes, dice qué pasa y lo manda', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(chat({ blocked: { at: '2026-12-15T15:00:00Z', scope: 'provider' } }));
        mount(<ChatMoreMenu c={chat()} onOpenPrefs={vi.fn()} />);
        const dialog = await open();
        expect(dialog.textContent).toContain('No podrá escribirte por WhatsApp');
        expect(post).not.toHaveBeenCalled();
        await userEvent.click(within(dialog).getByRole('button', { name: 'Bloquear' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/block'));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    });

    it('en un canal que no deja bloquear, lo dice antes; a quien ya está bloqueado no se lo vuelve a ofrecer', async () => {
        mount(<ChatMoreMenu c={chat({ channel: 'web', no_window: true })} onOpenPrefs={vi.fn()} />);
        expect((await open()).textContent).toContain('Esta conexión no permite bloquear');
        cleanup();
        mount(<ChatMoreMenu c={chat({ blocked: { at: '2026-12-15T15:00:00Z', scope: 'provider' } })} onOpenPrefs={vi.fn()} />);
        await userEvent.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        expect(await screen.findByRole('menuitem', { name: 'Apariencia del chat' })).toBeInTheDocument();
        expect(screen.queryByRole('menuitem', { name: 'Bloquear' })).toBeNull();
    });

    it.each<[BlockScope, RegExp]>([
        ['provider', /No puede escribirte por WhatsApp/],
        ['window', /últimas 24 horas/],
        ['here', /Esta conexión no permite bloquear en WhatsApp/],
        ['failed', /Meta no dejó bloquearla en WhatsApp/],
    ])('bloqueado (%s): en lugar del editor dice hasta dónde llega y deja desbloquear', async (scope, text) => {
        const undo = vi.spyOn(api, 'delete').mockResolvedValue(chat({ status: 'closed' }));
        await pane(chat({ status: 'closed', blocked: { at: '2026-12-15T15:00:00Z', scope } }));
        expect(screen.getByText(text)).toBeInTheDocument();
        expect(screen.queryByRole('textbox', { name: /mensaje/i })).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Desbloquear' }));
        expect(undo).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/block');
        await waitFor(() => expect(screen.queryByText(text)).toBeNull());
    });

    it('la historia dice quién bloqueó, sin repetir que se cerró, y que una llamada no sonó', () => {
        const event = (over: object): ChatEvent => ({ id: 1, kind: 'blocked', at: '2026-12-15T15:00:00Z', actor: { kind: 'user', name: 'Ana' }, data: {}, ...over });
        expect(eventLine(event({}))).toEqual({ key: 'inbox.timeline.blocked', values: { name: 'Ana' } });
        expect(eventLine(event({ kind: 'unblocked' }))).toEqual({ key: 'inbox.timeline.unblocked', values: { name: 'Ana' } });
        expect(eventLine(event({ kind: 'status', data: { to: 'closed', reason: 'blocked' } }))).toBeNull();
        expect(eventLine(event({ kind: 'call', data: { call_status: 'missed', reason: 'blocked' } }))?.key).toBe('inbox.timeline.callMissed_blocked');
    });
});

describe('los ajustes', () => {
    it('se apaga «Visto» y se desbloquea desde la lista', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ read_receipts: false });
        const undo = vi.spyOn(api, 'delete').mockResolvedValue(chat());
        mount(<ChatPrivacyCard />);
        const seen = await screen.findByRole('switch', { name: 'Mostrar que leíste el mensaje' });
        expect(seen).toBeChecked();
        await userEvent.click(seen);
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/inbox/read-receipts', { enabled: false });
        await waitFor(() => expect(screen.getByRole('switch', { name: 'Mostrar que leíste el mensaje' })).not.toBeChecked());

        expect(await screen.findByRole('link', { name: 'Pedro' })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_9');
        await userEvent.click(screen.getByRole('button', { name: 'Desbloquear a Pedro' }));
        expect(undo).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_9/block');
    });
});
