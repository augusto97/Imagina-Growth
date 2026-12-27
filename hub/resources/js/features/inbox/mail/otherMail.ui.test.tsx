import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { PHONE_QUERY } from '@/hooks/useMedia';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { ConversationListQuery } from '../api';
import { ConversationListPane, DEFAULT_FILTERS } from '../ConversationListPane';
import { eventLine } from '../lib';
import type { ChatEvent, ConversationList } from '../types';
import type { MailReason, OtherMailDetail, OtherMailRow } from './api';
import { MailSendersCard } from './MailSendersCard';
import { useNotAChatDialog } from './NotAChat';
import { OtherMailPage } from './OtherMailPage';

/*
 * «Otros correos» (0.96.0): encontrar el que se esperaba, saber por qué no fue un chat, leerlo y decir «Este sí es un chat»; y al revés, desde el chat.
 */

const row = (over: Partial<OtherMailRow> = {}): OtherMailRow => ({ id: 'iem_1', from: { email: 'pedidos@tienda.example', name: 'Tienda Sol' }, subject: 'Tu factura de diciembre', mailbox: 'Ventas', at: '2026-12-22T15:00:00Z', reason: 'automatic', ...over });
const detail = (over: Partial<OtherMailDetail> = {}): OtherMailDetail => ({
    ...row(),
    reply_to: null,
    signed: true,
    text: 'Adjuntamos tu factura.',
    links: [],
    files: 0,
    hidden: null,
    forwarded: null,
    chat: null,
    can: { chat: true, remember: 'pedidos@tienda.example', confirm: false },
    deletes_at: '2027-01-21T15:00:00Z',
    ...over,
});

let rows: OtherMailRow[];
let reasons: MailReason[];
let mail: OtherMailDetail;
let asked: string[];
let sent: { path: string; body: unknown }[];
let answer: (path: string) => unknown;

function Where() {
    const { pathname, search } = useLocation();
    return <p data-testid="donde">{pathname + search}</p>;
}
const place = () => screen.getByTestId('donde').textContent;

function show(node: ReactNode, { url = '/w/ws_1/bandeja/otros-correos', abilities = ['useInbox', 'manageInbox', 'manageWorkspace'], channels = ['mailbox'] } = {}) {
    const workspace = { id: 'ws_1', name: 'Clínica Sol', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities, connections: { site: 'connected', channels } } as unknown as Workspace;
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={[url]}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        {node}
                        <Where />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}
const toasts = () => useToasts.getState().toasts.map((x) => [x.title, x.description].filter(Boolean).join(' · '));

beforeEach(() => {
    rows = [row(), row({ id: 'iem_2', from: { email: 'hola@boletin.example', name: null }, subject: '', reason: 'bulk' })];
    reasons = ['automatic', 'bulk'];
    mail = detail();
    asked = [];
    sent = [];
    answer = () => ({ conversation_id: 'cnv_9', with: null, remembered: 'pedidos@tienda.example' });
    useToasts.setState({ toasts: [] });
    vi.spyOn(api, 'get').mockImplementation((path) => {
        asked.push(path);
        if (/other-mail\/iem_/.test(path)) return Promise.resolve({ data: mail });
        return Promise.resolve(path.includes('other-mail') ? { data: rows, next: null, reasons } : { data: [] });
    });
    vi.spyOn(api, 'post').mockImplementation((path, body) => {
        sent.push({ path, body });
        const said = answer(path);
        return said instanceof Error ? Promise.reject(said) : Promise.resolve(said);
    });
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('La lista', () => {
    it('dice quién, el asunto, por qué no fue un chat y cuándo llegó; y que se borran', async () => {
        show(<OtherMailPage />);
        const first = await screen.findByRole('row', { name: /Tienda Sol/ });
        expect(within(first).getByText('pedidos@tienda.example')).toBeInTheDocument();
        expect(within(first).getByText('Tu factura de diciembre')).toBeInTheDocument();
        expect(within(first).getByText('Automático')).toBeInTheDocument();
        expect(within(screen.getByRole('row', { name: /hola@boletin/ })).getByText('(sin asunto)')).toBeInTheDocument();
        expect(screen.getByText(/30 días/)).toBeInTheDocument();
    });

    it('se filtra por el motivo y se busca; lo que se eligió queda en la dirección', async () => {
        const user = userEvent.setup();
        show(<OtherMailPage />);
        await user.click(await screen.findByRole('button', { name: 'Boletín' }));
        expect(place()).toBe('/w/ws_1/bandeja/otros-correos?motivo=bulk');
        await user.type(screen.getByRole('searchbox'), 'factura');
        await waitFor(() => expect(asked.at(-1)).toBe('/api/w/ws_1/inbox/other-mail?reason=bulk&q=factura'));
        await waitFor(() => expect(place()).toContain('q=factura'));
    });

    it('si entre los más nuevos no está, sigue buscando sola en los más viejos', async () => {
        vi.mocked(api.get).mockImplementation((path) => Promise.resolve(path.includes('cursor=') ? { data: [row({ id: 'iem_7', subject: 'La que buscabas' })], next: null } : { data: [], next: 'mas', reasons }));
        show(<OtherMailPage />, { url: '/w/ws_1/bandeja/otros-correos?q=buscabas' });
        expect(await screen.findByText('La que buscabas')).toBeInTheDocument();
    });

    it('sin ninguno explica para qué sirve; sin un correo conectado, cómo empezar', async () => {
        rows = [];
        reasons = [];
        const { unmount } = show(<OtherMailPage />);
        expect(await screen.findByText('Nada por aquí')).toBeInTheDocument();
        expect(screen.queryByRole('searchbox')).toBeNull();
        unmount();
        show(<OtherMailPage />, { channels: ['whatsapp'] });
        expect(await screen.findByRole('link', { name: 'Recibir un correo aquí' })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=email&correo=recibir');
    });

    it('quien no atiende ve por qué no puede entrar, y no se le pide nada al hub', () => {
        show(<OtherMailPage />, { abilities: ['viewWorkspace'] });
        expect(screen.getByText('«Otros correos» es del equipo que atiende')).toBeInTheDocument();
        expect(asked).toEqual([]);
    });

    it('en el celular es una lista de renglones, sin tabla', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: query === PHONE_QUERY, media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
        show(<OtherMailPage />);
        expect(await screen.findByRole('button', { name: /Tienda Sol/ })).toBeInTheDocument();
        expect(screen.queryByRole('table')).toBeNull();
    });
});

describe('Leer uno y pasarlo a un chat', () => {
    const open = (over: Partial<OtherMailDetail> = {}) => {
        mail = detail(over);
        show(<OtherMailPage />, { url: '/w/ws_1/bandeja/otros-correos?correo=iem_1' });
        return screen.findByRole('dialog');
    };

    it('se abre desde la lista, y «Atrás» lo cierra', async () => {
        const user = userEvent.setup();
        show(<OtherMailPage />);
        await user.click(await screen.findByRole('button', { name: 'Tu factura de diciembre' }));
        expect(place()).toContain('correo=iem_1');
        expect(await screen.findByText('Adjuntamos tu factura.')).toBeInTheDocument();
        await user.keyboard('{Escape}');
        await waitFor(() => expect(place()).toBe('/w/ws_1/bandeja/otros-correos'));
    });

    it('dice por qué no fue un chat y cuándo se borra; los enlaces van aparte, con el nombre del sitio', async () => {
        const sheet = await open({ text: 'Confirma aquí: [zoho.example]', links: [{ host: 'zoho.example', url: 'https://zoho.example/confirmar?x=1' }], files: 2 });
        expect(await within(sheet).findByText('Lo mandó un programa: una confirmación, una factura o una respuesta automática.')).toBeInTheDocument();
        expect(within(sheet).getByText(/Trae 2 archivos/)).toHaveTextContent('Se borra el 21 de ene');
        const link = within(sheet).getByRole('link', { name: 'zoho.example/confirmar', hidden: true });
        expect(link).toHaveAttribute('href', 'https://zoho.example/confirmar?x=1');
        expect(link.getAttribute('rel')).toContain('noopener');
    });

    it('«Este sí es un chat» lo pasa, recuerda la dirección y abre el chat', async () => {
        const user = userEvent.setup();
        const sheet = await open();
        expect(await within(sheet).findByRole('checkbox', { name: 'Los que lleguen de pedidos@tienda.example también son un chat' })).toBeChecked();
        await user.click(within(sheet).getByRole('button', { name: 'Este sí es un chat' }));
        await waitFor(() => expect(place()).toBe('/w/ws_1/bandeja/cnv_9'));
        expect(sent).toEqual([{ path: '/api/w/ws_1/inbox/other-mail/iem_1/chat', body: { remember: true, confirm: false } }]);
        expect(toasts()).toEqual(['Ya es un chat · Desde ahora, los de pedidos@tienda.example entran como chat.']);
    });

    it('si es de alguien que ya atiende otra persona, dice con quién quedó y no abre un chat que no puede ver', async () => {
        const user = userEvent.setup();
        answer = () => ({ conversation_id: null, with: 'Ana', remembered: null });
        const sheet = await open({ reason: 'too_many', can: { chat: true, remember: null, confirm: false } });
        await user.click(await within(sheet).findByRole('button', { name: 'Este sí es un chat' }));
        expect(within(sheet).queryByRole('checkbox')).toBeNull();
        await waitFor(() => expect(toasts()).toEqual(['Quedó en el chat que atiende Ana']));
        await waitFor(() => expect(place()).toBe('/w/ws_1/bandeja/otros-correos'));
    });

    it('un spam avisa antes, no se deja recordado, y dice si no se comprobó quién lo mandó', async () => {
        const user = userEvent.setup();
        const sheet = await open({ reason: 'spam', text: null, hidden: 'spam', signed: false, from: { email: 'luisa@cliente.example', name: 'Luisa Gómez' }, can: { chat: true, remember: 'luisa@cliente.example', confirm: true } });
        expect(await within(sheet).findByText(/Por seguridad solo ves quién dice ser/)).toBeInTheDocument();
        expect(within(sheet).queryByText('Este correo no trae texto.')).toBeNull();
        expect(within(sheet).getByRole('checkbox')).not.toBeChecked();
        await user.click(within(sheet).getByRole('button', { name: 'Este sí es un chat' }));
        const ask = await screen.findByRole('alertdialog');
        expect(within(ask).getByText(/lo mandó cliente.example: puede ser alguien que usa su nombre/)).toBeInTheDocument();
        expect(sent).toEqual([]);
        await user.click(within(ask).getByRole('button', { name: 'Abrirlo como chat' }));
        await waitFor(() => expect(sent).toEqual([{ path: '/api/w/ws_1/inbox/other-mail/iem_1/chat', body: { remember: false, confirm: true } }]));
    });

    it('uno reenviado a mano pregunta si se pone en el chat de quien lo escribió', async () => {
        const user = userEvent.setup();
        const sheet = await open({ reason: 'forwarded', forwarded: { email: 'luisa@cliente.example', name: 'Luisa Gómez' }, can: { chat: true, remember: null, confirm: false } });
        expect(await within(sheet).findByText('Lo escribió Luisa Gómez, luisa@cliente.example: ¿lo pongo en su chat?')).toBeInTheDocument();
        await user.click(within(sheet).getByRole('button', { name: 'Ponerlo en su chat' }));
        await waitFor(() => expect(place()).toBe('/w/ws_1/bandeja/cnv_9'));
    });

    it('el aviso del formulario de una web dice con quién queda el chat', async () => {
        const sheet = await open({ from: { email: 'avisos@miweb.example', name: null }, reply_to: { email: 'pedro@cliente.example', name: 'Pedro' } });
        expect(await within(sheet).findByText('Es un aviso de avisos@miweb.example, pero lo escribió Pedro: el chat queda con esa persona.')).toBeInTheDocument();
        expect(within(sheet).queryByText(/Lo mandó un programa/)).toBeNull();
    });

    it('el que ya está en un chat lo abre; el rebote no ofrece nada', async () => {
        const sheet = await open({ reason: 'duplicate', text: null, chat: 'cnv_3', can: { chat: false, remember: null, confirm: false } });
        expect(await within(sheet).findByRole('link', { name: 'Ver el chat' })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_3');
        cleanup();
        const bounce = await open({ reason: 'bounce', can: { chat: false, remember: null, confirm: false } });
        expect(await within(bounce).findByText('Avisa que un correo no se pudo entregar.')).toBeInTheDocument();
        expect(within(bounce).queryByRole('button', { name: /chat/ })).toBeNull();
    });

    it('uno con un código para entrar a una cuenta dice quién lo puede abrir', async () => {
        const sheet = await open({ text: null, hidden: 'access', can: { chat: false, remember: null, confirm: false } });
        expect(await within(sheet).findByText(/Solo lo puede abrir quien administra el negocio/)).toBeInTheDocument();
    });

    it('si ya no está, lo dice en vez de un error', async () => {
        vi.mocked(api.get).mockImplementation((path) => (/iem_/.test(path) ? Promise.reject(new ApiError(404, 'not_found', '')) : Promise.resolve({ data: rows, next: null, reasons })));
        const sheet = await open();
        expect(await within(sheet).findByText('Este correo ya no está aquí')).toBeInTheDocument();
    });

    it('si el hub no puede, dice por qué y no se pierde el correo de la vista', async () => {
        const user = userEvent.setup();
        answer = () => new ApiError(409, 'conflict', 'Alguien más está pasando este correo a un chat.');
        const sheet = await open();
        await user.click(await within(sheet).findByRole('button', { name: 'Este sí es un chat' }));
        await waitFor(() => expect(toasts()).toEqual(['Alguien más está pasando este correo a un chat.']));
        expect(place()).toContain('correo=iem_1');
    });
});

describe('«No es un chat» y lo que se recuerda', () => {
    function Door() {
        const door = useNotAChatDialog({ id: 'cnv_1' });
        return (
            <>
                <button type="button" onClick={door.open}>
                    abrir
                </button>
                {door.dialog}
            </>
        );
    }

    it('pregunta antes, dice a dónde va lo que siga llegando y de qué dirección', async () => {
        const user = userEvent.setup();
        answer = () => ({ address: 'pedidos@tienda.example' });
        show(<Door />);
        await user.click(screen.getByRole('button', { name: 'abrir' }));
        const ask = await screen.findByRole('alertdialog');
        expect(ask).toHaveTextContent('lo que siga llegando de esa dirección va a «Otros correos»');
        await user.click(within(ask).getByRole('button', { name: 'No es un chat' }));
        await waitFor(() => expect(toasts()).toEqual(['Listo: los de pedidos@tienda.example van a «Otros correos»']));
        expect(sent.map((s) => s.path)).toEqual(['/api/w/ws_1/inbox/conversations/cnv_1/not-chat']);
    });

    it('en Ajustes se ve cada dirección y se olvida; sin un correo conectado la tarjeta no sale', async () => {
        const user = userEvent.setup();
        vi.mocked(api.get).mockResolvedValue({ data: [{ id: 'ims_1', address: 'hola@boletin.example', goes_to: 'chat', by: 'Ana', at: '2026-12-20T10:00:00Z' }, { id: 'ims_2', address: 'ruido@otro.example', goes_to: 'other', by: null, at: '2026-12-19T10:00:00Z' }] });
        const erase = vi.spyOn(api, 'delete').mockResolvedValue(undefined);
        const { unmount } = show(<MailSendersCard />);
        expect(await screen.findByText('hola@boletin.example')).toBeInTheDocument();
        expect(screen.getByText(/Entra como chat · Ana/)).toBeInTheDocument();
        expect(screen.getByText(/Va a «Otros correos»/)).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Olvidar hola@boletin.example' }));
        expect(erase).toHaveBeenCalledWith('/api/w/ws_1/inbox/mail-senders/ims_1');
        unmount();
        show(<MailSendersCard />, { channels: ['whatsapp'] });
        expect(screen.queryByText('Direcciones recordadas')).toBeNull();
    });

    it('la historia del chat cuenta quién lo trajo, quién dijo que no era y cuándo llegaron demasiados', () => {
        const event = (kind: ChatEvent['kind'], data: ChatEvent['data'], name: string | null = 'Ana') => ({ id: 1, kind, at: '2026-12-22T15:00:00Z', actor: { kind: name === null ? 'system' : 'user', name }, data }) as ChatEvent;
        expect(eventLine(event('other_mail', { state: 'in' }))).toMatchObject({ key: 'otherMail.event.in', values: { name: 'Ana' } });
        expect(eventLine(event('other_mail', { state: 'out' }))).toMatchObject({ key: 'otherMail.event.out' });
        expect(eventLine(event('other_mail', { state: 'held', limit: 20 }, null))).toMatchObject({ key: 'otherMail.event.held', values: { limit: '20' } });
        expect(eventLine(event('status', { to: 'closed', reason: 'not_chat' }))).toBeNull();
    });
});

describe('Cómo se llega', () => {
    const list = (channel: 'email' | 'whatsapp'): ConversationListQuery => {
        const data = { data: [], next_before: null, next_waiting: null, counts: { mine: 0, unassigned: 0, unread: 0 }, accounts: [{ id: 'cha_1', channel, name: 'Ventas', identity: null, status: 'active' }] } as ConversationList;
        return { data, isPending: false, isError: false, error: null, refetch: () => undefined };
    };
    const pane = (channel: 'email' | 'whatsapp', q = '') => <ConversationListPane selected={undefined} onSelect={() => undefined} list={list(channel)} filters={{ ...DEFAULT_FILTERS, q, status: q === '' ? 'open' : 'all' }} onFiltersChange={() => undefined} />;

    it('está en «Más», solo si el negocio recibe correos', async () => {
        const user = userEvent.setup();
        const { unmount } = show(pane('email'));
        await user.click(screen.getByRole('button', { name: 'Más vistas' }));
        expect(await screen.findByRole('menuitem', { name: 'Otros correos' })).toHaveAttribute('href', '/w/ws_1/bandeja/otros-correos');
        unmount();
        show(pane('whatsapp'));
        await user.click(screen.getByRole('button', { name: 'Más vistas' }));
        await screen.findAllByRole('menuitem');
        expect(screen.queryByRole('menuitem', { name: 'Otros correos' })).toBeNull();
    });

    it('al no encontrar un chat ofrece buscar lo mismo allá', () => {
        show(pane('email', 'factura sol'));
        expect(screen.getByRole('link', { name: 'Buscarlo ahí' })).toHaveAttribute('href', '/w/ws_1/bandeja/otros-correos?q=factura%20sol');
    });
});
