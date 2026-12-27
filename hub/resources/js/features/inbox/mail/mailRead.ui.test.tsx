import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import { ChatMessages } from '../ChatMessages';
import type { ChatMessage, ConversationDetail, MailInfo } from '../types';
import { isLongMail, mailPieces, shortUrl } from './mailText';

/* Leer un correo en el chat (0.96.0): lo nuevo a la vista, lo demás plegado, y el original encerrado. */

const workspace = { id: 'ws_1', name: 'Pinturas Sol', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'agent', abilities: ['useInbox'], capabilities: {} } as unknown as Workspace;
const mail = (over: Partial<MailInfo> = {}): MailInfo => ({
    subject: 'Pintura para la sala', from: { email: 'luisa@cliente.example', name: 'Luisa Gómez' }, guest: false, proven: true, to: [{ email: 'ventas@tienda.co' }], cc: [], others: [], signature: null, previous: null, only: null, original: true, download: true, ...over,
});
const message = (over: Partial<ChatMessage> = {}): ChatMessage => ({
    id: 'msg_1', direction: 'in', kind: 'service', source: 'inbox', type: 'text', text: 'Sí, el martes *está* bien.', edited: false, template: null, status: 'received', author: null, failed_reason: null, media_url: null, attachments: [], at: '2026-12-17T15:00:00Z',
    delivered_at: null, read_at: null, mail: mail(), ...over,
});
const get = vi.fn();

function show(m: ChatMessage) {
    const chat = {
        id: 'cnv_1', contact: { id: 'ct_1', name: 'Luisa Gómez', relationship: null }, channel: 'email', window_state: 'open', status: 'open', assignee: null, labels: [], ai_mode: 'off', unread_count: 0, window_open: true, has_more: false, notes: [], events: [], messages: [m],
        account: { name: 'Ventas', provider: 'mailbox', official: true, templates: false, buttons: false, media: false, media_types: [] },
    } as unknown as ConversationDetail;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1', name: 'Laura' }, workspaces: [] } as never }}>
                        <ChatMessages c={chat} />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return userEvent.setup();
}

beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn();
    get.mockReset();
    vi.spyOn(api, 'get').mockImplementation(get);
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('un correo en su burbuja', () => {
    it('lo nuevo se lee tal cual; la firma, lo citado y las demás personas se abren', async () => {
        const user = show(message({ mail: mail({ signature: 'Luisa Gómez\nArquitecta', previous: '> ¿Le sirve el martes?', cc: [{ email: 'ana@cliente.example', name: 'Ana Ruiz' }], others: [{ email: 'ana@cliente.example', name: 'Ana Ruiz' }, { email: 'juan@cliente.example' }] }) }));

        expect(screen.getByText('Sí, el martes *está* bien.')).toBeVisible(); // un asterisco es un asterisco
        expect(screen.getByText(/Arquitecta/)).not.toBeVisible();
        await user.click(screen.getByRole('button', { name: 'Firma' }));
        expect(screen.getByText(/Arquitecta/)).toBeVisible();
        await user.click(screen.getByRole('button', { name: 'Ver lo anterior' }));
        expect(screen.getByText('> ¿Le sirve el martes?')).toBeVisible();
        await user.click(screen.getByRole('button', { name: 'Con Ana Ruiz y 1 más' }));
        expect(screen.getByText('Ana Ruiz <ana@cliente.example>')).toBeVisible();
        expect(screen.queryByText(/escribió/)).toBeNull();
    });

    it('si lo escribió alguien que estaba copiado, dice quién', () => {
        show(message({ mail: mail({ guest: true, from: { email: 'ana@cliente.example', name: 'Ana Ruiz' } }) }));
        expect(screen.getByText('Ana Ruiz')).toBeVisible();
        expect(screen.getByText('· ana@cliente.example')).toBeVisible();
    });

    it('uno de solo una imagen lo dice', () => {
        show(message({ text: null, mail: mail({ only: 'image' }) }));
        expect(screen.getByText('Es solo una imagen, sin texto. Ábrela en «Ver el correo original».')).toBeVisible();
    });

    it('un archivo que no se guardó dice cuál era y por qué, sin «Volver a intentar»', () => {
        show(message({ attachments: [{ id: 'att_1', kind: 'document', mime: null, caption: null, name: 'factura.exe', size: 2048, ready: false, problem: { code: 'unsafe' } }] }));
        expect(screen.getByText(/factura\.exe/)).toBeVisible();
        expect(screen.getByText(/puede dañar un equipo/)).toBeVisible();
        expect(screen.queryByRole('button', { name: 'Volver a intentar' })).toBeNull();
    });
});

describe('«Ver el correo original»', () => {
    it('va encerrado, sin imágenes de afuera hasta que se piden, y al cerrar el foco vuelve', async () => {
        get.mockImplementation((path: string) => Promise.resolve({ data: { html: path.endsWith('images=1') ? '<p>con fotos</p>' : '<p>sin fotos</p>', text: null, outside: 3 } }));
        const user = show(message());
        const open = screen.getByRole('button', { name: 'Ver el correo original' });
        await user.click(open);

        const box = within(await screen.findByRole('dialog', { name: 'Pintura para la sala' }));
        const frame = await box.findByTitle('El correo como lo mandaron: Pintura para la sala');
        expect(frame.getAttribute('sandbox')).toBe('allow-popups allow-popups-to-escape-sandbox');
        expect(frame).toHaveAttribute('srcdoc', '<p>sin fotos</p>');
        expect(frame).toHaveAttribute('referrerpolicy', 'no-referrer');
        expect(frame).not.toHaveAttribute('src');
        expect(box.getByText('Hay 3 imágenes sin cargar')).toBeVisible();
        expect(box.getByRole('link', { name: 'Descargar el correo' })).toHaveAttribute('href', '/w/ws_1/inbox/conversations/cnv_1/messages/msg_1/original.eml'.replace('/w', '/api/w'));

        await user.click(box.getByRole('button', { name: 'Mostrar imágenes' }));
        await waitFor(() => expect(box.getByTitle(/El correo como lo mandaron/)).toHaveAttribute('srcdoc', '<p>con fotos</p>'));
        await user.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(open).toHaveFocus();
    });

    it('el que llegó con algo peligroso se ve pero no se baja', async () => {
        get.mockResolvedValue({ data: { html: null, text: 'Hola', outside: 0 } });
        const user = show(message({ mail: mail({ download: false }) }));
        await user.click(screen.getByRole('button', { name: 'Ver el correo original' }));
        const box = within(await screen.findByRole('dialog'));
        expect(await box.findByText('Hola')).toBeVisible();
        expect(box.queryByRole('link', { name: 'Descargar el correo' })).toBeNull();
    });
});

describe('los enlaces de un correo', () => {
    it('se tocan solo las direcciones, y se ve a qué sitio van', () => {
        expect(mailPieces('Mira (https://tienda.example/a_(b)), ya.')).toEqual([{ text: 'Mira (' }, { text: 'tienda.example/a_(b)', url: 'https://tienda.example/a_(b)' }, { text: '), ya.' }]);
        expect(mailPieces('escribe a www.banco.co o javascript:alert(1)')).toEqual([{ text: 'escribe a www.banco.co o javascript:alert(1)' }]);
        expect(shortUrl(`https://un-sitio-con-nombre-larguisimo-que-no-cabe-en-la-pantalla.example.com/x?y=${'z'.repeat(200)}`)).toBe('un-sitio-con-nombre-larguisimo-que-no-cabe-en-la-pantalla.example.com/…');
        expect(isLongMail('a\n'.repeat(30))).toBe(true);
    });
});
