import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { chatPieces } from '@/features/agent/chatText';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { QuoteBar, useComposerQuote } from './Bubble';
import { quoteAuthor, quoteKind, quotePreview, safeHref, toComposerQuote, visibleCards } from './bubble';
import { ChatMessages } from './ChatMessages';
import { ReplyButton } from './MessageActions';
import type { ChatMessage, ConversationDetail } from './types';

/* El chat como lo ve el cliente (0.27.0, C2): formato de WhatsApp, enlaces seguros, tarjetas, la cita arriba de la
 * burbuja y «Responder a este mensaje» que lleva la cita al editor. */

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

const scrollIntoView = vi.fn();

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function message(over: Partial<ChatMessage>): ChatMessage {
    return {
        id: 'msg_1',
        direction: 'in',
        kind: 'service',
        source: 'inbound',
        type: 'text',
        text: 'Hola',
        edited: false,
        template: null,
        status: 'received',
        author: null,
        attachments: [],
        failed_reason: null,
        media_url: null,
        at: new Date().toISOString(),
        delivered_at: null,
        read_at: null,
        ...over,
    };
}

function chat(messages: ChatMessage[]): ConversationDetail {
    return {
        id: 'cnv_1',
        contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        status: 'open',
        assignee: null,
        labels: [],
        ai_mode: 'auto',
        ai_hold: null,
        unread_count: 0,
        last_message_at: new Date().toISOString(),
        window_open: true,
        messages,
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
    Element.prototype.scrollIntoView = scrollIntoView;
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : {}));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica de la burbuja', () => {
    it('lee el formato de WhatsApp también en monoespaciado, sin tocar lo que está adentro', () => {
        expect(chatPieces('Tu código: ```AB *12*``` y `ref_9`')).toEqual([
            { kind: 'text', text: 'Tu código: ' },
            { kind: 'mono', text: 'AB *12*' },
            { kind: 'text', text: ' y ' },
            { kind: 'mono', text: 'ref_9' },
        ]);
        expect(chatPieces('*Hola* _tú_ ~no~')).toEqual([
            { kind: 'bold', text: 'Hola' },
            { kind: 'text', text: ' ' },
            { kind: 'italic', text: 'tú' },
            { kind: 'text', text: ' ' },
            { kind: 'strike', text: 'no' },
        ]);
    });

    it('solo deja enlaces http y https', () => {
        expect(safeHref('https://tienda.co/p?a=1')).toBe('https://tienda.co/p?a=1');
        expect(safeHref('http://tienda.co')).toBe('http://tienda.co/');
        expect(safeHref('javascript:alert(1)')).toBeNull();
        expect(safeHref('data:text/html,hola')).toBeNull();
        expect(safeHref('no es url')).toBeNull();
        expect(safeHref(null)).toBeNull();
    });

    it('las tarjetas sin enlace seguro no salen y la foto que no es https se cambia por el ícono', () => {
        expect(
            visibleCards([
                { kind: 'product', url: 'https://go.test/c/abc', title: 'Camisa', price: '89000', image: 'http://tienda.co/a.jpg' },
                { kind: 'cart', url: 'javascript:alert(1)' },
                { kind: 'payment', url: 'https://go.test/c/pay' },
            ]),
        ).toEqual([
            { kind: 'product', url: 'https://go.test/c/abc', title: 'Camisa', price: '89000', image: undefined },
            { kind: 'payment', url: 'https://go.test/c/pay' },
        ]);
        expect(visibleCards(undefined)).toEqual([]);
    });

    it('qué se puede citar y cómo se resume', () => {
        expect(toComposerQuote(message({ id: 'msg_9', text: 'Hola' }))).toEqual({ id: 'msg_9', direction: 'in', text: 'Hola', type: 'text' });
        expect(toComposerQuote(message({ id: 'tmp_1' }))).toBeNull();
        expect(toComposerQuote(message({ type: 'revoked' }))).toBeNull();
        expect(toComposerQuote(message({ status: 'failed', direction: 'out' }))).toBeNull();
        expect(quotePreview({ text: '  Hola\n\nmundo ' })).toBe('Hola mundo');
        expect(quotePreview({ text: 'a'.repeat(200) }, 10)).toBe(`${'a'.repeat(9)}…`);
        expect(quotePreview({ text: null })).toBeNull();
        expect(quoteAuthor({ direction: 'in' })).toBe('customer');
        expect(quoteAuthor({ direction: 'out' })).toBe('business');
        expect(quoteAuthor({ direction: null })).toBe('unknown');
        expect([quoteKind({ type: 'image' }), quoteKind({ type: 'audio' }), quoteKind({ type: 'text' }), quoteKind({ type: null })]).toEqual(['image', 'audio', null, null]);
    });
});

describe('a qué mensaje responde (0.79.0)', () => {
    const quoting = (quoted: ChatMessage['quoted'], id = 'msg_2') => message({ id, text: 'Listo', quoted });
    const show = (messages: ChatMessage[], extra: Partial<ConversationDetail> = {}) => render(wrap(<ChatMessages c={{ ...chat(messages), ...extra }} />));

    it('una foto sin texto se nombra y se ve en miniatura; un audio se nombra', () => {
        const { container } = show([
            quoting({ id: 'msg_1', direction: 'out', type: 'image', text: null, image: 'att_9' }),
            quoting({ id: 'msg_0', direction: 'in', type: 'audio', text: null, image: null }, 'msg_3'),
            quoting({ id: 'msg_5', direction: 'out', type: 'revoked', text: null, image: null }, 'msg_4'),
        ]);
        expect(screen.getByRole('button', { name: 'Ir al mensaje citado: Imagen' }).textContent).toContain('Tu negocio');
        expect(container.querySelector('img')?.getAttribute('src')).toContain('att_9');
        expect(screen.getByRole('button', { name: 'Ir al mensaje citado: Nota de voz' }).textContent).toContain('Cliente');
        expect(screen.getByRole('button', { name: /Ir al mensaje citado: .*borr|eliminó/i })).toBeTruthy();
    });

    it('si no está en el chat dice por qué y de quién era, sin botón que no lleva a nada', () => {
        show([
            quoting({ id: null, direction: 'out', type: null, text: null, image: null }),
            quoting({ id: null, direction: 'in', type: null, text: null, image: null }, 'msg_3'),
            quoting({ id: null, direction: null, type: null, text: null, image: null }, 'msg_4'),
        ]);
        expect(screen.getAllByText(/No está en este chat: puede ser un estado/)).toHaveLength(2);
        expect(screen.getByText(/No está en este chat: es de antes de conectar el número/)).toBeTruthy();
        expect(screen.getByText('Mensaje citado')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Ir al mensaje citado/ })).toBeNull();
    });

    it('uno que no pasó por la bandeja muestra lo que decía, sin botón', () => {
        show([quoting({ id: null, direction: 'out', type: 'text', text: 'Este mes, 20 % en tu plan', image: null })]);
        expect(screen.getByText('Este mes, 20 % en tu plan')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Ir al mensaje citado/ })).toBeNull();
    });

    it('tocarla lleva al mensaje de una vez, aunque sea de hace meses', async () => {
        const scroll = vi.fn();
        Element.prototype.scrollIntoView = scroll;
        const page = { messages: [message({ id: 'msg_viejo', text: 'La cotización de mayo' })], events: [], notes: [], has_more: true, next_before: 'p0', joined: false, next_after: 'p0' };
        const get = vi.spyOn(api, 'get').mockResolvedValue(page);
        show([quoting({ id: 'msg_viejo', direction: 'out', type: 'text', text: 'La cotización de mayo', image: null })], { has_more: true, next_before: 'p1' });
        scroll.mockClear();
        await userEvent.click(screen.getByRole('button', { name: 'Ir al mensaje citado: La cotización de mayo' }));
        await vi.waitFor(() => expect(scroll.mock.contexts).toContain(document.getElementById('msg-msg_viejo')));
        expect(get.mock.calls.map(([url]) => url).filter((url) => /history|stretch/.test(url))).toEqual(['/api/w/ws_1/inbox/conversations/cnv_1/stretch?item=msg_viejo&before=p1']);
    });

    it('si ya no está, lo dice; si no se pudo traer, también, y se puede volver a tocar', async () => {
        const get = vi.spyOn(api, 'get').mockRejectedValue(new ApiError(404, 'not_found', ''));
        show([quoting({ id: 'msg_viejo', direction: 'out', type: 'text', text: 'La cotización de mayo', image: null })], { has_more: true, next_before: 'p1' });
        const quote = screen.getByRole('button', { name: 'Ir al mensaje citado: La cotización de mayo' });
        await userEvent.click(quote);
        await vi.waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toEqual(['No encontramos ese mensaje en este chat']));
        useToasts.setState({ toasts: [] });
        get.mockRejectedValue(new ApiError(500, 'server_error', 'Algo falló de nuestro lado'));
        await userEvent.click(quote);
        await vi.waitFor(() => expect(useToasts.getState().toasts.map((x) => [x.title, x.description])).toEqual([['No se pudieron cargar los mensajes anteriores', 'Algo falló de nuestro lado']]));
    });
});

describe('la burbuja como la ve el cliente', () => {
    it('pinta la cita arriba, el formato, los enlaces que se tocan y la tarjeta del producto', () => {
        render(
            wrap(
                <ChatMessages
                    c={chat([
                        message({ id: 'msg_1', text: '¿Tienen la camisa *azul*?' }),
                        message({
                            id: 'msg_2',
                            direction: 'out',
                            source: 'inbox',
                            status: 'sent',
                            text: 'Sí, mírala: https://go.test/c/abc123',
                            quoted: { id: 'msg_1', direction: 'in', type: 'text', text: '¿Tienen la camisa *azul*?' },
                            cards: [{ kind: 'product', url: 'https://go.test/c/abc123', title: 'Camisa de lino', price: '89000', regular_price: '120000', image: 'https://tienda.co/a.jpg', out_of_stock: true }],
                        }),
                        message({ id: 'msg_3', text: '¿Y esto?', quoted: { id: null, direction: null, type: null, text: null } }),
                    ])}
                />,
            ),
        );

        expect(screen.getByText('azul').tagName).toBe('STRONG');
        const quote = screen.getByRole('button', { name: /Ir al mensaje citado/ });
        expect(quote.textContent).toContain('Cliente');
        quote.click();
        expect(scrollIntoView).toHaveBeenCalled();

        const link = screen.getByRole('link', { name: 'https://go.test/c/abc123' });
        expect(link.getAttribute('rel')).toBe('noopener noreferrer nofollow');
        expect(link.getAttribute('target')).toBe('_blank');

        const card = screen.getByRole('link', { name: /Camisa de lino/ });
        expect(card.textContent).toContain('$89.000');
        expect(card.textContent).toContain('$120.000');
        expect(card.textContent).toContain('Agotado');
        expect(screen.getByText(/No está en este chat: puede ser un estado/)).toBeTruthy();
    });

    it('«Responder a este mensaje» lleva la cita al editor, que avisa si el canal no la muestra', async () => {
        const user = userEvent.setup();
        function Editor({ replies }: { replies: boolean }) {
            const quote = useComposerQuote('cnv_1');
            return quote.quote ? <QuoteBar quote={quote.quote} replies={replies} onCancel={quote.clear} /> : <p>sin cita</p>;
        }
        const m = message({ id: 'msg_7', text: 'Quiero la azul' });
        const { rerender } = render(
            wrap(
                <>
                    <ReplyButton m={m} conversationId="cnv_1" />
                    <Editor replies />
                </>,
            ),
        );

        await user.click(screen.getByRole('button', { name: 'Responder a este mensaje' }));
        expect(screen.getByText('Quiero la azul')).toBeTruthy();
        expect(screen.queryByText(/no muestra la cita/)).toBeNull();

        rerender(
            wrap(
                <>
                    <ReplyButton m={m} conversationId="cnv_1" />
                    <Editor replies={false} />
                </>,
            ),
        );
        await user.click(screen.getByRole('button', { name: 'Responder a este mensaje' }));
        expect(screen.getByText('Este canal no muestra la cita: al cliente le llega solo tu respuesta.')).toBeTruthy();

        await user.click(screen.getByRole('button', { name: 'Quitar la cita' }));
        expect(screen.getByText('sin cita')).toBeTruthy();
    });
});
