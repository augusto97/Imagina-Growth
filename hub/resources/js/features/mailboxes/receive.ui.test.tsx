import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { GmailConfirm, Mailbox, Mailboxes, MailboxLive, MailProvider, MailSeen } from './api';
import { ReceivePanel } from './ReceivePanel';

/* «Recibir correos aquí» (0.96.0): conectar ventas@… sin dar ninguna clave, y saber que funciona. */

const t = i18n.t.bind(i18n);
const box = (more: Partial<Mailbox> = {}): Mailbox => ({
    id: 'imb_1',
    account_id: 'cha_9',
    name: 'Ventas',
    address: 'negocio-7k2m@entra.example',
    public_address: 'ventas@negocio.example',
    provider: 'gmail',
    status: 'active',
    bank_notices: false,
    to: null,
    verified_at: null,
    last_received_at: null,
    week: { received: 0, chats: 0 },
    confirmation: null,
    problem: null,
    ...more,
});
const confirmation = (more: Partial<GmailConfirm> = {}): GmailConfirm => ({ url: 'https://mail.google.com/mail/vf-abc', code: '918273645', from: 'ventas@negocio.example', other: false, at: '2026-12-24T15:00:00Z', expires_at: '2026-12-31T15:00:00Z', ...more });
const seen = (more: Partial<MailSeen> = {}): MailSeen => ({ id: 'iem_1', at: new Date().toISOString(), state: 'chat', reason: null, from: { name: 'Ana Ruiz', email: 'ana@correo.example' }, subject: '¿Tienen turno mañana?', direct: false, conversation_id: 'conv_1', ...more });

let list: Mailboxes;
let live: Omit<MailboxLive, 'since'>;
let host: { provider: MailProvider | null; receives: boolean | null };
const asked: string[] = [];
const people = { data: [{ id: 'usr_1', name: 'Laura Dueña' }, { id: 'usr_2', name: 'Beto Ruiz' }] };

function show({ manages = true, canReply = true, onConnectSending = () => undefined }: { manages?: boolean; canReply?: boolean; onConnectSending?: () => void } = {}) {
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/live')) {
            asked.push(path);
            return Promise.resolve(live);
        }
        if (path.endsWith('/mailboxes')) return Promise.resolve(list);
        if (path.endsWith('/inbox/agents')) return Promise.resolve(people);
        if (path.endsWith('/inbox/teams')) return Promise.resolve({ data: [{ id: 'itm_1', name: 'Equipo de ventas', members: [] }], max: 10 });
        if (path.endsWith('/members')) return Promise.resolve({ members: [{ id: 'usr_1', name: 'Laura Dueña', role: 'owner' }], invitations: [], seats: null });
        return Promise.reject(new Error(`sin respuesta: ${path}`));
    });
    const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', abilities: manages ? ['viewWorkspace', 'useInbox', 'manageWorkspace'] : ['viewWorkspace', 'useInbox'] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as never }}>
                        <ReceivePanel canReply={canReply} onConnectSending={onConnectSending} />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}
const press = async (name: string | RegExp) => userEvent.click(await screen.findByRole('button', { name }));
const menu = async (item: string) => {
    await press(t('emailIn.row.more', { name: 'Ventas' }));
    await userEvent.click(await screen.findByRole('menuitem', { name: item }));
};
const text = (key: string, values: Record<string, unknown> = {}) => screen.findByText(t(key, values));

beforeAll(() => loadAllTexts());
beforeEach(() => {
    asked.length = 0;
    list = { ready: true, via: 'amazon', max: 10, auto_assign: true, data: [] };
    live = { now: '2026-12-24T15:00:00Z', confirmation: null, last: null };
    host = { provider: 'gmail', receives: true };
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('conectar un correo', () => {
    const connects = (made: Partial<Mailbox> = {}, reconnected = false) =>
        vi.spyOn(api, 'post').mockImplementation((path: string) => {
            if (path.endsWith('/check')) return Promise.resolve({ email: 'x', ...host });
            list = { ...list, data: [box({ provider: host.provider, ...made })] };
            return Promise.resolve({ data: list.data[0], reconnected });
        });
    const write = async (email = 'ventas@negocio.example') => {
        await press(t('emailIn.intro.start'));
        await userEvent.type(await screen.findByLabelText(t('emailIn.field.email')), email);
    };
    const where = async () => await screen.findByLabelText<HTMLSelectElement>(t('emailIn.field.where'), {}, { timeout: 2500 });

    it('se escribe el correo, se ve dónde está y se manda con su nombre y a quién le llega', async () => {
        const post = connects();
        show();
        await write();
        expect((await where()).value).toBe('gmail');
        expect(screen.getByLabelText(t('emailIn.field.name'))).toHaveValue('Ventas');
        await userEvent.selectOptions(await screen.findByLabelText(t('emailIn.field.to')), 'team:itm_1');
        await press(t('emailIn.wizard.address.continue'));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/mailboxes', { public_address: 'ventas@negocio.example', name: 'Ventas', provider: 'gmail', to: { team: 'itm_1' } });
        // La dirección para copiar y los pasos de Gmail, con los nombres de su menú.
        expect(await screen.findByLabelText(t('emailIn.wizard.forward.address'))).toHaveValue('negocio-7k2m@entra.example');
        expect(screen.getByText(/«Añadir una dirección de reenvío»/)).toBeInTheDocument();
        await text('emailIn.gmail.waiting');
    });

    it('en Microsoft 365 el permiso va antes de los pasos, con el mensaje listo para mandarlo', async () => {
        host = { provider: 'm365', receives: true };
        connects();
        show();
        await write();
        await where();
        // Antes de crear nada ya lo sabe.
        await text('emailIn.wizard.address.m365');
        await press(t('emailIn.wizard.address.continue'));
        const title = await text('emailIn.admin.m365.title');
        const steps = screen.getByText(t('emailIn.wizard.forward.stepsTitle'));
        expect(title.compareDocumentPosition(steps) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        const send = screen.getByRole('link', { name: t('emailIn.admin.send') }).getAttribute('href') ?? '';
        expect(decodeURIComponent(send)).toContain('Permitir el reenvío de ventas@negocio.example');
        expect(decodeURIComponent(send)).toContain('negocio-7k2m@entra.example');
        expect(decodeURIComponent(send)).toContain('On - Forwarding is enabled');
        expect(screen.queryByText(t('emailIn.gmail.waiting'))).toBeNull();
    });

    it('un dominio que no recibe correos se avisa antes de seguir', async () => {
        host = { provider: null, receives: false };
        connects();
        show();
        await write('ventas@negoccio.example');
        await where();
        await text('emailIn.where.noMail', { domain: 'negoccio.example' });
    });

    it('la que ya se tuvo vuelve con su dirección y lo dice', async () => {
        connects({}, true);
        show();
        await write();
        await where();
        await press(t('emailIn.wizard.address.continue'));
        await text('emailIn.wizard.forward.again');
    });

    it('lo que dice el hub sale en su campo, y el plan debajo', async () => {
        const post = connects();
        show();
        await write();
        await where();
        post.mockRejectedValueOnce(new ApiError(422, 'validation', 'Revisa los datos', { public_address: 'Ya recibes lo de ventas@negocio.example en «Ventas».' }));
        await press(t('emailIn.wizard.address.continue'));
        expect(await screen.findByText('Ya recibes lo de ventas@negocio.example en «Ventas».')).toBeInTheDocument();
        post.mockRejectedValueOnce(new ApiError(402, 'plan_required', 'Tu plan no incluye las conversaciones.', {}));
        await press(t('emailIn.wizard.address.continue'));
        expect(await screen.findByText('Tu plan no incluye las conversaciones.')).toBeInTheDocument();
    });
});

describe('reenviar solo una parte', () => {
    it('en Gmail, con el filtro ya escrito', async () => {
        list.data = [box()];
        show();
        await press(t('emailIn.row.continue'));
        await userEvent.click(await screen.findByRole('radio', { name: t('emailIn.wizard.forward.some') }));
        expect(await screen.findByLabelText(t('emailIn.filter.label'))).toHaveValue('to:ventas@negocio.example');
    });

    it('si no es ahí, se cambia y salen los pasos del otro', async () => {
        list.data = [box({ provider: 'other' })];
        const patch = vi.spyOn(api, 'patch').mockImplementation(() => {
            list = { ...list, data: [box({ provider: 'outlook' })] };
            return Promise.resolve({ data: list.data[0] });
        });
        show();
        await press(t('emailIn.row.continue'));
        await userEvent.selectOptions(await screen.findByLabelText(t('emailIn.field.where')), 'outlook');
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/mailboxes/imb_1', { provider: 'outlook' });
        expect(await screen.findByText(/«Reenvío e IMAP»/)).toBeInTheDocument();
    });
});

describe('Gmail pide confirmar', () => {
    it('sale en la pantalla abierta, con el botón de Google y el código', async () => {
        list.data = [box()];
        show();
        await press(t('emailIn.row.continue'));
        await text('emailIn.gmail.waiting');
        live = { ...live, confirmation: confirmation() };
        const dialog = screen.getByRole('dialog');
        const open = await within(dialog).findByRole('link', { name: t('emailIn.gmail.open') }, { timeout: 5000 });
        expect(open).toHaveAttribute('href', 'https://mail.google.com/mail/vf-abc');
        expect(within(dialog).getByText('918273645')).toBeInTheDocument();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        await userEvent.click(within(dialog).getByRole('button', { name: t('emailIn.gmail.done') }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/mailboxes/imb_1/confirmed');
    }, 10_000);

    it('si lo pidió otra cuenta, lo dice y no empuja a confirmar', async () => {
        list.data = [box({ confirmation: confirmation({ from: 'otra@persona.example', other: true }) })];
        show();
        await text('emailIn.gmail.other', { from: 'otra@persona.example', email: 'ventas@negocio.example' });
        expect(screen.getByRole('link', { name: t('emailIn.gmail.open') })).toBeInTheDocument();
    });
});

describe('«Mándate un correo»', () => {
    it('funciona: lo muestra, abre el chat y deja de preguntar', async () => {
        list.data = [box()];
        live = { ...live, last: seen() };
        show({ canReply: false });
        await menu(t('emailIn.row.test'));
        await text('emailIn.arrived.works.title');
        expect(screen.getByText('¿Tienen turno mañana?')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: t('emailIn.arrived.openChat') })).toHaveAttribute('href', '/w/ws_1/bandeja/conv_1');
        // Sin con qué enviar, le falta lo de contestar.
        await text('emailIn.arrived.reply.title');
        const times = asked.length;
        await act(() => new Promise((r) => setTimeout(r, 3300)));
        expect(asked).toHaveLength(times);
    }, 10_000);

    it('mira desde que se abrió, con la hora del servidor', async () => {
        list.data = [box()];
        show();
        await menu(t('emailIn.row.test'));
        await waitFor(() => expect(asked.length).toBeGreaterThan(1), { timeout: 5000 });
        expect(asked[0]).toBe('/api/w/ws_1/mailboxes/imb_1/live');
        expect(asked[1]).toBe('/api/w/ws_1/mailboxes/imb_1/live?since=2026-12-24T15%3A00%3A00Z');
    }, 10_000);

    it('a los dos minutos dice las tres causas de su proveedor y sigue esperando', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        list.data = [box({ provider: 'm365' })];
        show();
        fireEvent.keyDown(await screen.findByRole('button', { name: t('emailIn.row.more', { name: 'Ventas' }) }), { key: 'Enter' });
        fireEvent.click(await screen.findByRole('menuitem', { name: t('emailIn.row.test') }));
        await text('emailIn.wizard.test.waiting');
        expect(screen.queryByText(t('emailIn.late.title'))).toBeNull();
        await act(async () => vi.advanceTimersByTimeAsync(121_000));
        await text('emailIn.late.title');
        for (const cause of ['blocked', 'outlookSave', 'address']) expect(screen.getByText(t(`emailIn.late.cause.${cause}`))).toBeInTheDocument();
        expect(screen.getByText(t('emailIn.late.still'))).toBeInTheDocument();
    }, 15_000);

    it('mandado a la dirección para reenviar, no prueba el reenvío', async () => {
        list.data = [box()];
        live = { ...live, last: seen({ direct: true }) };
        show();
        await menu(t('emailIn.row.test'));
        await text('emailIn.arrived.direct.title');
        expect(screen.queryByText(t('emailIn.arrived.works.title'))).toBeNull();
        expect(screen.getByRole('button', { name: t('emailIn.wizard.test.back') })).toBeInTheDocument();
    });
});

describe('cómo va cada una', () => {
    it('cuándo llegó el último, cuántos esta semana y cuántos fueron un chat', async () => {
        list.data = [box({ last_received_at: new Date(Date.now() - 2 * 3600_000).toISOString(), week: { received: 12, chats: 9 }, to: { team: 'itm_1', name: 'Equipo de ventas' } })];
        show();
        expect(await screen.findByText(/hace 2 horas\. Esta semana llegaron 12 correos; 9 fueron un chat\./)).toBeInTheDocument();
        expect(screen.getByText('Le llega a Equipo de ventas')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: t('emailIn.row.continue') })).toBeNull();
    });

    it('si dejaron de llegar, dice qué pasó y deja probar ahí mismo', async () => {
        list.data = [box({ last_received_at: '2026-12-20T10:00:00Z', problem: { code: 'quiet', since: null, message: 'No llega ningún correo desde el lunes.' } })];
        show();
        expect(await screen.findByText('No llega ningún correo desde el lunes.')).toBeInTheDocument();
        expect(screen.getByText('Dejaron de llegar correos')).toBeInTheDocument();
        expect(screen.queryByText(/El último llegó/)).toBeNull(); // ya lo dice el motivo
        await press(t('emailIn.row.tryNow'));
        await text('emailIn.wizard.test.waiting');
        // Llega: al cerrar ya no dice que dejaron de llegar.
        list = { ...list, data: [box({ last_received_at: new Date().toISOString() })] };
        live = { ...live, last: seen() };
        act(() => {
            window.dispatchEvent(new Event('visibilitychange'));
        });
        await text('emailIn.arrived.works.title');
        await waitFor(() => expect(screen.queryByText('No llega ningún correo desde el lunes.')).toBeNull());
    });

    it('se cambia a quién le llega, y vuelve a las reglas de la bandeja', async () => {
        list.data = [box({ to: { user: 'usr_2', name: 'Beto Ruiz' } })];
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: list.data[0] });
        show();
        await menu(t('emailIn.row.edit'));
        const to = await screen.findByLabelText(t('emailIn.field.to'));
        await waitFor(() => expect(to).toHaveValue('user:usr_2'));
        await userEvent.selectOptions(to, '');
        await press(t('common.save'));
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/mailboxes/imb_1', { name: 'Ventas', provider: 'gmail', to: null });
    });

    it('con el reparto apagado, elegir a alguien no basta y se dice', async () => {
        list = { ...list, auto_assign: false, data: [box({ to: { user: 'usr_2', name: 'Beto Ruiz' } })] };
        show();
        await menu(t('emailIn.row.edit'));
        expect(await screen.findByText(/El reparto automático está apagado/)).toBeInTheDocument();
    });

    it('se quita por la misma puerta que los demás canales', async () => {
        list.data = [box()];
        const del = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true });
        show();
        await menu(t('emailIn.row.remove'));
        await text('emailIn.remove.body');
        await press(t('emailIn.remove.confirm'));
        expect(del).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_9');
    });

    it('con el máximo de direcciones no se ofrece otra', async () => {
        list = { ...list, max: 1, data: [box()] };
        show();
        await text('emailIn.list.full', { count: 1 });
        expect(screen.queryByRole('button', { name: t('emailIn.list.add') })).toBeNull();
    });

    it('quien no administra ve cómo va y a quién pedírselo, sin botones', async () => {
        list.data = [box({ last_received_at: '2026-12-24T10:00:00Z' })];
        show({ manages: false });
        expect(await screen.findByText('Pídele a Laura Dueña que lo conecte.')).toBeInTheDocument();
        expect(screen.queryByRole('button')).toBeNull();
        expect(screen.getByRole('link', { name: t('emailIn.list.openOthers') })).toHaveAttribute('href', '/w/ws_1/bandeja/otros-correos');
    });
});
